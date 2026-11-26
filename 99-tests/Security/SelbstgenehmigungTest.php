<?php
/**
 * Entscheidungen in eigener Sache (eigener Urlaubsantrag, eigenes Kontingent)
 * stehen gekennzeichnet im Audit-Log. Hier mit leave.self_approval = 'all',
 * in der sie allen Berechtigten erlaubt sind; die Sperre der anderen Stufen
 * prüft Tests\Integration\SelbstgenehmigungTest.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class SelbstgenehmigungTest extends TestCase
{
    private array $planer;
    private string $eigenerMa;
    private string $andererMa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eigenerMa = $this->createMitarbeiter('Pia Planer')['id'];
        $this->andererMa = $this->createMitarbeiter('Otto Anders')['id'];
        $this->db->prepare("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-pia', 'pia', 'x', 'planner', ?)")
            ->execute([$this->eigenerMa]);
        $this->planer = ['id' => 'u-pia', 'username' => 'pia', 'role' => 'planner', 'employee_id' => $this->eigenerMa];
        $this->alsBenutzer($this->planer);
        $this->setting('leave', 'self_approval', 'all');
        // Ohne E-Mail-Versand im Test keine Benachrichtigungen
        $this->setting('leave', 'mail_on_approval', '0');
        $this->setting('leave', 'mail_on_rejection', '0');
    }

    private function antrag(string $employeeId): string
    {
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', '2026-03-02', '2026-03-03', 'requested', 2)
        ")->execute([$employeeId]);
        return (string)$this->db->lastInsertId();
    }

    private function urlaubAdmin(string $aktion, string $id): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $controller->setInput([]);
        return $this->antwort(fn() => $controller->$aktion(['id' => $id]));
    }

    private function aktionen(): array
    {
        return $this->db->query("SELECT action, entity_name FROM audit_log ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function testEigenerAntragWirdGenehmigtUndGekennzeichnet(): void
    {
        $this->assertSame(200, $this->urlaubAdmin('approve', $this->antrag($this->eigenerMa))->status);
        $this->assertSame(200, $this->urlaubAdmin('approve', $this->antrag($this->andererMa))->status);

        $this->assertSame(
            ['request_approve_self' => 'Pia Planer', 'request_approve' => 'Otto Anders'],
            $this->aktionen()
        );
    }

    public function testEigeneAblehnungWirdGekennzeichnet(): void
    {
        $this->urlaubAdmin('reject', $this->antrag($this->eigenerMa));

        $this->assertSame(['request_reject_self' => 'Pia Planer'], $this->aktionen());
    }

    public function testEigenesKontingentWirdGekennzeichnet(): void
    {
        $controller = new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; };
        $controller->setInput(['employee_id' => $this->eigenerMa, 'year' => 2026, 'entitlement' => 40]);

        $this->assertSame(200, $this->antwort(fn() => $controller->create([]))->status);
        $this->assertSame(['allowance_update_self' => 'Pia Planer'], $this->aktionen());
    }

    public function testDirektEingetrageneEigeneAbwesenheitWirdGekennzeichnet(): void
    {
        $this->ohneFeiertage();
        $controller = new class($this->db) extends \AbsencesController { use EingabeSetzen; };
        $controller->setInput(['employee_id' => $this->eigenerMa, 'type_id' => 'vacation', 'start_date' => '2026-03-02', 'end_date' => '2026-03-03']);

        $this->assertSame(200, $this->antwort(fn() => $controller->create([]))->status);
        $this->assertSame(['absence_create_self' => 'Pia Planer'], $this->aktionen());
    }
}
