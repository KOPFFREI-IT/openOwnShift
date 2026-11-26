<?php
/**
 * Rechteausweitung Planer -> Admin
 *
 * - Ein Planer darf keine Benutzer anlegen/ändern/löschen (User-CRUD ist Admin-only).
 * - Ein Planer darf über POST /mitarbeiter keinen Account mit role=admin anlegen.
 * - Ein Admin darf beides weiterhin.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class UserControllerHarness extends \UserController {
    use EingabeSetzen;
}

class MitarbeiterControllerHarness extends \EmployeesController {
    use EingabeSetzen;
}

class PrivilegeEscalationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));

        // Akteur (für Audit-Log-FK) und Opfer-Admin, den der Planer angreifen würde
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role, active)
                         VALUES ('akteur-1', 'akteur', '" . password_hash('egal', PASSWORD_DEFAULT) . "', 'admin', 1)");
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role, active)
                         VALUES ('admin-opfer', 'admin_opfer', '" . password_hash('geheim', PASSWORD_DEFAULT) . "', 'admin', 1)");
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    private function loginAs(string $role): void
    {
        \Registry::set('currentUser', ['id' => 'akteur-1', 'username' => 'akteur', 'role' => $role]);
    }

    private function userController(): UserControllerHarness
    {
        return new UserControllerHarness($this->db, \Registry::get('auth'));
    }

    public function testPlanerDarfKeinenUserAnlegen(): void
    {
        $this->loginAs('planner');
        $c = $this->userController();
        $c->setInput(['username' => 'neu', 'password' => 'Sicher123!', 'role' => 'planner']);
        $this->assertSame(403, $this->antwort(fn() => $c->create())->status, 'create() hätte 403 liefern müssen');
    }

    public function testPlanerDarfAdminNichtHerabstufenOderPasswortSetzen(): void
    {
        $this->loginAs('planner');
        $c = $this->userController();
        $c->setInput(['role' => 'planner', 'password' => 'Uebernahme123!', 'active' => 1]);
        $this->assertSame(403, $this->antwort(fn() => $c->update(['id' => 'admin-opfer']))->status, 'update() hätte 403 liefern müssen');
        // Passwort des Admins muss unverändert sein
        $hash = $this->db->query("SELECT password_hash FROM users WHERE id='admin-opfer'")->fetchColumn();
        $this->assertTrue(password_verify('geheim', $hash), 'Admin-Passwort wurde durch Planer verändert');
    }

    public function testPlanerDarfAdminNichtLoeschen(): void
    {
        $this->loginAs('planner');
        $c = $this->userController();
        $this->assertSame(403, $this->antwort(fn() => $c->delete(['id' => 'admin-opfer']))->status, 'delete() hätte 403 liefern müssen');
        $count = $this->db->query("SELECT COUNT(*) FROM users WHERE id='admin-opfer'")->fetchColumn();
        $this->assertSame(1, (int)$count, 'Admin wurde durch Planer gelöscht');
    }

    public function testPlanerDarfKeinenAdminAccountUeberMitarbeiterAnlegen(): void
    {
        $this->loginAs('planner');
        $c = new MitarbeiterControllerHarness($this->db, \Registry::get('auth'));
        $c->setInput([
            'id' => 'ma-neu', 'name' => 'Neuer MA', 'weekly_hours' => 40, 'area_ids' => [],
            'username' => 'ma_neu', 'password' => 'Sicher123!', 'role' => 'admin',
            'confirm_duplicate_name' => 1,
        ]);
        $this->assertSame(403, $this->antwort(fn() => $c->create())->status, 'create() hätte 403 liefern müssen');
        $count = $this->db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND username='ma_neu'")->fetchColumn();
        $this->assertSame(0, (int)$count, 'Planer konnte einen Admin-Account anlegen');
    }

    public function testAdminDarfUserAnlegen(): void
    {
        $this->loginAs('admin');
        $c = $this->userController();
        $c->setInput(['username' => 'admin_neu', 'password' => 'Sicher123!', 'role' => 'planner']);
        $this->assertSame(200, $this->antwort(fn() => $c->create())->status, 'Admin wurde fälschlich abgewiesen');
        $count = $this->db->query("SELECT COUNT(*) FROM users WHERE username='admin_neu'")->fetchColumn();
        $this->assertSame(1, (int)$count);
    }
}
