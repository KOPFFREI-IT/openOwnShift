<?php
/**
 * Für Wochenend- und Nacht-Pool kommen Mitarbeiter des Bereichs infrage, die
 * laut ihren harten Verfügbarkeitsregeln mindestens eine solche Schicht
 * arbeiten dürfen; ausgewertet wie bei der Zuweisung.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class PoolKandidatenTest extends TestCase
{
    private string $areaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alsBenutzer($this->createAdmin());
        $this->areaId = (string)$this->createBereich('Kasse')['id'];
    }

    private function mitarbeiter(string $name, ?array $regel = null): string
    {
        $id = $this->createMitarbeiter($name)['id'];
        \EmployeeAreas::set($this->db, $id, [$this->areaId]);
        if ($regel) {
            $this->db->prepare("
                INSERT INTO availability_rules (employee_id, kind, weekdays, start_time, end_time, only_available, strictness)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([$id, $regel['kind'], $regel['tage'], $regel['von'] ?? null, $regel['bis'] ?? null, $regel['nur'] ?? 0, $regel['art'] ?? 'hard']);
        }
        return $name;
    }

    /** @return list<string> Namen der Kandidaten */
    private function kandidaten(string $kind): array
    {
        $_GET = ['eligible' => 'true'];
        $c = new class($this->db) extends \AreasController { use EingabeSetzen; };
        $daten = $this->antwort(fn() => $c->getPool(['id' => $this->areaId, 'kind' => $kind]))->nutzdaten();
        return array_column($daten, 'name');
    }

    public function testWochenendPool(): void
    {
        $this->mitarbeiter('Ohne Regel');
        $this->mitarbeiter('Nur werktags', ['kind' => 'weekday', 'tage' => '1,2,3,4,5', 'nur' => 1]);
        $this->mitarbeiter('Nie samstags', ['kind' => 'weekday', 'tage' => '6']);
        $this->mitarbeiter('Nie am Wochenende', ['kind' => 'weekday', 'tage' => '6,7']);
        $this->mitarbeiter('Weich am Wochenende', ['kind' => 'weekday', 'tage' => '6,7', 'art' => 'soft']);

        $this->assertSame(['Nie samstags', 'Ohne Regel', 'Weich am Wochenende'], $this->kandidaten('weekend'));
    }

    public function testNachtPool(): void
    {
        $this->mitarbeiter('Ohne Regel');
        $this->mitarbeiter('Nie nachts', ['kind' => 'time_window', 'tage' => '1,2,3,4,5,6,7', 'von' => '22:00', 'bis' => '05:00']);
        $this->mitarbeiter('Montags nicht nachts', ['kind' => 'time_window', 'tage' => '1', 'von' => '22:00', 'bis' => '05:00']);
        $this->mitarbeiter('Nur tagsüber', ['kind' => 'time_window', 'tage' => '1,2,3,4,5,6,7', 'von' => '07:00', 'bis' => '18:00', 'nur' => 1]);

        $this->assertSame(['Montags nicht nachts', 'Ohne Regel'], $this->kandidaten('night'));
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }
}
