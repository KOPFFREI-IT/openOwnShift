<?php
/**
 * Der letzte aktive Administrator lässt sich weder herabstufen, sperren noch
 * löschen, auch nicht über seinen Mitarbeiter. Beim Rollenwechsel verfallen
 * die Bereichsrechte der Bereichsleitung; unbekannte Bereiche ändern nichts.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class LetzterAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) VALUES ('ma-chef', 'Chefin', 40)");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active, employee_id) VALUES ('u-chef', 'chefin', 'x', 'admin', 1, 'ma-chef')");
        $this->alsBenutzer(['id' => 'u-chef', 'username' => 'chefin', 'role' => 'admin', 'employee_id' => 'ma-chef']);
    }

    private function benutzer(string $aktion, string $id, array $input = []): ControllerAntwort
    {
        $c = new class($this->db) extends \UserController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion(['id' => $id]));
    }

    private function mitarbeiter(string $aktion, string $id, array $input = []): ControllerAntwort
    {
        $c = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->$aktion(['id' => $id]));
    }

    public function testLetzterAdminBleibt(): void
    {
        $this->assertSame(409, $this->benutzer('update', 'u-chef', ['role' => 'planner', 'active' => 1])->status);
        $this->assertSame(409, $this->benutzer('update', 'u-chef', ['role' => 'admin', 'active' => 0])->status);
        $this->assertSame(409, $this->benutzer('delete', 'u-chef')->status);
        $this->assertSame(409, $this->mitarbeiter('delete', 'ma-chef')->status);
        $this->assertSame(409, $this->mitarbeiter('anonymize', 'ma-chef')->status);
        $this->assertSame('admin', $this->db->query("SELECT role FROM users WHERE id = 'u-chef'")->fetchColumn());
    }

    public function testMitZweitemAdminErlaubt(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('u-zwei', 'zweite', 'x', 'admin', 1)");
        $this->assertSame(200, $this->benutzer('update', 'u-chef', ['role' => 'planner', 'active' => 1])->status);
    }

    public function testUnbekannteRolleWirdAbgelehnt(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('u-p', 'p', 'x', 'planner', 1)");
        $this->assertSame(400, $this->benutzer('update', 'u-p', ['role' => 'superuser', 'active' => 1])->status);
    }

    public function testRollenwechselEntferntBereichsrechte(): void
    {
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('u-bl', 'bl', 'x', 'area_manager', 1)");
        $this->db->exec("INSERT INTO user_areas (user_id, area_id) VALUES ('u-bl', 'b-kasse')");

        $this->assertSame(200, $this->benutzer('update', 'u-bl', ['role' => 'planner', 'active' => 1])->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM user_areas WHERE user_id = 'u-bl'")->fetchColumn());
    }

    public function testUnbekannterBereichAendertNichts(): void
    {
        $this->db->exec("INSERT INTO users (id, username, email, password_hash, role, active) VALUES ('u-p', 'p', 'p@example.test', 'x', 'planner', 1)");
        $this->db->exec("INSERT INTO user_sessions (id, user_id, token, expires_at) VALUES ('s-p', 'u-p', 't', datetime('now', '+1 hour'))");

        $antwort = $this->benutzer('update', 'u-p', [
            'role' => 'area_manager', 'active' => 1, 'email' => 'neu@example.test', 'area_permissions' => ['gibt-es-nicht'],
        ]);

        $this->assertSame(400, $antwort->status);
        $konto = $this->db->query("SELECT role, email FROM users WHERE id = 'u-p'")->fetch();
        $this->assertSame(['role' => 'planner', 'email' => 'p@example.test'], $konto);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM user_sessions WHERE user_id = 'u-p'")->fetchColumn());
    }

    public function testBereichsleitungBekommtIhreBereiche(): void
    {
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('b-kasse', 'Kasse')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('u-p', 'p', 'x', 'planner', 1)");

        $antwort = $this->benutzer('update', 'u-p', ['role' => 'area_manager', 'active' => 1, 'area_permissions' => ['b-kasse']]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame(['b-kasse'], $this->db->query("SELECT area_id FROM user_areas WHERE user_id = 'u-p'")->fetchAll(\PDO::FETCH_COLUMN));
    }
}
