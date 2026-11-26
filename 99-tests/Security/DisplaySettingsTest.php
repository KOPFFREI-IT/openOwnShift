<?php
/**
 * Display settings: the PIN has 6 to 8 digits; PIN and allowed
 * addresses are delivered only to admins (planners learn whether a PIN is set);
 * a PUT with only the PIN is checked against the stored address list.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class DisplaySettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.80';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    private function rufe(string $aktion, array $input = []): ControllerAntwort
    {
        $_SERVER['REQUEST_METHOD'] = $aktion === 'getSettings' ? 'GET' : 'PUT';
        $controller = new class($this->db) extends \DisplayAdminController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion());
    }

    public function testPinAndAddressesOnlyForAdmins(): void
    {
        $this->setting('display', 'allowed_ips', '192.168.1.0/24');
        $this->setting('display', 'pin', '24681357');

        $this->alsBenutzer(['id' => 'u-planer', 'username' => 'planer', 'role' => 'planner']);
        $planer = $this->rufe('getSettings')->nutzdaten();
        $this->assertArrayNotHasKey('pin', $planer);
        $this->assertArrayNotHasKey('allowed_ips', $planer);
        $this->assertTrue($planer['pin_set']);
        $this->assertSame('300', $planer['refresh_interval']);

        $this->alsBenutzer($this->createAdmin());
        $admin = $this->rufe('getSettings')->nutzdaten();
        $this->assertSame('24681357', $admin['pin']);
        $this->assertSame('192.168.1.0/24', $admin['allowed_ips']);
        $this->assertTrue($admin['pin_set']);
    }

    public function testPutWithOnlyThePinUsesTheStoredAddresses(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $this->assertSame(400, $this->rufe('updateSettings', ['pin' => '135792'])->status, 'without stored addresses');
        $this->assertFalse($this->storedSetting('display', 'pin'));

        $this->setting('display', 'allowed_ips', '192.168.1.0/24');
        $this->assertSame(200, $this->rufe('updateSettings', ['pin' => '135792'])->status);
        $this->assertSame('135792', $this->storedSetting('display', 'pin'));

        // Removing the addresses while the PIN stays is refused
        $this->assertSame(400, $this->rufe('updateSettings', ['allowed_ips' => ''])->status);
        $this->assertSame('192.168.1.0/24', $this->storedSetting('display', 'allowed_ips'));
        // Other settings save as before
        $this->assertSame(200, $this->rufe('updateSettings', ['widget_clock' => '0'])->status);
    }

    public function testPinHasSixToEightDigits(): void
    {
        $this->alsBenutzer($this->createAdmin());
        foreach (['1234', '12345', '123456789', '12345a'] as $falsch) {
            $this->assertSame(400, $this->rufe('updateSettings', ['pin' => $falsch, 'allowed_ips' => '192.168.1.0/24'])->status, $falsch);
        }
        foreach (['123456', '1234567', '12345678'] as $richtig) {
            $this->assertSame(200, $this->rufe('updateSettings', ['pin' => $richtig, 'allowed_ips' => '192.168.1.0/24'])->status, $richtig);
            $this->assertSame($richtig, $this->storedSetting('display', 'pin'));
        }

        $display = new class($this->db, \Registry::get('auth')) extends \DisplayController { use EingabeSetzen; };
        $display->setInput(['pin' => '12345678']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertSame(200, $this->antwort(fn() => $display->authenticate())->status);
    }
}
