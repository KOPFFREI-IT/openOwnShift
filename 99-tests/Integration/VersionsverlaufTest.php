<?php
/**
 * Eine Neuinstallation bringt ihre Grunddaten mit (Abwesenheitstypen, Gründe
 * für Sonderurlaub, Feiertage mit den bundesweiten beweglichen bis 2035) und
 * beginnt ohne Einträge im Versionsverlauf.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class VersionsverlaufTest extends TestCase
{
    public function testNeuinstallationOhneVersionseintrag(): void
    {
        $this->assertSame([], $this->db->query("SELECT version FROM version_history")->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testNeuinstallationKenntOsternUndPfingsten(): void
    {
        $tage = $this->db->query("SELECT date FROM public_holidays WHERE date IN ('2030-04-19', '2030-04-22', '2030-06-10')")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(3, $tage, 'Karfreitag, Ostermontag und Pfingstmontag 2030');
        // The types the code relies on; own adaptations may add more
        $typen = $this->db->query("SELECT id FROM absence_types")->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['vacation', 'sick', 'special_leave', 'company_holiday'] as $typ) {
            $this->assertContains($typ, $typen);
        }
        $this->assertGreaterThan(0, (int)$this->db->query("SELECT COUNT(*) FROM special_leave_reasons")->fetchColumn());
    }
}
