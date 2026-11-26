<?php
/**
 * Config-Robustheit.
 *
 * - PUT /settings/general lehnt ungültige/Out-of-Range-Werte ab (kein Aussperren durch
 *   session_lifetime=0).
 * - Das Spezialschicht-Update behält nicht mitgesendete Felder (state,
 *   holidays_reduce_target) statt sie auf Defaults zurückzusetzen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class SettingsControllerHarness extends \SettingsController {
    use EingabeSetzen;
}

class ConfigValidationTest extends TestCase
{
    private SettingsControllerHarness $controller;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role, active)
                         VALUES ('admin-1', 'admin', '" . password_hash('x', PASSWORD_DEFAULT) . "', 'admin', 1)");
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $this->controller = new SettingsControllerHarness($this->db, \Registry::get('auth'));
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    public function testUpdateConfigLehntUngueltigenSessionTimeoutAb(): void
    {
        $this->controller->setInput(['session_lifetime' => 'abc']);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->updateGeneral())->status);

        $this->controller->setInput(['session_lifetime' => 0]);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->updateGeneral())->status, 'Erwartete 400 für 0');
    }

    public function testUpdateConfigAkzeptiertGueltigenWert(): void
    {
        $this->controller->setInput(['session_lifetime' => 3600]);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateGeneral())->status);
        $val = $this->storedSetting('general', 'session_lifetime');
        $this->assertSame('3600', $val);
    }

    // Die im Sicherheit-Tab neu exponierten Keys werden serverseitig validiert
    public function testLoginSicherheitsKeysWerdenValidiert(): void
    {
        // password_min_length außerhalb 6..128
        $this->controller->setInput(['password_min_length' => 3]);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->updateGeneral())->status);

        // max_login_attempts = 0 (min 1)
        $this->controller->setInput(['max_login_attempts' => 0]);
        $this->assertSame(400, $this->antwort(fn() => $this->controller->updateGeneral())->status);

        // Gültige Werte werden übernommen
        $this->controller->setInput(['password_min_length' => 10, 'max_login_attempts' => 5, 'lockout_duration' => 900]);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateGeneral())->status);
        $this->assertSame('10', $this->storedSetting('general', 'password_min_length'));
        $this->assertSame('900', $this->storedSetting('general', 'lockout_duration'));
    }

    public function testSpezialschichtUpdateBehaeltNichtGesendeteFelder(): void
    {
        // Ausgangszustand mit Bundesland + Soll-Reduktion
        foreach (['weekend_saturday_from' => '13:00', 'holidays_reduce_target' => '1', 'state' => 'BY'] as $schluessel => $wert) {
            $this->setting('shifts', $schluessel, $wert);
        }

        // Nur die Nachtschicht-Zeit ändern (wie das Frontend es tut)
        $this->controller->setInput(['night_starts_after' => '21:00']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateShifts())->status);

        $row = \Settings::all($this->db, 'shifts');
        $this->assertSame('21:00', $row['night_starts_after']);
        $this->assertSame('BY', $row['state'], 'Bundesland darf nicht zurückgesetzt werden');
        $this->assertSame('1', $row['holidays_reduce_target'], 'Soll-Reduktion darf nicht zurückgesetzt werden');
    }

    public function testUhrzeitFuerHalbeFeiertageIstPflicht(): void
    {
        $this->assertSame('12:00', \Settings::get($this->db, 'shifts', 'half_holiday_free_from'));
        foreach (['', '25:00', '14'] as $falsch) {
            $this->controller->setInput(['half_holiday_free_from' => $falsch]);
            $this->assertSame(400, $this->antwort(fn() => $this->controller->updateShifts())->status, "Erwartete 400 für '$falsch'");
        }
        $this->controller->setInput(['half_holiday_free_from' => '14:30']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateShifts())->status);
        $this->assertSame('14:30', $this->storedSetting('shifts', 'half_holiday_free_from'));
    }

    public function testAppUrlIsEditableAndMustBeHttpOrHttps(): void
    {
        foreach (['javascript:alert(1)', 'ftp://example.org', 'example.org', 'https://', 'https://x.org/a b', "https://x.org/a\nb", 'https://x.org/?a=', 'https://x.org/plan#x'] as $wrong) {
            $this->controller->setInput(['app_url' => $wrong]);
            $this->assertSame(400, $this->antwort(fn() => $this->controller->updateGeneral())->status, "Expected 400 for '$wrong'");
        }
        $this->controller->setInput(['app_url' => 'https://plan.example.org/ownshift']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateGeneral())->status);
        $this->assertSame('https://plan.example.org/ownshift', $this->storedSetting('general', 'app_url'));
        $this->assertSame('https://plan.example.org/ownshift', $this->antwort(fn() => $this->controller->getGeneral())->nutzdaten()['app_url']);

        // Empty: taken again from the next admin sign-in
        $this->controller->setInput(['app_url' => '']);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->updateGeneral())->status);
        $this->assertSame('', $this->storedSetting('general', 'app_url'));
    }

    public function testBrandingTellsOnlyWhetherMailIsSetUp(): void
    {
        $this->assertFalse($this->antwort(fn() => $this->controller->getBranding())->nutzdaten()['mail_enabled']);

        \Settings::save($this->db, 'mail', ['enabled' => '1', 'host' => 'smtp.example.org', 'from_email' => 'plan@example.org']);
        $branding = $this->antwort(fn() => $this->controller->getBranding())->nutzdaten();
        $this->assertTrue($branding['mail_enabled']);
        $this->assertStringNotContainsString('smtp.example.org', (string)json_encode($branding));
    }

    /**
     * Every key of the section general is either editable through
     * GET/PUT /settings/general (SettingsController::GENERAL_KEYS) or written
     * by its own endpoint. A new key (for example general.language from
     * docs/customizing.md) must be placed in one of the two on purpose:
     * GET /settings/general is readable by area managers, PUT by admins.
     */
    public function testEveryGeneralKeyHasAnOwner(): void
    {
        $ownEndpoint = [
            'app_name' => 'PUT /settings/branding', 'primary_color' => 'PUT /settings/branding',
            'source_url' => 'PUT /settings/branding', 'simple_mode' => 'PUT /settings/branding',
            'setup_completed' => 'PUT /settings/branding', 'app_logo' => 'POST/DELETE /settings/logo',
            'lead_label_singular' => 'PUT /settings/lead-labels', 'lead_label_short' => 'PUT /settings/lead-labels',
            'lead_label_plural' => 'PUT /settings/lead-labels',
            'audit_log_enabled' => 'audit log settings', 'audit_log_retention_months' => 'audit log settings',
            'audit_log_purged_on' => 'AuditService (internal)', 'data_retention_months' => 'data cleanup',
            'team_link_token' => 'team link (hash, internal)',
        ];
        $general = (new \ReflectionClassConstant(\SettingsController::class, 'GENERAL_KEYS'))->getValue();

        $this->assertSame([], array_intersect($general, array_keys($ownEndpoint)), 'A key belongs to one endpoint only');
        $this->assertEqualsCanonicalizing(array_keys(\Settings::SCHEMA['general']), [...$general, ...array_keys($ownEndpoint)],
            'New general key: add it to SettingsController::GENERAL_KEYS (editable under System) or to its own endpoint (see docs/customizing.md)');
    }
}
