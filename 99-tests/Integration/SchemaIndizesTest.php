<?php
/**
 * Indizes des Schemas: Häufige Abfragen nutzen einen Index, und kein Index
 * wiederholt die führenden Spalten eines anderen. Es gibt keine Trigger.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchemaIndizesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function abfragen(): array
    {
        return [
            'Schichten einer Woche' => ["SELECT * FROM shifts WHERE year = 2026 AND week = 12"],
            'Abwesenheiten eines Mitarbeiters' => ["SELECT * FROM absences WHERE employee_id = 'ma-1' AND start_date <= '2026-12-31'"],
            'Schichtleitungen eines Mitarbeiters' => ["SELECT * FROM assignments WHERE as_lead = 1 AND employee_id = 'ma-1' AND date = '2026-03-02'"],
            'Zuweisungen einer Schicht' => ["SELECT * FROM assignments WHERE as_lead = 0 AND shift_id = 7"],
        ];
    }

    #[DataProvider('abfragen')]
    public function testAbfrageNutztEinenIndex(string $sql): void
    {
        $plan = implode(' | ', $this->db->query("EXPLAIN QUERY PLAN $sql")->fetchAll(\PDO::FETCH_COLUMN, 3));

        $this->assertStringContainsString('USING INDEX', $plan, $plan);
    }

    public function testKeinIndexWiederholtEinenAnderen(): void
    {
        $doppelt = [];
        foreach ($this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(\PDO::FETCH_COLUMN) as $tabelle) {
            $indizes = [];
            foreach ($this->db->query("PRAGMA index_list('$tabelle')")->fetchAll() as $index) {
                $spalten = array_column($this->db->query("PRAGMA index_info('{$index['name']}')")->fetchAll(), 'name');
                // Ausdrucks- und Teilindizes vergleicht dieser Test nicht
                if (!$index['partial'] && !in_array(null, $spalten, true)) {
                    $indizes[$index['name']] = ['spalten' => $spalten, 'unique' => (bool)$index['unique']];
                }
            }
            foreach ($indizes as $name => $index) {
                foreach ($indizes as $anderer => $vergleich) {
                    $deckt = $anderer !== $name && !$index['unique']
                        && array_slice($vergleich['spalten'], 0, count($index['spalten'])) === $index['spalten']
                        && (count($vergleich['spalten']) > count($index['spalten']) || $vergleich['unique'] || strcmp($anderer, $name) < 0);
                    if ($deckt) {
                        $doppelt[] = "$tabelle.$name (abgedeckt von $anderer)";
                        break;
                    }
                }
            }
        }

        $this->assertSame([], $doppelt);
    }

    public function testKeineTriggerFuerUngeleseneSpalten(): void
    {
        $this->assertSame([], $this->db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%_timestamp'")->fetchAll(\PDO::FETCH_COLUMN));
    }
}
