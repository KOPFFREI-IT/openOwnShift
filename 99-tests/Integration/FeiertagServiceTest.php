<?php
/**
 * Feiertagsregel: aktiv, wiederkehrend, Bundesland, ganzer vor halbem Feiertag.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class FeiertagServiceTest extends TestCase
{
    private \PublicHolidayService $feiertage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->feiertage = new \PublicHolidayService($this->db);
    }

    private function feiertag(string $datum, string $name, int $wiederkehrend = 0, ?string $bundesland = null, int $halb = 0, int $active = 1): void
    {
        $this->db->prepare("INSERT INTO public_holidays (date, name, recurring, state, half_day, active) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$datum, $name, $wiederkehrend, $bundesland, $halb, $active]);
    }

    private function state(?string $land): void
    {
        $this->setting('shifts', 'state', $land);
        $this->feiertage = new \PublicHolidayService($this->db);
    }

    public function testJahreOhneRegionaleFeiertageDesBundeslands(): void
    {
        $this->feiertag('2020-12-25', '1. Weihnachtstag', 1);
        $this->feiertag('2026-06-04', 'Fronleichnam', 0, 'NW,BY');
        $this->feiertag('2027-05-27', 'Fronleichnam', 0, 'BY');

        $this->assertSame([], $this->feiertage->yearsWithoutRegionalHolidays(2026), 'Ohne Bundesland gibt es nichts zu prüfen');

        $this->state('NW');
        $this->assertSame([2027], $this->feiertage->yearsWithoutRegionalHolidays(2026));
    }

    public function testWiederkehrenderFeiertagEinesAnderenJahresErsetztDenImportNicht(): void
    {
        // 2025 importiert: Allerheiligen wiederkehrend, Fronleichnam nur für 2025
        $this->feiertag('2025-11-01', 'Allerheiligen', 1, 'NW');
        $this->feiertag('2025-06-19', 'Fronleichnam', 0, 'NW');
        $this->state('NW');

        $this->assertSame([2026, 2027], $this->feiertage->yearsWithoutRegionalHolidays(2026),
            'Fronleichnam 2026 fehlt, auch wenn Allerheiligen jedes Jahr gilt');

        // Der Import des Jahres legt seine Einträge mit dem Datum dieses Jahres an
        $this->feiertag('2026-06-04', 'Fronleichnam', 0, 'NW');
        $this->assertSame([2027], $this->feiertage->yearsWithoutRegionalHolidays(2026));
    }

    public function testLaenderMitNurFestenRegionalenFeiertagenBrauchenKeinenJahresimport(): void
    {
        // Wie nach einer Neuinstallation: Reformationstag wiederkehrend für mehrere Länder
        $this->feiertag('2025-10-31', 'Reformationstag', 1, 'BB,HB,HH,MV,NI,SN,ST,SH,TH');

        foreach (['HH', 'NI', 'SH', 'HB', 'ST'] as $land) {
            $this->state($land);
            $this->assertSame([], $this->feiertage->yearsWithoutRegionalHolidays(2026), "$land: der wiederkehrende Reformationstag gilt jedes Jahr");
        }
        // Sachsen (Buß- und Bettag) und Thüringen (Fronleichnam in Teilen) haben bewegliche Feiertage.
        // Mecklenburg-Vorpommern fehlt der Frauentag, solange das Jahr nicht importiert ist.
        foreach (['SN', 'TH', 'BB', 'MV'] as $land) {
            $this->state($land);
            $this->assertSame([2026, 2027], $this->feiertage->yearsWithoutRegionalHolidays(2026), $land);
        }
    }

    public function testWiederkehrendeGeltenInJedemJahr(): void
    {
        $this->feiertag('2020-12-25', '1. Weihnachtstag', 1);
        $this->feiertag('2026-04-03', 'Karfreitag');

        $this->assertSame(
            ['2026-04-03', '2026-12-25', '2027-12-25'],
            array_keys($this->feiertage->inRange('2026-01-01', '2027-12-31'))
        );
        $this->assertSame('2027-12-25', $this->feiertage->on('2027-12-25')['date']);
    }

    public function testInaktiveZaehlenNicht(): void
    {
        $this->feiertag('2026-05-01', 'Tag der Arbeit', 0, null, 0, 0);
        $this->assertNull($this->feiertage->on('2026-05-01'));
    }

    public function testBundeslandFiltertRegionaleFeiertage(): void
    {
        $this->feiertag('2026-03-08', 'Frauentag', 0, 'BE');
        $this->feiertag('2026-06-04', 'Fronleichnam', 0, 'BW,BY,HE');
        $this->feiertag('2026-10-03', 'Tag der Deutschen Einheit', 0, '');
        $this->state('BY');

        $this->assertSame(['2026-06-04', '2026-10-03'], array_keys($this->feiertage->inRange('2026-01-01', '2026-12-31')));
    }

    public function testOhneBundeslandZaehlenNurBundesweite(): void
    {
        $this->feiertag('2026-03-08', 'Frauentag', 0, 'BE');
        $this->feiertag('2026-06-04', 'Fronleichnam', 0, 'BW,BY,HE');
        $this->feiertag('2026-10-03', 'Tag der Deutschen Einheit');
        $this->state(null);

        $this->assertSame(['2026-10-03'], array_keys($this->feiertage->inRange('2026-01-01', '2026-12-31')));
    }

    public function testGanzerFeiertagGehtHalbemVor(): void
    {
        $this->feiertag('2020-12-24', 'Heiligabend', 1, null, 1);
        $this->feiertag('2026-12-24', 'Betriebsfeiertag', 0, null, 0);

        $this->assertFalse($this->feiertage->on('2026-12-24')['half_day']);
        $this->assertTrue($this->feiertage->on('2027-12-24')['half_day']);
    }

    public function testDerNeunundzwanzigsteFebruarNurInSchaltjahren(): void
    {
        $this->feiertag('2024-02-29', 'Schalttag', 1);

        $this->assertSame(['2028-02-29'], array_keys($this->feiertage->inRange('2025-01-01', '2028-12-31')));
    }
}
