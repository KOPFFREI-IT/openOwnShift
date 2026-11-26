<?php
/**
 * Falsche Eingabetypen in Einstellungen, System, E-Mail, Datenbereinigung,
 * Protokoll, Berichten und Exporten enden mit 400 invalid_input statt mit
 * einem PHP-Fehler; Wochen, die es nicht gibt, ebenso.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class EtSettings extends \SettingsController { use EingabeSetzen; }
class EtSystem extends \SystemController { use EingabeSetzen; }
class EtEmail extends \EmailController { use EingabeSetzen; }
class EtCleanup extends \DataCleanupController { use EingabeSetzen; }
class EtAudit extends \AuditLogController { use EingabeSetzen; }
class EtReports extends \ReportsController { use EingabeSetzen; }
class EtExport extends \ExportController { use EingabeSetzen; }

class EingabetypenEinstellungenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        $this->alsBenutzer($this->createAdmin());
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    /** 400 mit invalid_input */
    private function ungueltig(callable $aktion, string $fall): void
    {
        $antwort = $this->antwort($aktion);
        $this->assertSame(400, $antwort->status, $fall);
        $this->assertSame('invalid_input', $antwort->code(), $fall);
    }

    public function testEinstellungen(): void
    {
        $c = new EtSettings($this->db);
        $c->setInput(['enabled' => '0', 'password' => ['geheim']]);
        $this->ungueltig(fn() => $c->updateMail([]), 'SMTP-Passwort als Liste');
        $c->setInput(['enabled' => ['1'], 'host' => 'mail.example.org', 'from_email' => 'a@example.org']);
        $this->ungueltig(fn() => $c->updateMail([]), 'Schalter als Liste');
        $c->setInput(['singular' => ['Leitung']]);
        $this->ungueltig(fn() => $c->updateLeadLabels([]), 'Bezeichnung als Liste');
        $c->setInput(['source_url' => ['https://example.org']]);
        $this->ungueltig(fn() => $c->updateBranding([]), 'Quelltext-Adresse als Liste');
    }

    public function testBezeichnungenNurMitgeschickteAendern(): void
    {
        $c = new EtSettings($this->db);
        $vorher = lead_labels($this->db);
        $c->setInput(['singular' => 'Teamleitung']);
        $this->assertSame(200, $this->antwort(fn() => $c->updateLeadLabels([]))->status);
        $nachher = lead_labels($this->db);
        $this->assertNotSame($vorher, $nachher);
        $this->assertSame('Teamleitung', \Settings::get($this->db, 'general', 'lead_label_singular'));
    }

    public function testSystemMigrationenProbelaufNurAlsSchalter(): void
    {
        $c = new EtSystem($this->db);
        $c->setInput(['dry_run' => 'ja']);
        $this->ungueltig(fn() => $c->runMigrations([]), 'dry_run als freier Text');
    }

    public function testEmail(): void
    {
        $c = new EtEmail($this->db);
        $c->setInput(['employee_id' => ['ma-1'], 'year' => 2026, 'week' => 10]);
        $this->ungueltig(fn() => $c->sendIcs([]), 'Mitarbeiter als Liste');
        $c->setInput(['employee_id' => 'ma-1', 'year' => 2026, 'week' => 54]);
        $this->ungueltig(fn() => $c->sendIcs([]), 'KW 54');
        $c->setInput(['year' => 2025, 'week' => 53]);
        $this->ungueltig(fn() => $c->sendBulk([]), 'KW 53 in einem kurzen Jahr');
        $c->setInput(['year' => 'zweitausend', 'week' => 1]);
        $this->ungueltig(fn() => $c->sendBulk([]), 'Jahr als Text');
        $c->setInput(['email' => ['a@example.org']]);
        $this->ungueltig(fn() => $c->sendTestEmail([]), 'Adresse als Liste');
    }

    public function testDatenbereinigung(): void
    {
        $c = new EtCleanup($this->db);
        $c->setInput(['months' => 'viele', 'categories' => ['schedule'], 'confirm' => true]);
        $this->ungueltig(fn() => $c->execute([]), 'Monate als Text');
        $c->setInput(['months' => 24, 'categories' => ['schedule'], 'confirm' => 'vielleicht']);
        $this->ungueltig(fn() => $c->execute([]), 'Bestätigung als freier Text');
        $c->setInput(['retention_months' => 'drei Jahre']);
        $this->ungueltig(fn() => $c->updateRetention([]), 'Frist als Text');

        $_GET = ['months' => ['24']];
        $this->ungueltig(fn() => $c->preview([]), 'Monate als Liste (Vorschau)');
        $_GET = ['months' => '24', 'category' => ['schedule']];
        $this->ungueltig(fn() => $c->export([]), 'Kategorie als Liste (Export)');
    }

    public function testProtokoll(): void
    {
        $c = new EtAudit($this->db);
        $_GET = ['page' => 'zwei'];
        $this->ungueltig(fn() => $c->list([]), 'Seite als Text');
        $_GET = ['action' => ['login']];
        $this->ungueltig(fn() => $c->list([]), 'Filter als Liste');
        $_GET = ['date_from' => '2026-13-01'];
        $this->ungueltig(fn() => $c->export([]), 'Datum ungültig');
        $_GET = [];

        $c->setInput(['older_than_months' => 'sechs', 'confirm' => false]);
        $this->ungueltig(fn() => $c->purge([]), 'Monate als Text');
        $c->setInput(['older_than_months' => 12, 'confirm' => 'ja']);
        $this->ungueltig(fn() => $c->purge([]), 'Bestätigung als freier Text');
        $c->setInput(['retention_months' => 12, 'active' => 'vielleicht']);
        $this->ungueltig(fn() => $c->updateRetention([]), 'Schalter als freier Text');
    }

    public function testProtokollSchalterOhneAngabeBleibt(): void
    {
        $c = new EtAudit($this->db);
        $c->setInput(['retention_months' => 12]);
        $antwort = $this->antwort(fn() => $c->updateRetention([]));
        $this->assertSame(200, $antwort->status);
        $this->assertTrue(\AuditService::isEnabled($this->db));
    }

    public function testBerichtWocheGibtEs(): void
    {
        $c = new EtReports($this->db);
        $this->ungueltig(fn() => $c->getWeekTargets(['year' => '2026', 'week' => '54']), 'KW 54');
        $this->ungueltig(fn() => $c->getWeekTargets(['year' => '2025', 'week' => '53']), 'KW 53 in einem kurzen Jahr');
        $this->assertSame(200, $this->antwort(fn() => $c->getWeekTargets(['year' => '2026', 'week' => '53']))->status);
    }

    public function testExporte(): void
    {
        $c = new EtExport($this->db);
        $c->setInput(['scope' => ['export/ics/ma-1']]);
        $this->ungueltig(fn() => $c->createExportToken([]), 'Scope als Liste');

        $this->ungueltig(fn() => $c->exportICSBulk(['year' => '2026', 'week' => '54']), 'KW 54 (ZIP)');
        $this->ungueltig(fn() => $c->exportEmployees(['year' => '2026', 'week' => '54']), 'KW 54 (Druckansicht)');
        $this->ungueltig(fn() => $c->exportAreas(['year' => '2026', 'week' => 'x']), 'KW als Text (Druckansicht)');

        $_GET = ['year' => '2026', 'week' => '54'];
        $this->ungueltig(fn() => $c->exportICS(['employee_id' => 'ma-1']), 'KW 54 (ICS)');
        $_GET = ['year' => ['2026'], 'week' => '10'];
        $this->ungueltig(fn() => $c->exportICS(['employee_id' => 'ma-1']), 'Jahr als Liste (ICS)');
        $_GET = ['show_names' => ['1']];
        $this->ungueltig(fn() => $c->exportTimeline(['year' => '2026', 'week' => '10']), 'Schalter als Liste');
    }
}
