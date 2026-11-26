<?php
/**
 * Urlaubseinstellungen nehmen nur bekannte Schlüssel mit gültigen Werten an.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class UrlaubEinstellungenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->alsBenutzer($this->createAdmin());
    }

    private function speichere(array $werte): ControllerAntwort
    {
        $c = new class($this->db) extends \LeaveAdminController { use EingabeSetzen; };
        $c->setInput($werte);
        return $this->antwort(fn() => $c->updateSettings([]));
    }

    private function wert(string $key): ?string
    {
        return $this->storedSetting('leave', $key) ?: null;
    }

    public function testGueltigeWerteWerdenGespeichert(): void
    {
        $antwort = $this->speichere(['default_annual_days' => '28', 'auto_approve' => '1', 'counted_weekdays' => '1,2']);
        $this->assertSame(200, $antwort->status);
        $this->assertSame('28', $this->wert('default_annual_days'));
        $this->assertSame('1,2', $this->wert('counted_weekdays'));
    }

    public function testUnbekannteSchluesselUndUngueltigeWerteWerdenAbgelehnt(): void
    {
        $vorher = $this->wert('default_annual_days');
        $this->assertSame(400, $this->speichere(['beliebig' => 'x'])->status);
        $this->assertSame(400, $this->speichere(['default_annual_days' => '-3'])->status);
        $this->assertSame(400, $this->speichere(['auto_approve' => 'ja'])->status);
        $this->assertSame(400, $this->speichere(['counted_weekdays' => 'Montag,Funtag'])->status);
        $this->assertSame(400, $this->speichere(['default_annual_days' => '30', 'carry_over_mode' => 'egal'])->status);
        $this->assertSame($vorher, $this->wert('default_annual_days'), 'Nichts wird teilweise gespeichert');
        $this->assertNull($this->wert('beliebig'));
    }
}
