<?php
/**
 * Das Display zeigt aktuell gültige Ankündigungen und den nächsten Event mit
 * "Im Display anzeigen", gefiltert nach den Bereichen des Displays.
 */

declare(strict_types=1);

namespace Tests\Integration;

use DisplayDataService;
use Tests\TestCase;

class DisplayNotizenTest extends TestCase
{
    private function ankuendigung(string $titel, array $felder = []): void
    {
        $daten = $felder + ['kind' => 'announcement', 'title' => $titel, 'active' => 1, 'show_on_display' => 1];
        $spalten = implode(', ', array_keys($daten));
        $platzhalter = implode(', ', array_fill(0, count($daten), '?'));
        $this->db->prepare("INSERT INTO messages ({$spalten}) VALUES ({$platzhalter})")->execute(array_values($daten));
    }

    private function titel(?array $bereiche = null): array
    {
        return array_column((new DisplayDataService($this->db))->getDisplayNotes(null, null, $bereiche), 'title');
    }

    public function testNurGueltigeAnkuendigungenMitDisplayOption(): void
    {
        $morgen = date('Y-m-d H:i:s', strtotime('+1 day'));
        $gestern = date('Y-m-d H:i:s', strtotime('-1 day'));
        $this->ankuendigung('Aktuell', ['valid_from' => $gestern, 'valid_until' => $morgen]);
        $this->ankuendigung('Ohne Ende');
        $this->ankuendigung('Abgelaufen', ['valid_until' => $gestern]);
        $this->ankuendigung('Noch nicht', ['valid_from' => $morgen]);
        $this->ankuendigung('Nur Portal', ['show_on_display' => 0]);
        $this->ankuendigung('Inaktiv', ['active' => 0]);

        $this->assertEqualsCanonicalizing(['Aktuell', 'Ohne Ende'], $this->titel());
    }

    public function testBereichsfilterDesDisplays(): void
    {
        $kasse = $this->createBereich('Kasse')['id'];
        $lager = $this->createBereich('Lager')['id'];
        $this->ankuendigung('Für alle');
        $this->ankuendigung('Kasse', ['area_id' => $kasse]);
        $this->ankuendigung('Lager', ['area_id' => $lager]);

        $this->assertEqualsCanonicalizing(['Für alle', 'Kasse'], $this->titel([$kasse]));
        $this->assertEqualsCanonicalizing(['Für alle', 'Kasse', 'Lager'], $this->titel());
    }

    public function testNaechsterEventNurAusDenBereichenDesDisplays(): void
    {
        $kasse = $this->createBereich('Kasse')['id'];
        $lager = $this->createBereich('Lager')['id'];
        $this->ankuendigung('Inventur Lager', ['kind' => 'event', 'area_id' => $lager, 'date' => date('Y-m-d', strtotime('+1 day'))]);
        $this->ankuendigung('Sommerfest', ['kind' => 'event', 'date' => date('Y-m-d', strtotime('+5 days'))]);
        $service = new DisplayDataService($this->db);

        $this->assertSame('Sommerfest', $service->getNextEvent([$kasse])['title']);
        $this->assertSame('Inventur Lager', $service->getNextEvent([$lager])['title']);
        $this->assertSame('Inventur Lager', $service->getNextEvent()['title']);
    }
}
