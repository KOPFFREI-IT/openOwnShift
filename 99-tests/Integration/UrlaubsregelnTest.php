<?php
/**
 * Urlaubsregeln je Jahr („Vergangene Jahre fest“): Ändert jemand die Urlaubseinstellungen, gelten für die
 * abgeschlossenen Jahre weiter die bisherigen Regeln (gesichert in
 * leave_rules), die neue Regel ab dem laufenden Jahr; der Übertrag ins
 * laufende Jahr verfällt noch nach der bisherigen Regel. Die Konten bleiben aus
 * den Buchungen abgeleitet. Gerechnet wird relativ zum laufenden Jahr.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class UrlaubsregelnTest extends TestCase
{
    private int $jahr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->jahr = (int)date('Y');
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    private function speichereEinstellungen(array $werte, bool $bestaetigt = true): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $controller->setInput($bestaetigt ? $werte + ['confirm_entitlements' => true] : $werte);
        return $this->antwort(fn() => $controller->updateSettings([]));
    }

    private function mitarbeiter(string $name, string $arbeitstage = '1,2,3,4,5'): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        $this->db->prepare("UPDATE employees SET work_days = ?, work_days_strict = 1, annual_leave_days = NULL WHERE id = ?")
            ->execute([$arbeitstage, $id]);
        return $id;
    }

    private function kontingent(string $maId, int $jahr, float $anspruch = 30, int $vonHand = 0): int
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement, entitlement_manual) VALUES (?, 'vacation', ?, ?, ?)")
            ->execute([$maId, $jahr, $anspruch, $vonHand]);
        return (int)$this->db->lastInsertId();
    }

    private function abwesenheit(string $maId, string $von, string $bis, float $tage, string $typ = 'vacation'): int
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, ?, ?, ?, 'approved', ?)")
            ->execute([$maId, $typ, $von, $bis, $tage]);
        return (int)$this->db->lastInsertId();
    }

    private function eingeplant(string $maId, string $datum): void
    {
        $bereich = $this->createBereich('Lager ' . $maId . $datum);
        $schicht = $this->createSchicht($bereich['id']);
        $this->createZuweisung((int)substr($datum, 0, 4), (int)date('W', strtotime($datum)), $maId, (string)$schicht['id'], $datum);
    }

    private function urlaubskonto(string $maId, int $jahr): array
    {
        return (new \LeaveAllowanceService($this->db))->allowancesOf($maId, $jahr)['vacation'];
    }

    /**
     * Konten der abgeschlossenen Jahre ganz, des laufenden Jahres Übertrag und
     * Verfall (die neue Regel gilt dort nur für den Anspruch)
     *
     * @param list<string> $maIds
     * @return array<string, list<mixed>>
     */
    private function vergangeneKonten(array $maIds): array
    {
        $konten = [];
        foreach ($maIds as $maId) {
            for ($jahr = $this->jahr - 4; $jahr < $this->jahr; $jahr++) {
                $k = $this->urlaubskonto($maId, $jahr);
                $konten["$maId|$jahr"] = [(float)$k['entitlement'], (float)$k['carry_over'], $k['carry_over_expires_on'],
                    (float)$k['expired_days'], (float)$k['available'], (float)$k['available_after_requests']];
            }
            $k = $this->urlaubskonto($maId, $this->jahr);
            $konten["$maId|{$this->jahr}"] = [(float)$k['carry_over'], $k['carry_over_expires_on'], (float)$k['expired_days']];
        }
        return $konten;
    }

    /**
     * Anna mit Lücke im zweiten Jahr, Bert im ersten Jahr ausgeschieden, Carla
     * in Teilzeit (Mo/Mi/Fr) nur eingeplant (Anspruch anteilig aus den
     * Einstellungen, ohne Zeilen), Emil mit Übertrag von Hand im Vorjahr
     *
     * @return list<string>
     */
    private function belegschaft(): array
    {
        $b = $this->jahr - 3;
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $b);
        $this->abwesenheit($anna, "$b-05-08", "$b-05-12", 5);
        $this->kontingent($anna, $b + 2);
        $this->abwesenheit($anna, ($b + 2) . '-02-02', ($b + 2) . '-02-13', 10);
        $this->kontingent($anna, $this->jahr);

        $bert = $this->mitarbeiter('Bert');
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = '$bert'");
        $this->kontingent($bert, $b);
        $this->abwesenheit($bert, "$b-05-08", "$b-05-12", 5);

        $carla = $this->mitarbeiter('Carla', '1,3,5');
        $this->eingeplant($carla, ($b + 1) . '-03-04');
        $this->eingeplant($carla, ($b + 2) . '-03-03');
        $this->abwesenheit($carla, ($b + 2) . '-10-05', ($b + 2) . '-10-09', 3, 'sick');

        $emil = $this->mitarbeiter('Emil');
        $vorjahr = $this->kontingent($emil, $this->jahr - 1);
        $this->db->exec("UPDATE leave_allowances SET carry_over = 7 WHERE id = $vorjahr");
        $this->abwesenheit($emil, ($this->jahr - 1) . '-08-03', ($this->jahr - 1) . '-08-07', 5);
        return [$anna, $bert, $carla, $emil];
    }

    public function testEinstellungsaenderungAendertKeinenWertAbgeschlossenerJahre(): void
    {
        $leute = $this->belegschaft();
        $vorher = $this->vergangeneKonten($leute);
        $this->assertSame(18.0, $vorher[$leute[2] . '|' . ($this->jahr - 2)][0], 'Carla: 30 Tage anteilig für drei von fünf Tagen');

        $antwort = $this->speichereEinstellungen([
            'default_annual_days' => '25', 'part_time_pro_rata' => '0', 'counted_weekdays' => '1,2,3,4,5,6', 'carry_over_expiry_months' => '12',
        ]);
        $this->assertSame(200, $antwort->status);
        $this->assertSame(range($this->jahr - 3, $this->jahr - 1), $antwort->nutzdaten()['rules_kept_years']);
        $this->assertSame($vorher, $this->vergangeneKonten($leute));

        // Die neue Regel gilt ab dem laufenden Jahr
        $this->assertSame(25.0, (float)$this->urlaubskonto($leute[0], $this->jahr)['entitlement']);
        $this->assertSame(25.0, (float)$this->urlaubskonto($leute[2], $this->jahr)['entitlement'], 'Nicht mehr anteilig');
        $this->assertSame(($this->jahr + 1) . '-12-31', $this->urlaubskonto($leute[0], $this->jahr + 1)['carry_over_expires_on']);

        // Auch ein zweiter Wechsel im selben Jahr lässt die abgeschlossenen Jahre, wie sie waren
        $antwort = $this->speichereEinstellungen(['carry_over_mode' => 'manual']);
        $this->assertSame([], $antwort->nutzdaten()['rules_kept_years']);
        $this->assertSame($vorher, $this->vergangeneKonten($leute));
        $this->assertSame(0.0, (float)$this->urlaubskonto($leute[0], $this->jahr + 1)['carry_over'], 'Ab dem laufenden Jahr gilt „manuell“');
    }

    public function testRueckwirkendeBuchungImAbgeschlossenenJahrWirktAufsFolgejahr(): void
    {
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $this->jahr - 1);
        $this->kontingent($anna, $this->jahr);
        $this->setting('leave', 'carry_over_expiry_months', '12');
        $this->speichereEinstellungen(['carry_over_expiry_months' => '6']);
        $this->assertSame(30.0, (float)$this->urlaubskonto($anna, $this->jahr)['carry_over']);

        // Nachträglich im Vorjahr gebucht: der Übertrag sinkt, wie ohne die Änderung
        $spaet = $this->abwesenheit($anna, ($this->jahr - 1) . '-12-01', ($this->jahr - 1) . '-12-04', 4);
        $this->assertSame(26.0, (float)$this->urlaubskonto($anna, $this->jahr)['carry_over']);
        $this->assertSame("{$this->jahr}-12-31", $this->urlaubskonto($anna, $this->jahr)['carry_over_expires_on'], 'Verfall nach der bisherigen Regel');

        // ... und storniert
        $this->db->exec("UPDATE absences SET status = 'cancelled' WHERE id = $spaet");
        $this->assertSame(30.0, (float)$this->urlaubskonto($anna, $this->jahr)['carry_over']);
    }

    public function testBerechnungstageGeltenNachDerRegelDesJahres(): void
    {
        $this->speichereEinstellungen(['counted_weekdays' => '1,2,3,4,5,6']);
        $validation = new \ValidationService($this->db);

        // Eine ganze Woche (Montag bis Sonntag) im Vorjahr und im laufenden Jahr
        $woche = fn(int $jahr) => [date('Y-m-d', strtotime("monday $jahr-06-07")), date('Y-m-d', strtotime("monday $jahr-06-07 +6 days"))];
        $this->assertSame(5.0, (float)$validation->calculateWorkdays(...$woche($this->jahr - 1)));
        $this->assertSame(6.0, (float)$validation->calculateWorkdays(...$woche($this->jahr)));
    }

    public function testStandardAnspruchGiltFuerDasLaufendeJahr(): void
    {
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $this->jahr - 1);
        $this->kontingent($anna, $this->jahr);
        $bert = $this->mitarbeiter('Bert');
        $this->eingeplant($bert, ($this->jahr - 1) . '-03-03');
        $carla = $this->mitarbeiter('Carla');
        $this->kontingent($carla, $this->jahr, 28, 1);
        // Dora: Teilzeit ab Jahresmitte, anteilig nach geänderten Mitarbeiterdaten
        $dora = $this->mitarbeiter('Dora');
        $this->kontingent($dora, $this->jahr, 22.5);

        $antwort = $this->speichereEinstellungen(['default_annual_days' => '25']);

        $this->assertSame(1, $antwort->nutzdaten()['entitlements_updated']);
        $this->assertSame(25.0, (float)$this->urlaubskonto($anna, $this->jahr)['entitlement']);
        $this->assertSame(25.0, (float)$this->urlaubskonto($bert, $this->jahr)['entitlement'], 'Ohne Zeile: Anspruch der neuen Regel');
        $this->assertSame(28.0, (float)$this->urlaubskonto($carla, $this->jahr)['entitlement'], 'Von Hand bleibt');
        $this->assertSame(22.5, (float)$this->urlaubskonto($dora, $this->jahr)['entitlement'], 'Anders angepasst bleibt');
        $this->assertSame(30.0, (float)$this->urlaubskonto($anna, $this->jahr - 1)['entitlement']);
        $this->assertSame(30.0, (float)$this->urlaubskonto($bert, $this->jahr - 1)['entitlement'], 'Abgeschlossenes Jahr nach der bisherigen Regel');
        $this->assertSame(30.0, (float)$this->urlaubskonto($bert, $this->jahr)['carry_over']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_allowances WHERE employee_id = '$bert'")->fetchColumn(),
            'Keine Zeilen angelegt');
    }

    public function testGeaenderterAnspruchNurNachBestaetigung(): void
    {
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $this->jahr);
        $this->kontingent($anna, $this->jahr + 1);
        $this->kontingent($anna, $this->jahr - 1);
        $bert = $this->mitarbeiter('Bert');
        $this->kontingent($bert, $this->jahr, 28, 1);

        // Ohne Bestätigung: 409 mit der Anzahl der Konten, nichts gespeichert
        $antwort = $this->speichereEinstellungen(['default_annual_days' => '25', 'auto_approve' => '1'], false);
        $this->assertSame(409, $antwort->status);
        $this->assertSame('entitlements_change', $antwort->code());
        $this->assertSame(2, $antwort->daten['error']['count']);
        $this->assertSame($this->jahr, $antwort->daten['error']['year']);
        $this->assertStringContainsString("von 2 Konten im laufenden Jahr ({$this->jahr})", (string)$antwort->fehler());
        $this->assertSame(30.0, (float)$this->urlaubskonto($anna, $this->jahr)['entitlement']);
        $this->assertFalse($this->storedSetting('leave', 'default_annual_days'));
        $this->assertFalse($this->storedSetting('leave', 'auto_approve'));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_rules")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn());

        // Ändert sich kein Anspruch, braucht es keine Bestätigung
        $this->assertSame(200, $this->speichereEinstellungen(['carry_over_expiry_months' => '6'], false)->status);

        $antwort = $this->speichereEinstellungen(['default_annual_days' => '25']);
        $this->assertSame(200, $antwort->status);
        $this->assertSame(2, $antwort->nutzdaten()['entitlements_updated']);
        $this->assertSame(25.0, (float)$this->urlaubskonto($anna, $this->jahr + 1)['entitlement']);
    }

    public function testKuerzereVerfallsfristLaesstDenVerfallDesLaufendenJahres(): void
    {
        // Verfall Ende Dezember: im laufenden Jahr noch nicht vorbei, egal an welchem Tag der Test läuft
        $anna = $this->mitarbeiter('Anna');
        $this->setting('leave', 'carry_over_expiry_months', '12');
        $this->kontingent($anna, $this->jahr - 1);
        $this->kontingent($anna, $this->jahr);
        $this->assertSame(60.0, (float)$this->urlaubskonto($anna, $this->jahr)['available']);

        $this->speichereEinstellungen(['carry_over_expiry_months' => '3']);

        $konto = $this->urlaubskonto($anna, $this->jahr);
        $this->assertSame("{$this->jahr}-12-31", $konto['carry_over_expires_on']);
        $this->assertSame(0.0, (float)$konto['expired_days'], 'Nicht sofort verfallen');
        $this->assertSame(60.0, (float)$konto['available']);
        $this->assertSame(($this->jahr + 1) . '-03-31', $this->urlaubskonto($anna, $this->jahr + 1)['carry_over_expires_on'],
            'Die neue Frist gilt ab dem Übertrag ins nächste Jahr');
    }

    public function testKeinVerfallBleibtBeimWechselInDenVerfallsmodus(): void
    {
        // Modus „manuell“: Überträge von Hand ohne Datum verfallen nicht
        $anna = $this->mitarbeiter('Anna');
        $this->setting('leave', 'carry_over_mode', 'manual');
        $vorjahr = $this->kontingent($anna, $this->jahr - 1);
        $laufend = $this->kontingent($anna, $this->jahr);
        $this->db->exec("UPDATE leave_allowances SET carry_over = 10 WHERE id = $vorjahr");
        $this->db->exec("UPDATE leave_allowances SET carry_over = 8 WHERE id = $laufend");
        $this->abwesenheit($anna, ($this->jahr - 1) . '-06-02', ($this->jahr - 1) . '-06-12', 9);
        $vorher = [$this->urlaubskonto($anna, $this->jahr - 1)['available'], $this->urlaubskonto($anna, $this->jahr)['available']];
        $this->assertEquals([31.0, 38.0], $vorher);

        $this->speichereEinstellungen(['carry_over_mode' => 'expire']);

        $this->assertEquals($vorher, [$this->urlaubskonto($anna, $this->jahr - 1)['available'], $this->urlaubskonto($anna, $this->jahr)['available']]);
        $this->assertNull($this->urlaubskonto($anna, $this->jahr)['carry_over_expires_on']);
    }

    public function testProtokollNenntDieGesichertenJahre(): void
    {
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $this->jahr - 2);

        $this->speichereEinstellungen(['carry_over_expiry_months' => '6']);

        $eintrag = $this->db->query("SELECT * FROM audit_log WHERE action = 'leave_rules_keep'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $eintrag);
        $werte = json_decode((string)$eintrag[0]['new_data'], true);
        $this->assertSame([$this->jahr - 2, $this->jahr - 1], $werte['years']);
        $this->assertSame('3', $werte['rules']['carry_over_expiry_months']);
        $this->assertSame(['carry_over_expiry_months'], $werte['changed_settings']);
        $this->assertSame(['3', '3'], $this->db->query("SELECT carry_over_expiry_months FROM leave_rules ORDER BY year")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_allowances WHERE carry_over IS NOT NULL")->fetchColumn(),
            'Keine Werte festgeschrieben');
    }

    public function testUnveraenderteEinstellungenSichernNichts(): void
    {
        $anna = $this->mitarbeiter('Anna');
        $this->kontingent($anna, $this->jahr - 1);

        $antwort = $this->speichereEinstellungen(['carry_over_mode' => 'expire', 'counted_weekdays' => '1,2,3,4,5', 'auto_approve' => '1']);

        $this->assertSame([], $antwort->nutzdaten()['rules_kept_years']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM leave_rules")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'leave_rules_keep'")->fetchColumn());
    }

    public function testJahreVorDerErstenGesichertenRegelFolgenIhr(): void
    {
        // Gesichert nur ab dem Vorjahr (keine älteren Daten); später nacherfasste ältere Jahre rechnen ebenso nach der alten Regel
        $this->speichereEinstellungen(['default_annual_days' => '25']);
        $this->assertSame([$this->jahr - 1], array_map('intval', $this->db->query("SELECT year FROM leave_rules")->fetchAll(\PDO::FETCH_COLUMN)));

        $anna = $this->mitarbeiter('Anna');
        $this->eingeplant($anna, ($this->jahr - 3) . '-03-03');
        $this->assertSame(30.0, (float)$this->urlaubskonto($anna, $this->jahr - 3)['entitlement']);
        $this->assertSame(25.0, (float)$this->urlaubskonto($anna, $this->jahr)['entitlement']);
    }
}
