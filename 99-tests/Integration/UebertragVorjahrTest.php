<?php
/**
 * Übertrag aus dem Vorjahr (F2): abgeleitet aus dem Resturlaub des Vorjahres,
 * außer er ist von Hand gesetzt. Spätere Buchungen und Stornos im Vorjahr
 * wirken sofort; fehlt das Kontingent des Vorjahres, gilt der Anspruch aus den
 * Mitarbeiterdaten, wenn der Mitarbeiter dabei war. Gerechnet wird mit
 * vergangenen Jahren, damit das Ergebnis nicht vom Tag des Testlaufs abhängt.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class UebertragVorjahrTest extends TestCase
{
    private const ALT = 2024;
    private const NEU = 2025;

    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function rufe(string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = new class($this->db) extends \LeaveAllowancesController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    /** Urlaubskonto des Jahres mit Übertrag und Verfügbarkeit */
    private function urlaubskonto(int $jahr): array
    {
        return (new \LeaveAllowanceService($this->db))->allowancesOf($this->maId, $jahr)['vacation'];
    }

    private function uebertrag(int $jahr): float
    {
        return (float)$this->urlaubskonto($jahr)['carry_over'];
    }

    private function kontingent(int $jahr, float $anspruch = 30): int
    {
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', ?, ?)")
            ->execute([$this->maId, $jahr, $anspruch]);
        return (int)$this->db->lastInsertId();
    }

    private function urlaub(string $von, string $bis, float $tage, string $status = 'approved'): int
    {
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days)
            VALUES (?, 'vacation', ?, ?, ?, ?)
        ")->execute([$this->maId, $von, $bis, $status, $tage]);
        return (int)$this->db->lastInsertId();
    }

    /** @return mixed gespeicherter Wert (NULL = aus dem Vorjahr) */
    private function gespeicherterUebertrag(int $id): mixed
    {
        return $this->db->query("SELECT carry_over FROM leave_allowances WHERE id = $id")->fetchColumn();
    }

    public function testNachtraeglicheBuchungUndStornoImVorjahrWirkenSofort(): void
    {
        $this->kontingent(self::ALT);
        $this->kontingent(self::NEU);
        $this->urlaub(self::ALT . '-07-01', self::ALT . '-07-12', 10);
        $this->assertSame(20.0, $this->uebertrag(self::NEU));

        // Nachträglich im alten Jahr gebucht
        $spaet = $this->urlaub(self::ALT . '-12-02', self::ALT . '-12-05', 4);
        $this->assertSame(16.0, $this->uebertrag(self::NEU));
        $_GET = ['year' => (string)self::NEU];
        $zeile = $this->rufe('list')->nutzdaten()[0];
        $this->assertSame(16.0, (float)$zeile['carry_over']);
        $this->assertSame(0, $zeile['carry_over_manual']);

        // ... und wieder storniert
        $this->db->exec("UPDATE absences SET status = 'cancelled' WHERE id = $spaet");
        $this->assertSame(20.0, $this->uebertrag(self::NEU));
    }

    public function testUebertragUeberMehrereJahre(): void
    {
        // 2023: 25 von 30 genommen -> 5 Übertrag nach 2024 (verfällt 31.03.2024)
        $this->kontingent(2023);
        $this->urlaub('2023-06-05', '2023-07-07', 25);
        $this->kontingent(self::ALT);
        // 8 Tage im Februar 2024: 5 aus dem Übertrag, 3 aus dem Anspruch
        $this->urlaub(self::ALT . '-02-05', self::ALT . '-02-14', 8);

        $this->assertSame(5.0, $this->uebertrag(self::ALT));
        $this->assertSame(0.0, (float)$this->urlaubskonto(self::ALT)['expired_days']);
        $this->assertSame(27.0, $this->uebertrag(self::NEU));
    }

    public function testFehltDasKontingentDesAltenJahresGiltDerAnspruchAusDenMitarbeiterdaten(): void
    {
        // Zwei Wochen Urlaub im alten Jahr, aber keine Kontingentzeile
        $this->urlaub(self::ALT . '-07-01', self::ALT . '-07-12', 10);

        $this->assertSame(20.0, $this->uebertrag(self::NEU), 'Wie in der Kontoanzeige: 30 Tage Anspruch minus 10 genommen');
    }

    public function testWerImAltenJahrNochNichtDabeiWarBekommtKeinenUebertrag(): void
    {
        $this->assertSame(0.0, $this->uebertrag(self::NEU));
    }

    public function testAbgelehnterAntragOderFruehereJahreBelegenKeineZugehoerigkeit(): void
    {
        // Früher im Betrieb (Kontingent 2022), 2024 nur ein abgelehnter Antrag
        $this->kontingent(2022);
        $this->urlaub(self::ALT . '-12-02', self::ALT . '-12-06', 5, 'rejected');

        $this->assertSame(0.0, $this->uebertrag(self::NEU), 'Sonst würde ein voller Jahresanspruch übertragen');
    }

    public function testOffenerAntragVorDemVerfallWirdNichtDoppeltAbgezogen(): void
    {
        // Übertrag 5 bis 31.03., offener Antrag über 3 Tage im Februar
        $id = $this->kontingent(self::ALT);
        $this->db->exec("UPDATE leave_allowances SET carry_over = 5, carry_over_expires_on = '" . self::ALT . "-03-31' WHERE id = $id");
        $antrag = $this->urlaub(self::ALT . '-02-05', self::ALT . '-02-07', 3, 'requested');

        // 30 + 5 − 3 beantragt − 2 verfallen (vom Übertrag bleiben nach dem Antrag 2 ungenutzt)
        $this->assertSame(2.0, (float)(new \LeaveAllowanceService($this->db))->calculateAvailability(
            $this->urlaubskonto(self::ALT), null, 0.0, true)['expired_days']);
        $this->assertSame(30.0, $this->uebertrag(self::NEU));

        // Abgelehnt: der ganze Übertrag ist verfallen, der Anspruch bleibt
        $this->db->exec("UPDATE absences SET status = 'rejected' WHERE id = $antrag");
        $this->assertSame(30.0, $this->uebertrag(self::NEU));
    }

    public function testVonHandGesetzterUebertragBleibt(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        $this->urlaub(self::ALT . '-07-01', self::ALT . '-07-12', 10);

        $this->assertSame(200, $this->rufe('update',
            ['entitlement' => 30, 'carry_over' => 12, 'entitlement_manual' => 0], ['id' => $neu])->status);
        $this->urlaub(self::ALT . '-12-02', self::ALT . '-12-05', 4);

        $konto = $this->urlaubskonto(self::NEU);
        $this->assertSame(12.0, (float)$konto['carry_over'], 'Spätere Buchungen im Vorjahr ändern einen Wert von Hand nicht');
        $this->assertSame(1, $konto['carry_over_manual']);
        $this->assertSame(self::NEU . '-03-31', $konto['carry_over_expires_on']);
    }

    public function testFreigegebenerUebertragFolgtWiederDemVorjahr(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 12, 'entitlement_manual' => 0], ['id' => $neu]);

        $this->rufe('update', ['entitlement' => 30, 'carry_over_manual' => 0, 'entitlement_manual' => 0], ['id' => $neu]);

        $this->assertNull($this->gespeicherterUebertrag($neu));
        $this->assertSame(30.0, $this->uebertrag(self::NEU));
    }

    public function testAendernOhneUebertragLaesstIhnAbgeleitet(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);

        $this->assertSame(200, $this->rufe('update', ['entitlement' => 28], ['id' => $neu])->status);
        // Unverändert mitgeschickt (wie aus dem Dialog) gilt er ebenfalls nicht als von Hand gesetzt
        $this->assertSame(200, $this->rufe('update', ['entitlement' => 28, 'carry_over' => 30, 'carry_over_manual' => 0], ['id' => $neu])->status);

        $this->assertNull($this->gespeicherterUebertrag($neu));
        $this->assertSame(30.0, $this->uebertrag(self::NEU));
    }

    public function testImModusManuellNurWerteVonHand(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        $this->setting('leave', 'carry_over_mode', 'manual');

        $this->assertSame(0.0, $this->uebertrag(self::NEU));
        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 4], ['id' => $neu]);
        $konto = $this->urlaubskonto(self::NEU);
        $this->assertSame(4.0, (float)$konto['carry_over']);
        $this->assertNull($konto['carry_over_expires_on'], 'Ohne Verfallsmodus kein Stichtag');
    }

    public function testDatenbereinigungSchreibtDenUebertragFest(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        $this->urlaub(self::ALT . '-07-01', self::ALT . '-07-12', 10);

        (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU);
        $this->db->exec("DELETE FROM leave_allowances WHERE year = " . self::ALT);
        $this->db->exec("DELETE FROM absences");

        $this->assertSame(20.0, (float)$this->gespeicherterUebertrag($neu));
        $this->assertSame(20.0, $this->uebertrag(self::NEU));
    }

    /** Im alten Jahr eingeplant: belegt, dass der Mitarbeiter dabei war, auch ohne Abwesenheiten */
    private function eingeplantImAltenJahr(): void
    {
        $bereich = $this->createBereich('Lager');
        $schicht = $this->createSchicht($bereich['id']);
        $this->createZuweisung(self::ALT, 27, $this->maId, (string)$schicht['id'], self::ALT . '-07-01');
    }

    public function testBereinigungSchreibtAuchEinenUebertragVonNullFest(): void
    {
        // Alles genommen, im alten Jahr auch eingeplant
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        $this->urlaub(self::ALT . '-06-01', self::ALT . '-07-12', 30);
        $this->eingeplantImAltenJahr();
        $this->assertSame(0.0, $this->uebertrag(self::NEU));

        $this->assertSame(1, (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU));
        $this->db->exec("DELETE FROM leave_allowances WHERE year = " . self::ALT);
        $this->db->exec("DELETE FROM absences");

        $this->assertSame(0.0, (float)$this->gespeicherterUebertrag($neu));
        $this->assertSame(0.0, $this->uebertrag(self::NEU), 'Sonst gälte der volle Anspruch aus den Mitarbeiterdaten als Übertrag');
        $this->assertSame(1, $this->urlaubskonto(self::NEU)['carry_over_frozen']);
    }

    public function testBereinigungBeruecksichtigtEinenKleinerenAnspruchVonHand(): void
    {
        // Anspruch im alten Jahr von Hand auf 10 gesetzt und genommen; nur die Kontingente werden gelöscht
        $alt = $this->kontingent(self::ALT, 10);
        $this->db->exec("UPDATE leave_allowances SET entitlement_manual = 1 WHERE id = $alt");
        $this->kontingent(self::NEU);
        $this->urlaub(self::ALT . '-07-01', self::ALT . '-07-14', 10);
        $this->assertSame(0.0, $this->uebertrag(self::NEU));

        (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU);
        $this->db->exec("DELETE FROM leave_allowances WHERE year = " . self::ALT);

        $this->assertSame(0.0, $this->uebertrag(self::NEU), 'Nicht 30 aus den Mitarbeiterdaten minus 10 genommen');
    }

    public function testBereinigungLegtFehlendeZeileFuerAnwesendeAn(): void
    {
        // Im alten Jahr nur eingeplant, ohne Kontingentzeilen: 30 Tage Rest aus den Mitarbeiterdaten
        $this->eingeplantImAltenJahr();

        (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU);
        $this->db->exec("DELETE FROM assignments");

        $this->assertSame(30.0, $this->uebertrag(self::NEU));
        $this->assertSame(1, $this->urlaubskonto(self::NEU)['carry_over_frozen']);
    }

    public function testKeinVerfallLaesstSichVonHandSetzenUndDurchEinDatumAufheben(): void
    {
        $neu = $this->kontingent(self::NEU);
        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 5, 'carry_over_no_expiry' => 1], ['id' => $neu]);
        $this->assertNull($this->urlaubskonto(self::NEU)['carry_over_expires_on'], 'Sonst gälte der 31.03. aus den Einstellungen');
        $this->assertSame(35.0, (float)$this->urlaubskonto(self::NEU)['available']);

        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 5, 'carry_over_expires_on' => self::NEU . '-06-30'], ['id' => $neu]);
        $this->assertSame(self::NEU . '-06-30', $this->urlaubskonto(self::NEU)['carry_over_expires_on']);
        $this->assertSame(0, (int)$this->db->query("SELECT carry_over_no_expiry FROM leave_allowances WHERE id = $neu")->fetchColumn());
    }

    /**
     * Alle Urlaubskonten aller Mitarbeiter in den Jahren um die Testdaten
     *
     * @return array<string, list<mixed>>
     */
    private function alleKonten(): array
    {
        $service = new \LeaveAllowanceService($this->db);
        $konten = [];
        foreach ($this->db->query("SELECT id FROM employees ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            for ($jahr = 2021; $jahr <= 2028; $jahr++) {
                $k = $service->allowancesOf((string)$id, $jahr)['vacation'];
                $konten["$id|$jahr"] = [(float)$k['entitlement'], (float)$k['carry_over'], $k['carry_over_expires_on'],
                    (float)$k['expired_days'], (float)$k['available'], (float)$k['available_after_requests']];
            }
        }
        return $konten;
    }

    /**
     * Lücke und Ausgeschiedene: Anna ohne Daten 2024 (z. B. Elternzeit nicht
     * erfasst), Bert 2023 ausgeschieden
     */
    private function lueckeUndAusgeschiedener(): void
    {
        $this->setting('leave', 'carry_over_expiry_months', '12');
        $this->kontingent(2023);
        $this->urlaub('2023-05-08', '2023-05-12', 5);
        $this->kontingent(2025);
        $this->urlaub('2025-02-03', '2025-02-14', 10);
        $this->kontingent(2026);
        $bert = $this->createMitarbeiter('Bert')['id'];
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = '$bert'");
        $this->db->prepare("INSERT INTO leave_allowances (employee_id, absence_type_id, year, entitlement) VALUES (?, 'vacation', 2023, 30)")->execute([$bert]);
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, status, days) VALUES (?, 'vacation', '2023-05-08', '2023-05-12', 'approved', 5)")
            ->execute([$bert]);
    }

    public function testFestschreibenBeiDerDatenbereinigungAendertKeinKonto(): void
    {
        $this->lueckeUndAusgeschiedener();
        $vorher = $this->alleKonten();

        $service = new \LeaveAllowanceService($this->db);
        foreach ([2024, 2025, 2026] as $jahr) {
            $service->freezeCarryOver($jahr);
        }

        $this->assertSame($vorher, $this->alleKonten());
    }

    public function testFestgeschriebeneZeileZaehltErstMitAnwesenheit(): void
    {
        // Im alten Jahr eingeplant, im neuen noch nicht: die angelegte Zeile ändert den Rest des neuen Jahres nicht
        $this->eingeplantImAltenJahr();
        $service = new \LeaveAllowanceService($this->db);
        $service->freezeCarryOver(self::NEU);
        $this->assertSame(30.0, $this->uebertrag(self::NEU));
        $this->assertSame(0.0, $this->uebertrag(self::NEU + 1));

        // Sobald sie da ist, zählt das neue Jahr voll (der Übertrag ist am 31.03. verfallen)
        $this->urlaub(self::NEU . '-07-01', self::NEU . '-07-04', 4);
        $this->assertSame(26.0, $this->uebertrag(self::NEU + 1));
    }

    public function testGeaenderterUebertragGiltAlsVonHandNichtMehrAlsFestgeschrieben(): void
    {
        $this->kontingent(self::ALT);
        $neu = $this->kontingent(self::NEU);
        (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU);
        $this->assertSame(1, $this->urlaubskonto(self::NEU)['carry_over_frozen']);

        // Unverändert gespeichert (wie aus dem Dialog): bleibt festgeschrieben
        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 30, 'carry_over_manual' => 1], ['id' => $neu]);
        $this->assertSame(1, $this->urlaubskonto(self::NEU)['carry_over_frozen']);

        $this->rufe('update', ['entitlement' => 30, 'carry_over' => 12, 'carry_over_manual' => 1], ['id' => $neu]);
        $konto = $this->urlaubskonto(self::NEU);
        $this->assertSame(0, $konto['carry_over_frozen']);
        $this->assertSame(1, $konto['carry_over_manual']);
    }

    public function testVonHandGesetzterAnspruchZaehltAuchOhneAnwesenheit(): void
    {
        // Die Bereinigung legt für 2025 eine Zeile an, die nur bei Anwesenheit zählt; 2025 ist nichts erfasst
        $this->eingeplantImAltenJahr();
        (new \LeaveAllowanceService($this->db))->freezeCarryOver(self::NEU);
        $neu = (int)$this->db->query("SELECT id FROM leave_allowances WHERE year = " . self::NEU)->fetchColumn();
        $this->assertSame(0.0, $this->uebertrag(self::NEU + 1));

        // Anspruch von Hand (z. B. Elternzeit anteilig): zählt
        $this->assertSame(200, $this->rufe('create', ['employee_id' => $this->maId, 'year' => self::NEU, 'entitlement' => 12])->status);
        $this->assertSame(12.0, (new \LeaveAllowanceService($this->db))->remainingVacation($this->maId, self::NEU),
            '12 Tage Anspruch; der Übertrag ist am 31.03. verfallen');

        // Ebenso über das Ändern des Kontos
        $this->db->exec("UPDATE leave_allowances SET requires_presence = 1 WHERE id = $neu");
        $this->assertSame(200, $this->rufe('update', ['entitlement' => 14], ['id' => $neu])->status);
        $this->assertSame(14.0, (new \LeaveAllowanceService($this->db))->remainingVacation($this->maId, self::NEU));
    }

    public function testListeLegtFehlendeKontingenteNurAbDemLaufendenJahrAn(): void
    {
        $jahr = (int)date('Y');
        $_GET = ['year' => (string)self::NEU];
        $this->assertSame([], $this->rufe('list')->nutzdaten(), 'Frühere Jahre: nur gespeicherte Kontingente');

        $_GET = ['year' => (string)($jahr + 1)];
        $zeilen = $this->rufe('list')->nutzdaten();
        $this->assertSame(['Anna'], array_column($zeilen, 'employee_name'));
        $this->assertSame($jahr + 1, (int)$zeilen[0]['year']);
    }
}
