<?php
/**
 * Abwesenheitstyp ändern: nicht gesendete Felder (hat_kontingent,
 * halbe_tage_erlaubt, erfordert_genehmigung) bleiben unverändert, sonst ginge
 * die Kontingent-Konfiguration verloren (die Oberfläche sendet sie nicht mit).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class AbwesenheitstypUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);

        // Typ 'vacation' mit voller Kontingent-Konfiguration
        $this->db->exec("INSERT OR REPLACE INTO absence_types
            (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, requires_approval, lead_time_days)
            VALUES ('vacation','Urlaub','#22c55e',1,1,1,0,7)");
    }

    private function aendern(string $id, array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->update(['id' => $id]));
    }

    private function flags(): array
    {
        return $this->db->query("SELECT name, color, requestable_by_employee, has_allowance, half_days_allowed, requires_approval, lead_time_days
                                 FROM absence_types WHERE id='vacation'")->fetch(\PDO::FETCH_ASSOC);
    }

    public function testEditOhneFlagsBehaeltKontingentKonfiguration(): void
    {
        // Frontend-Edit-Modal sendet nur name, color, beantragbar_durch_ma, vorlaufzeit_tage
        $antwort = $this->aendern('vacation', [
            'name' => 'Urlaub', 'color' => '#16a34a',
            'requestable_by_employee' => 1, 'lead_time_days' => 14,
        ]);
        $this->assertSame(200, $antwort->status);

        $f = $this->flags();
        $this->assertSame(1, (int)$f['has_allowance'], 'has_allowance darf nicht verloren gehen');
        $this->assertSame(1, (int)$f['half_days_allowed'], 'half_days_allowed darf nicht verloren gehen');
        $this->assertSame(0, (int)$f['requires_approval'], 'requires_approval darf nicht zurückgesetzt werden');
        $this->assertSame(14, (int)$f['lead_time_days'], 'lead_time_days soll aktualisiert werden');
        $this->assertSame('#16a34a', $f['color'], 'color soll aktualisiert werden');
    }

    public function testToggleAendertNurBeantragbar(): void
    {
        // Beantragbar-Toggle für einen anderen Typ sendet nur beantragbar_durch_ma
        $this->db->exec("INSERT OR REPLACE INTO absence_types
            (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, requires_approval, lead_time_days)
            VALUES ('gleitzeit','Gleitzeit','#3b82f6',0,1,1,0,3)");

        $this->assertSame(200, $this->aendern('gleitzeit', ['requestable_by_employee' => 1])->status);

        $f = $this->db->query("SELECT requestable_by_employee, has_allowance, half_days_allowed, requires_approval
                               FROM absence_types WHERE id='gleitzeit'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int)$f['requestable_by_employee']);
        $this->assertSame(1, (int)$f['has_allowance'], 'Toggle darf has_allowance nicht ändern');
        $this->assertSame(1, (int)$f['half_days_allowed'], 'Toggle darf half_days_allowed nicht ändern');
    }

    public function testUmbenennenAufVergebenenNamenWirdGemeldet(): void
    {
        $antwort = $this->aendern('training', ['name' => 'Elternzeit']);
        $this->assertSame(409, $antwort->status);
        $this->assertSame('name_taken', $antwort->code());
        $this->assertSame(200, $this->aendern('training', ['name' => 'Fortbildung'])->status, 'eigener Name bleibt erlaubt');
        $this->assertSame('Fortbildung', $this->db->query("SELECT name FROM absence_types WHERE id = 'training'")->fetchColumn());
    }

    public function testUrlaubDeaktivierenWirdAbgelehnt(): void
    {
        $this->assertSame(400, $this->aendern('vacation', ['requestable_by_employee' => 0])->status);
    }

    private function loeschen(string $id): ControllerAntwort
    {
        $controller = new class($this->db) extends \AbsenceTypesController { use EingabeSetzen; };
        return $this->antwort(fn() => $controller->delete(['id' => $id]));
    }

    public function testUrlaubKannNichtGeloeschtWerden(): void
    {
        $this->assertSame(400, $this->loeschen('vacation')->status);
        $this->assertNotFalse($this->db->query("SELECT 1 FROM absence_types WHERE id='vacation'")->fetchColumn());
    }

    public function testVerwendeterTypKannNichtGeloeschtWerden(): void
    {
        $ma = $this->createMitarbeiter();
        $this->db->exec("INSERT OR IGNORE INTO absence_types (id, name, color) VALUES ('kur', 'Kur', '#888888')");
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'kur', '2026-05-01', '2026-05-02', 'approved', 2)")
            ->execute([$ma['id']]);

        $this->assertSame(409, $this->loeschen('kur')->status);
    }

    public function testBetriebsferienKannNichtGeloeschtWerden(): void
    {
        $this->assertSame(400, $this->loeschen('company_holiday')->status);
        $this->assertNotFalse($this->db->query("SELECT 1 FROM absence_types WHERE id='company_holiday'")->fetchColumn());
    }

    public function testTypMitKontingentenKannNichtGeloeschtWerden(): void
    {
        $ma = $this->createMitarbeiter();
        $this->db->exec("INSERT OR IGNORE INTO absence_types (id, name, color, has_allowance) VALUES ('kur', 'Kur', '#888888', 1)");
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'kur', 2026, 5)")
            ->execute([$ma['id']]);

        $antwort = $this->loeschen('kur');

        $this->assertSame(409, $antwort->status);
        $this->assertStringContainsString('Kontingent', $antwort->fehler());
    }
}
