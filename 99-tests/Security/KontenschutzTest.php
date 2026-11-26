<?php
/**
 * Planer dürfen Konten mit erweiterten Rechten (z. B. Admin) nicht über den
 * verknüpften Mitarbeiter übernehmen, sperren oder löschen.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class KontenschutzTest extends TestCase
{
    private string $chefId;
    private string $paulaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chefId = $this->createMitarbeiter('Chefin')['id'];
        $this->paulaId = $this->createMitarbeiter('Paula')['id'];
        $benutzer = $this->db->prepare("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES (?, ?, 'x', ?, ?)");
        $benutzer->execute(['u-chef', 'chefin', 'admin', $this->chefId]);
        $benutzer->execute(['u-paula', 'paula', 'employee', $this->paulaId]);
        $benutzer->execute(['u-planer', 'planner', 'planner', null]);
        $this->alsBenutzer(['id' => 'u-planer', 'username' => 'planner', 'role' => 'planner']);
    }

    private function rufe(string $aktion, string $id, array $input = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion(['id' => $id]));
    }

    private function stammdaten(string $id, array $abweichend = []): array
    {
        $ma = $this->db->query("SELECT * FROM employees WHERE id = '$id'")->fetch(\PDO::FETCH_ASSOC);
        return $abweichend + [
            'name' => $ma['name'], 'weekly_hours' => $ma['weekly_hours'], 'email' => $ma['email'],
            'area_ids' => [], 'active' => 1, 'work_days' => explode(',', $ma['work_days']),
        ];
    }

    public function testPlanerKannEmailEinesAdminsNichtAendern(): void
    {
        $antwort = $this->rufe('update', $this->chefId, $this->stammdaten($this->chefId, ['email' => 'angreifer@example.test']));
        $this->assertSame(403, $antwort->status);
    }

    public function testPlanerKannEmailEinesGenutztenMitarbeiterkontosNichtAendern(): void
    {
        $this->db->exec("UPDATE users SET last_login = '2026-10-01 08:00:00' WHERE id = 'u-paula'");
        $antwort = $this->rufe('update', $this->paulaId, $this->stammdaten($this->paulaId, ['email' => 'planer@example.test']));
        $this->assertSame(403, $antwort->status);
    }

    public function testPlanerKorrigiertEmailEinesNochNieGenutztenKontos(): void
    {
        $antwort = $this->rufe('update', $this->paulaId, $this->stammdaten($this->paulaId, ['email' => 'paula@example.test']));
        $this->assertSame(200, $antwort->status);
        $protokoll = $this->db->query("SELECT old_data, new_data FROM audit_log WHERE action = 'employee_update'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('paula@example.test', json_decode($protokoll['new_data'], true)['email']);
    }

    public function testPlanerKannAndereStammdatenEinesAdminsAendern(): void
    {
        $antwort = $this->rufe('update', $this->chefId, $this->stammdaten($this->chefId, ['weekly_hours' => 30]));
        $this->assertSame(200, $antwort->status);
    }

    public function testPlanerKannAdminWederSperrenNochLoeschenNochEinladen(): void
    {
        $this->assertSame(403, $this->rufe('update', $this->chefId, $this->stammdaten($this->chefId, ['active' => 0]))->status);
        $this->assertSame(403, $this->rufe('delete', $this->chefId)->status);
        $this->assertSame(403, $this->rufe('sendInvitation', $this->chefId)->status);
        $this->assertNotFalse($this->db->query("SELECT 1 FROM users WHERE id = 'u-chef'")->fetchColumn());
    }

    public function testPlanerKannEmailEinesMitarbeitersAendern(): void
    {
        $antwort = $this->rufe('update', $this->paulaId, $this->stammdaten($this->paulaId, ['email' => 'paula.neu@example.test']));
        $this->assertSame(200, $antwort->status);
    }

    public function testAdminDarfAlles(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-admin2', 'admin2', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'u-admin2', 'username' => 'admin2', 'role' => 'admin']);
        $antwort = $this->rufe('update', $this->chefId, $this->stammdaten($this->chefId, ['email' => 'chefin.neu@example.test']));
        $this->assertSame(200, $antwort->status);
    }

    private function portalEmail(array $input): ControllerAntwort
    {
        $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = 'u-paula'")->execute([password_hash('Paula!2026', PASSWORD_DEFAULT)]);
        $this->alsBenutzer(['id' => 'u-paula', 'username' => 'paula', 'role' => 'employee', 'employee_id' => $this->paulaId]);
        $c = new class($this->db) extends \PortalController { use EingabeSetzen; };
        $c->setInput($input);
        return $this->antwort(fn() => $c->updateOwnProfile());
    }

    public function testPortalAenderungGiltAuchFuerDasKonto(): void
    {
        $this->assertSame(200, $this->portalEmail(['email' => 'paula@example.test', 'password' => 'Paula!2026'])->status);
        $this->assertSame('paula@example.test', $this->db->query("SELECT email FROM users WHERE id = 'u-paula'")->fetchColumn());
    }

    public function testPortalAenderungNurMitPasswort(): void
    {
        $this->assertSame(403, $this->portalEmail(['email' => 'fremd@example.test'])->status);
        $this->assertSame(403, $this->portalEmail(['email' => 'fremd@example.test', 'password' => 'falsch'])->status);
        $this->assertNull($this->db->query("SELECT email FROM users WHERE id = 'u-paula'")->fetchColumn());
    }

    public function testDoppelteAdresseGibt409OhneHalbesSpeichern(): void
    {
        $this->db->exec("UPDATE users SET email = 'chefin@example.test' WHERE id = 'u-chef'");
        $this->alsBenutzer(['id' => 'u-chef', 'username' => 'chefin', 'role' => 'admin', 'employee_id' => $this->chefId]);
        $antwort = $this->rufe('update', $this->paulaId, $this->stammdaten($this->paulaId, ['email' => 'chefin@example.test', 'name' => 'Paula Neu']));

        $this->assertSame(409, $antwort->status);
        $this->assertSame('Paula', $this->db->query("SELECT name FROM employees WHERE id = '{$this->paulaId}'")->fetchColumn());
    }

    public function testNeuesKontoErhaeltDieAdresseDesMitarbeiters(): void
    {
        $id = $this->createMitarbeiter('Neu')['id'];
        $this->db->exec("UPDATE employees SET email = 'neu@example.test' WHERE id = '$id'");

        $antwort = $this->rufe('createUserAccount', $id, ['username' => 'neu', 'password' => 'Sicher!Passwort9', 'send_invitation_email' => false]);

        $this->assertSame(200, $antwort->status);
        $this->assertSame('neu@example.test', $this->db->query("SELECT email FROM users WHERE username = 'neu'")->fetchColumn());
    }

    public function testNeuesKontoMitAndererAdresseAlsDerMitarbeiterAbgelehnt(): void
    {
        $id = $this->createMitarbeiter('Neu')['id'];
        $this->db->exec("UPDATE employees SET email = 'neu@example.test' WHERE id = '$id'");

        $antwort = $this->rufe('createUserAccount', $id, [
            'username' => 'neu', 'password' => 'Sicher!Passwort9', 'email' => 'planer@example.test', 'send_invitation_email' => false,
        ]);

        $this->assertSame(400, $antwort->status);
        $this->assertFalse($this->db->query("SELECT 1 FROM users WHERE username = 'neu'")->fetchColumn());
    }

    public function testBenutzernameOhnePasswortWirdNichtStillUebergangen(): void
    {
        $controller = new class($this->db) extends \EmployeesController { use EingabeSetzen; };
        $controller->setInput(['id' => 'ma-neu', 'name' => 'Neu', 'weekly_hours' => 20, 'area_ids' => [], 'username' => 'neu']);

        $this->assertSame(400, $this->antwort(fn() => $controller->create())->status);
        $this->assertFalse($this->db->query("SELECT 1 FROM employees WHERE id = 'ma-neu'")->fetchColumn());
    }
}
