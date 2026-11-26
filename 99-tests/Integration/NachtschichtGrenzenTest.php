<?php
/**
 * Nachtschicht-Erkennung (SpecialShiftService): eine leere Grenze in der
 * Schichterkennung gilt nicht, statt jede Schicht zur Nachtschicht zu machen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class NachtschichtGrenzenTest extends TestCase
{
    private function istNacht(string $von, string $bis): bool
    {
        return (new \SpecialShiftService($this->db))->isNightShift($von, $bis);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('shifts', 'special_shifts_enabled', '1');
    }

    public function testStandardgrenzen(): void
    {
        $this->assertTrue($this->istNacht('22:00', '06:00'));
        $this->assertTrue($this->istNacht('00:00', '05:00'));
        $this->assertFalse($this->istNacht('08:00', '16:00'));
    }

    public function testSchichtUeberDieGanzeNachtIstNachtschicht(): void
    {
        $this->assertTrue($this->istNacht('19:00', '07:00'));
        $this->assertTrue($this->istNacht('18:00', '08:00'));
        $this->assertFalse($this->istNacht('07:00', '19:00'), 'Tagdienst über die Grenzen hinaus');
        $this->assertFalse($this->istNacht('14:00', '19:30'));
    }

    public function testLeererBeginnGiltNicht(): void
    {
        $this->setting('shifts', 'night_starts_after', '');
        $this->assertFalse($this->istNacht('08:00', '16:00'));
        $this->assertFalse($this->istNacht('20:00', '23:00'));
        $this->assertTrue($this->istNacht('22:00', '06:00'), 'Ende nach Mitternacht zählt weiter');
        $this->assertFalse($this->istNacht('19:00', '07:00'), 'ohne Beginn keine ganze Nacht');
    }

    public function testLeeresEndeGiltNicht(): void
    {
        $this->setting('shifts', 'night_ends_before', '');
        $this->assertFalse($this->istNacht('00:00', '05:00'));
        $this->assertFalse($this->istNacht('08:00', '16:00'));
        $this->assertTrue($this->istNacht('21:00', '23:00'));
    }
}
