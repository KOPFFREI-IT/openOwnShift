<?php
/**
 * Import von feiertage-api.de: ohne Bundesland die bundesweiten Feiertage,
 * mit Bundesland zusätzlich dessen eigene. Die Antworten der API sind hier
 * gespeicherte Beispiele (kein Netz im Test).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class FeiertageImportTest extends TestCase
{
    /**
     * Antworten mit "nur_land", gekürzt aus feiertage-api.de (Jahr 2026), im
     * Format der API: Feiertagsname als Schlüssel, Felder "datum" und "hinweis"
     */
    private const API = [
        'NATIONAL' => [
            'Neujahrstag' => ['datum' => '2026-01-01', 'hinweis' => ''],
            'Karfreitag' => ['datum' => '2026-04-03', 'hinweis' => ''],
            '1. Weihnachtstag' => ['datum' => '2026-12-25', 'hinweis' => ''],
        ],
        'BY' => [
            'Neujahrstag' => ['datum' => '2026-01-01', 'hinweis' => ''],
            'Heilige Drei Könige' => ['datum' => '2026-01-06', 'hinweis' => ''],
            'Karfreitag' => ['datum' => '2026-04-03', 'hinweis' => ''],
            'Augsburger Friedensfest' => ['datum' => '2026-08-08', 'hinweis' => 'Das Augsburger Friedensfest ist nur im Stadtgebiet Augsburg (nicht jedoch im angrenzenden Umland) gesetzlicher Feiertag (Art. 1 Abs. 2 Bayerisches Feiertagsgesetz[7]).'],
            'Buß- und Bettag' => ['datum' => '2026-11-18', 'hinweis' => 'Gemäß Art. 4 Nr. 3 des Bayerischen Feiertagsgesetzes[7] entfällt im gesamten Bundesland am Buß- und Bettag an allen Schulen der Unterricht.'],
            '1. Weihnachtstag' => ['datum' => '2026-12-25', 'hinweis' => ''],
        ],
        'BW' => [
            'Neujahrstag' => ['datum' => '2026-01-01', 'hinweis' => ''],
            'Karfreitag' => ['datum' => '2026-04-03', 'hinweis' => ''],
            'Reformationstag' => ['datum' => '2026-10-31', 'hinweis' => 'Gemäß § 4 Abs. 3 des Feiertagsgesetzes von Baden-Württemberg[10] haben Schüler am Gründonnerstag und am Reformationstag schulfrei. In der Regel legt das Kultusministerium die Ferientermine so fest, dass diese beiden Tage in die Osterferien bzw. in die Herbstferien fallen.'],
            'Allerheiligen' => ['datum' => '2026-11-01', 'hinweis' => ''],
            '1. Weihnachtstag' => ['datum' => '2026-12-25', 'hinweis' => ''],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('admin-1', 'admin', 'x', 'admin')");
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    /** @var list<string> Adressen, die der Controller abgefragt hat */
    public static array $abgefragt = [];

    private function rufe(string $aktion, array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \PublicHolidaysController {
            use EingabeSetzen;

            protected function httpGet(string $url): ?string {
                return FeiertageImportTest::apiAntwort($url);
            }
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion([]));
    }

    /** Antwort wie von feiertage-api.de: nur für ?jahr=2026&nur_land=<bekanntes Land> */
    public static function apiAntwort(string $url): ?string
    {
        self::$abgefragt[] = $url;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $parameter);
        if (($parameter['jahr'] ?? null) !== '2026' || !isset(self::API[$parameter['nur_land'] ?? ''])) {
            // The real API answers unknown parameters with all years or states, never with our data
            return null;
        }
        return json_encode(self::API[$parameter['nur_land']]);
    }

    public function testFragtDieApiMitIhrenParameternAb(): void
    {
        self::$abgefragt = [];
        $this->rufe('importPreview', ['year' => 2026, 'state' => 'BY']);

        $this->assertSame([
            'https://feiertage-api.de/api/?jahr=2026&nur_land=NATIONAL',
            'https://feiertage-api.de/api/?jahr=2026&nur_land=BY',
        ], self::$abgefragt);
    }

    /** @return array<string, ?string> Datum => Bundesland */
    private function gespeichert(): array
    {
        return $this->db->query("SELECT date, state FROM public_holidays ORDER BY date")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function testOhneBundeslandDieBundesweitenFeiertage(): void
    {
        $vorschau = $this->rufe('importPreview', ['year' => 2026])->nutzdaten();
        $this->assertSame(['2026-01-01', '2026-04-03', '2026-12-25'], array_column($vorschau['holidays'], 'date'));

        $this->assertSame(200, $this->rufe('import', ['year' => 2026])->status);

        $this->assertSame(['2026-01-01' => null, '2026-04-03' => null, '2026-12-25' => null], $this->gespeichert());
    }

    public function testMitBundeslandZusaetzlichDessenFeiertage(): void
    {
        $this->assertSame(200, $this->rufe('import', ['year' => 2026, 'state' => 'BY'])->status);

        $this->assertSame(['2026-01-01' => null, '2026-01-06' => 'BY', '2026-04-03' => null, '2026-12-25' => null], $this->gespeichert());
    }

    public function testFeiertageMitHinweisKommenNurAusgewaehltUndNieWiederkehrend(): void
    {
        $vorschau = $this->rufe('importPreview', ['year' => 2026, 'state' => 'BW'])->nutzdaten();
        $hinweise = array_column($vorschau['holidays'], 'note', 'date');
        $this->assertNull($hinweise['2026-11-01']);
        $this->assertStringContainsString('schulfrei', (string)$hinweise['2026-10-31']);

        // Without a selection (setup wizard) only the holidays without a note
        $ergebnis = $this->rufe('import', ['year' => 2026, 'state' => 'BW'])->nutzdaten();
        $this->assertSame(4, $ergebnis['imported']);
        $this->assertSame(1, $ergebnis['needs_review']);
        $offen = array_values(array_filter($ergebnis['holidays'], fn($f) => $f['status'] === 'needs_review'));
        $this->assertSame([['2026-10-31', 'Reformationstag']], array_map(fn($f) => [$f['date'], $f['name']], $offen));
        $this->assertArrayNotHasKey('2026-10-31', $this->gespeichert());

        // Picked in the preview: entered, but for this year only
        $ergebnis = $this->rufe('import', ['year' => 2026, 'state' => 'BW', 'dates_only' => ['2026-10-31']])->nutzdaten();
        $this->assertSame(1, $ergebnis['imported']);
        $this->assertSame(
            ['date' => '2026-10-31', 'state' => 'BW', 'recurring' => 0],
            $this->db->query("SELECT date, state, recurring FROM public_holidays WHERE name = 'Reformationstag'")->fetch(\PDO::FETCH_ASSOC)
        );
        // Without a note a fixed date stays recurring
        $this->assertSame(1, (int)$this->db->query("SELECT recurring FROM public_holidays WHERE name = 'Allerheiligen'")->fetchColumn());
    }

    public function testAugsburgerFriedensfestUndBussUndBettagInBayernNichtAutomatisch(): void
    {
        $ergebnis = $this->rufe('import', ['year' => 2026, 'state' => 'BY'])->nutzdaten();

        $this->assertSame(
            ['Augsburger Friedensfest', 'Buß- und Bettag'],
            array_column(array_filter($ergebnis['holidays'], fn($f) => $f['status'] === 'needs_review'), 'name')
        );
        $this->assertSame(
            ['2026-01-01' => null, '2026-01-06' => 'BY', '2026-04-03' => null, '2026-12-25' => null],
            $this->gespeichert()
        );
    }

    public function testExistingHolidayWithNoteIsSkippedNotReported(): void
    {
        // Picked earlier in the preview, the wizard runs again
        $this->db->exec("INSERT INTO public_holidays (date, name, recurring, state, active, source)
            VALUES ('2026-11-18', 'Buß- und Bettag', 0, 'BY', 1, 'api')");

        $ergebnis = $this->rufe('import', ['year' => 2026, 'state' => 'BY'])->nutzdaten();

        $status = array_column($ergebnis['holidays'], 'status', 'name');
        $this->assertSame('skipped', $status['Buß- und Bettag']);
        $this->assertSame('needs_review', $status['Augsburger Friedensfest']);
        $this->assertSame(1, $ergebnis['needs_review']);
    }

    public function testWiederkehrendeUndDeaktivierteKommenNichtErneut(): void
    {
        $this->db->exec("INSERT INTO public_holidays (date, name, recurring, state, active, source) VALUES
            ('2025-01-01', 'Neujahr', 1, NULL, 1, 'seed'),
            ('2025-12-25', '1. Weihnachtstag', 1, NULL, 0, 'seed'),
            ('2025-01-06', 'Heilige Drei Könige', 1, 'BW,BY,ST', 1, 'seed')");

        $vorschau = $this->rufe('importPreview', ['year' => 2026, 'state' => 'BY'])->nutzdaten();
        $this->assertSame(
            ['2026-01-01' => true, '2026-01-06' => true, '2026-04-03' => false, '2026-08-08' => false, '2026-11-18' => false, '2026-12-25' => true],
            array_column($vorschau['holidays'], 'already_exists', 'date')
        );

        $ergebnis = $this->rufe('import', ['year' => 2026, 'state' => 'BY'])->nutzdaten();
        $this->assertSame(1, $ergebnis['imported']);
        $this->assertSame(['2026-04-03'], $this->db->query("SELECT date FROM public_holidays WHERE source = 'api'")->fetchAll(\PDO::FETCH_COLUMN));
        // Deactivated stays deactivated
        $this->assertSame(0, (int)$this->db->query("SELECT active FROM public_holidays WHERE substr(date, 6) = '12-25'")->fetchColumn());
    }

    public function testApiNichtErreichbar(): void
    {
        $this->assertSame(503, $this->rufe('import', ['year' => 2030])->status);
    }

    public function testImportWirdProtokolliert(): void
    {
        $this->rufe('import', ['year' => 2026, 'state' => 'BY', 'dates_only' => ['2026-01-06']]);

        $eintrag = $this->db->query("SELECT entity_name, new_data FROM audit_log WHERE action = 'public_holidays_import'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Feiertage 2026 (BY)', $eintrag['entity_name']);
        $this->assertSame(['2026-01-06'], json_decode($eintrag['new_data'], true)['dates']);
    }

    public function testUngueltigeAngabenErgeben400(): void
    {
        $this->assertSame(400, $this->rufe('importPreview', ['year' => 'nächstes'])->status);
        $this->assertSame(400, $this->rufe('import', ['year' => 2026, 'state' => 'XX'])->status);
        $this->assertSame(400, $this->rufe('import', ['year' => 2026, 'dates_only' => ['06.01.2026']])->status);
        $this->assertSame([], $this->gespeichert());
    }

    public function testAnlegenAendernLoeschenWirdProtokolliertUndUnbekannteIdErgibt404(): void
    {
        $id = $this->rufe('create', ['date' => '2026-08-15', 'name' => 'Mariä Himmelfahrt', 'state' => 'BY'])->nutzdaten()['id'];
        $controller = new class($this->db) extends \PublicHolidaysController { use EingabeSetzen; };
        $controller->setInput(['date' => '2026-08-15', 'name' => 'Mariä Himmelfahrt', 'state' => 'SL']);
        $this->assertSame(200, $this->antwort(fn() => $controller->update(['id' => $id]))->status);
        $this->assertSame(404, $this->antwort(fn() => $controller->update(['id' => 999]))->status);
        $this->assertSame(200, $this->antwort(fn() => $controller->delete(['id' => $id]))->status);
        $this->assertSame(404, $this->antwort(fn() => $controller->delete(['id' => $id]))->status);

        $aktionen = $this->db->query("SELECT action FROM audit_log WHERE entity_type = 'public_holiday' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['public_holiday_create', 'public_holiday_update', 'public_holiday_delete'], $aktionen);
        $this->assertSame(400, $this->rufe('create', ['date' => '2026-08-16', 'name' => 'X', 'state' => 'Bayern'])->status);
        // Listen wie in den mitgelieferten Feiertagen
        $this->assertSame(200, $this->rufe('create', ['date' => '2026-08-16', 'name' => 'X', 'state' => 'BY, SL'])->status);
        $this->assertSame(['2026-08-16' => 'BY,SL'], $this->gespeichert());
    }
}
