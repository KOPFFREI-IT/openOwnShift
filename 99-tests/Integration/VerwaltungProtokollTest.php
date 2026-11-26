<?php
/**
 * Kalender-Zugang, Display-Tokens und Rollenbezeichnungen: Eingaben geprüft,
 * unbekannte Objekte 404, Änderungen im Protokoll (Display-Tokens dort nur
 * gekürzt).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class VerwaltungProtokollTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
        $_SERVER['REQUEST_METHOD'] = 'PUT';
    }

    private function rufe(string $klasse, string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = match ($klasse) {
            'kalender' => new class($this->db) extends \CalendarController { use EingabeSetzen; },
            'display' => new class($this->db) extends \DisplayAdminController { use EingabeSetzen; },
            'config' => new class($this->db) extends \SettingsController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    private function aktionen(): array
    {
        return $this->db->query("SELECT action FROM audit_log ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testKalenderZugangWirdProtokolliert(): void
    {
        $ma = $this->createMitarbeiter('Anna')['id'];

        $this->assertSame(200, $this->rufe('kalender', 'toggleEmployeeAccess', ['allowed' => true], ['employee_id' => $ma])->status);

        $this->assertSame(1, (int)$this->db->query("SELECT calendar_feed_allowed FROM employees WHERE id = '$ma'")->fetchColumn());
        $this->assertSame(['calendar_access_update'], $this->aktionen());
    }

    public function testKalenderFuerUnbekanntenMitarbeiterGibt404(): void
    {
        foreach (['toggleEmployeeAccess', 'revokeToken'] as $aktion) {
            $this->assertSame(404, $this->rufe('kalender', $aktion, [], ['employee_id' => 'gibt-es-nicht'])->status, $aktion);
        }
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM calendar_tokens")->fetchColumn());
    }

    public function testDisplayTokenGeprueftUndNurGekuerztProtokolliert(): void
    {
        $this->assertSame(400, $this->rufe('display', 'createToken', ['name' => 'TV', 'mode' => 'kino'])->status);
        $this->assertSame(400, $this->rufe('display', 'createToken', ['name' => 'TV', 'area_ids' => ['gibt-es-nicht']])->status);
        $this->assertSame(400, $this->rufe('display', 'createToken', ['name' => 'TV', 'expires_in_days' => 'bald'])->status);

        $neu = $this->rufe('display', 'createToken', ['name' => 'TV', 'expires_in_days' => 7])->nutzdaten();
        $token = $neu['token'];
        $this->assertSame(200, $this->rufe('display', 'updateToken', ['active' => false], ['id' => (string)$neu['id']])->status);
        $this->assertSame(404, $this->rufe('display', 'updateToken', ['active' => true], ['id' => '999'])->status);
        $this->assertSame(404, $this->rufe('display', 'deleteToken', [], ['id' => 'gibt-es-nicht'])->status);
        // The token itself only in the answer, never in the database or the audit log
        $this->assertSame(\Auth::tokenHash($token), $this->db->query("SELECT token FROM display_tokens")->fetchColumn());

        $this->assertSame(['display_token_create', 'display_token_update'], $this->aktionen());
        $this->assertStringNotContainsString($token, json_encode($this->db->query("SELECT * FROM audit_log")->fetchAll()));
    }

    public function testRollenbezeichnungenEinzelnAenderbar(): void
    {
        $this->rufe('config', 'updateLeadLabels', ['singular' => 'Teamleitung', 'short' => 'TL', 'plural' => 'Teamleitungen']);

        $this->rufe('config', 'updateLeadLabels', ['short' => 'Leitung']);

        $this->assertSame(['singular' => 'Teamleitung', 'short' => 'Leitung', 'plural' => 'Teamleitungen'], lead_labels($this->db));
    }
}
