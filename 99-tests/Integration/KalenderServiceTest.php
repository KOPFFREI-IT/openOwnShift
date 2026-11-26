<?php
/**
 * Inhalt der Mitarbeiterkalender (Abo, Wochen-Export, ZIP, E-Mail).
 */

declare(strict_types=1);

namespace Tests\Integration;

use CalendarService;
use Tests\TestCase;

class KalenderServiceTest extends TestCase
{
    // KW 3/2026: Montag 12.01. bis Sonntag 18.01.
    private const JAHR = 2026;
    private const KW = 3;
    private const MONTAG = '2026-01-12';

    private string $areaId;
    private string $schichtId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->areaId = $this->createBereich('Kasse, vorne')['id'];
        $this->schichtId = (string)$this->createSchicht($this->areaId, [
            'year' => self::JAHR, 'week' => self::KW, 'name' => 'Früh', 'start_time' => '06:00', 'end_time' => '14:00', 'hours' => 8.0,
        ])['id'];
    }

    public function testWocheEnthaeltSchichtMitPausenKollegenUndLeitung(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $ben = $this->createMitarbeiter('Ben');
        $lea = $this->createLeitung('Lea');
        $this->createZuweisung(self::JAHR, self::KW, $anna['id'], $this->schichtId, self::MONTAG);
        $this->createZuweisung(self::JAHR, self::KW, $ben['id'], $this->schichtId, self::MONTAG);
        // Die Schichtleitung steht auch im Dienstplan, zählt aber nicht als Kollegin
        $this->createZuweisung(self::JAHR, self::KW, $lea['id'], $this->schichtId, self::MONTAG);
        $this->leitungZuweisen($lea['id']);
        $this->db->prepare("INSERT INTO shift_breaks (shift_id, start_time, end_time) VALUES (?, '10:00', '10:30')")
            ->execute([$this->schichtId]);

        $text = $this->entfalten($this->service()->week($anna['id'], self::JAHR, self::KW)->text());

        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260112T060000', $text);
        $this->assertStringContainsString('SUMMARY:Früh - Kasse\\, vorne', $text);
        $this->assertStringContainsString('Zeit: 06:00 - 14:00 (7.5 h)\\nPausen: 10:00-10:30 (30 Min.)', $text);
        $this->assertStringContainsString('Schichtleitung: Lea', $text);
        $this->assertStringContainsString("Kollegen: Ben\r\n", $text);
    }

    public function testKollegenUndLeitungLassenSichAbschalten(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $ben = $this->createMitarbeiter('Ben');
        $this->createZuweisung(self::JAHR, self::KW, $anna['id'], $this->schichtId, self::MONTAG);
        $this->createZuweisung(self::JAHR, self::KW, $ben['id'], $this->schichtId, self::MONTAG);
        $this->leitungZuweisen($this->createLeitung('Lea')['id']);
        $this->setting('portal', 'show_colleagues', '0');
        $this->setting('portal', 'show_lead', '0');

        $text = $this->service()->week($anna['id'], self::JAHR, self::KW)->text();

        $this->assertStringNotContainsString('Ben', $text);
        $this->assertStringNotContainsString('Lea', $text);
    }

    public function testSchichtleitungSiehtIhreSchichtUndIstEingeplant(): void
    {
        $lea = $this->createLeitung('Lea');
        $this->leitungZuweisen($lea['id']);

        $text = $this->service()->week($lea['id'], self::JAHR, self::KW)->text();

        $this->assertStringContainsString('Funktion: Schichtleitung', $text);
        $this->assertSame(['Lea'], array_column($this->service()->scheduledEmployees(self::JAHR, self::KW), 'name'));
    }

    public function testMailempfaengerNurAktivMitAdresseInFreigegebenemBereich(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $ben = $this->createMitarbeiter('Ben');
        $carl = $this->createMitarbeiter('Carl');
        $lea = $this->createLeitung('Lea');
        $setze = $this->db->prepare("UPDATE employees SET email = ?, active = ? WHERE id = ?");
        $setze->execute(['anna@example.test', 1, $anna['id']]);
        $setze->execute(['ben@example.test', 0, $ben['id']]);
        $setze->execute([null, 1, $carl['id']]);
        $setze->execute(['lea@example.test', 1, $lea['id']]);
        foreach ([$anna, $ben, $carl] as $ma) {
            $this->createZuweisung(self::JAHR, self::KW, $ma['id'], $this->schichtId, self::MONTAG);
        }
        $this->leitungZuweisen($lea['id']);

        // Nicht freigegeben: niemand bekommt die Woche per Mail
        $this->assertSame([], $this->service()->releasedWeekRecipients(self::JAHR, self::KW));

        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (?, ?, ?)")->execute([self::JAHR, self::KW, $this->areaId]);
        $this->assertSame(['Anna', 'Lea'], array_column($this->service()->releasedWeekRecipients(self::JAHR, self::KW), 'name'));
    }

    public function testAboEnthaeltNurFreigegebeneWochen(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $montag = new \DateTimeImmutable('monday next week');
        $jahr = (int)$montag->format('o');
        $kw = (int)$montag->format('W');
        $schicht = (string)$this->createSchicht($this->areaId, ['year' => $jahr, 'week' => $kw, 'name' => 'Spät'])['id'];
        $this->createZuweisung($jahr, $kw, $anna['id'], $schicht, $montag->format('Y-m-d'));

        $this->assertStringNotContainsString('Spät', $this->service()->feed($anna['id'])->text());

        $this->db->prepare("INSERT INTO week_releases (year, week, area_id) VALUES (?, ?, ?)")->execute([$jahr, $kw, $this->areaId]);
        $this->assertStringContainsString('SUMMARY:Spät', $this->service()->feed($anna['id'])->text());
    }

    public function testAbwesenheitenNurWirksamUndOhneNotiz(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $typ = $this->db->query("SELECT id, name FROM absence_types ORDER BY id LIMIT 1")->fetch();
        $einfuegen = $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, note, status) VALUES (?, ?, ?, ?, ?, ?)
        ");
        $einfuegen->execute([$anna['id'], $typ['id'], '2026-01-13', '2026-01-14', 'Arzttermin vertraulich', 'approved']);
        $einfuegen->execute([$anna['id'], $typ['id'], '2026-01-16', '2026-01-16', null, 'rejected']);

        $text = $this->service()->week($anna['id'], self::JAHR, self::KW)->text();

        $this->assertStringContainsString("DTSTART;VALUE=DATE:20260113\r\nDTEND;VALUE=DATE:20260115", $text);
        $this->assertStringNotContainsString('20260116', $text);
        $this->assertStringNotContainsString('vertraulich', $text);
        $this->assertStringContainsString('SUMMARY:' . \IcsCalendar::escape($typ['name']), $text);

        $this->setting('portal', 'show_absences', '0');
        $this->assertStringNotContainsString('20260113', $this->service()->week($anna['id'], self::JAHR, self::KW)->text());
    }

    public function testBetriebsferienNurFuerBetroffeneMitarbeiter(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $ben = $this->createMitarbeiter('Ben');
        $this->db->exec("INSERT INTO company_holidays (start_date, end_date, label, applies_to_all) VALUES ('2026-01-15', '2026-01-16', 'Inventur', 0)");
        $this->db->prepare("INSERT INTO company_holiday_employees (company_holiday_id, employee_id) VALUES (?, ?)")
            ->execute([$this->db->lastInsertId(), $anna['id']]);

        $this->assertStringContainsString('Betriebsferien: Inventur', $this->service()->week($anna['id'], self::JAHR, self::KW)->text());
        $this->assertStringNotContainsString('Inventur', $this->service()->week($ben['id'], self::JAHR, self::KW)->text());
    }

    public function testRegionaleFeiertageNurImEingestelltenBundesland(): void
    {
        $anna = $this->createMitarbeiter('Anna');
        $this->setting('shifts', 'state', 'BE');
        $this->db->exec("INSERT INTO public_holidays (date, name, state) VALUES ('2026-01-13', 'Nur Bayern', 'BY'), ('2026-01-14', 'Nur Berlin', 'BE')");

        $text = $this->service()->week($anna['id'], self::JAHR, self::KW)->text();

        $this->assertStringContainsString('SUMMARY:Nur Berlin', $text);
        $this->assertStringNotContainsString('Nur Bayern', $text);
    }

    public function testVorDerFreigabeNurSchichtenDerGenanntenBereiche(): void
    {
        // Anna arbeitet in zwei Bereichen; die Woche ist nirgends freigegeben
        $anna = $this->createMitarbeiter('Anna');
        $lager = $this->createBereich('Lager')['id'];
        $spaet = (string)$this->createSchicht($lager, ['year' => self::JAHR, 'week' => self::KW, 'name' => 'Spät', 'start_time' => '14:00', 'end_time' => '22:00'])['id'];
        $this->createZuweisung(self::JAHR, self::KW, $anna['id'], $this->schichtId, self::MONTAG);
        $this->createZuweisung(self::JAHR, self::KW, $anna['id'], $spaet, '2026-01-13');

        $alle = $this->service()->week($anna['id'], self::JAHR, self::KW)->text();
        $leitungKasse = $this->service()->week($anna['id'], self::JAHR, self::KW, [$this->areaId])->text();
        $keine = $this->service()->week($anna['id'], self::JAHR, self::KW, [])->text();

        $this->assertStringContainsString('SUMMARY:Spät', $alle);
        $this->assertStringContainsString('SUMMARY:Früh', $leitungKasse);
        $this->assertStringNotContainsString('SUMMARY:Spät', $leitungKasse);
        $this->assertStringNotContainsString('SUMMARY:', $keine);
    }

    public function testUnbekannterMitarbeiterErgibtKeinenKalender(): void
    {
        $this->assertNull($this->service()->week('gibt-es-nicht', self::JAHR, self::KW));
    }

    private function service(): CalendarService
    {
        return new CalendarService($this->db);
    }

    private function createLeitung(string $name): array
    {
        $ma = $this->createMitarbeiter($name);
        $this->db->prepare("UPDATE employees SET can_lead = 1 WHERE id = ?")->execute([$ma['id']]);
        return $ma;
    }

    private function leitungZuweisen(string $employeeId): void
    {
        $this->db->prepare("INSERT INTO assignments (as_lead, year, week, shift_id, date, employee_id) VALUES (1, ?, ?, ?, ?, ?)")
            ->execute([self::JAHR, self::KW, $this->schichtId, self::MONTAG, $employeeId]);
    }

    private function entfalten(string $text): string
    {
        return str_replace("\r\n ", '', $text);
    }
}
