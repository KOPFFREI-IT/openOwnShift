<?php
/**
 * 2FA abschalten und neue Backup-Codes erzeugen verlangt Passwort und einen
 * aktuellen Code; eine übernommene Sitzung mit erratenem Passwort reicht nicht.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

require_once BASE_PATH . '/api/services/TwoFactorService.php';

class ZweiFaktorAenderungTest extends TestCase
{
    private array $admin;
    private string $secret;
    private \TwoFactorService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
        $this->service = new \TwoFactorService($this->db);
        $this->secret = $this->service->generateSecret();
        $this->service->enable2FA($this->admin['id'], $this->secret);
        $this->alsBenutzer($this->admin);
    }

    private function rufe(string $aktion, array $input): ControllerAntwort
    {
        $controller = new class($this->db) extends \AuthController { use EingabeSetzen; };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion([]));
    }

    private function code(): string
    {
        return (new \TOTP())->getCode($this->secret);
    }

    public function testEinschaltenNurMitPasswort(): void
    {
        $this->service->disable2FA($this->admin['id']);
        $fremd = $this->service->generateSecret();
        $code = (new \TOTP())->getCode($fremd);

        $this->assertSame(400, $this->rufe('verifySetup2FA', ['secret' => $fremd, 'code' => $code])->status);
        $this->assertSame(400, $this->rufe('verifySetup2FA', ['secret' => $fremd, 'code' => $code, 'password' => 'falsch'])->status);
        $this->assertFalse($this->service->is2FAEnabled($this->admin['id']));

        $this->assertSame(200, $this->rufe('verifySetup2FA', ['secret' => $fremd, 'code' => $code, 'password' => $this->admin['password']])->status);
        $this->assertTrue($this->service->is2FAEnabled($this->admin['id']));
    }

    public function testAbschaltenNurMitPasswortUndCode(): void
    {
        $this->assertSame(400, $this->rufe('disable2FA', ['password' => $this->admin['password']])->status);
        $this->assertSame(400, $this->rufe('disable2FA', ['password' => $this->admin['password'], 'code' => '000000'])->status);
        $this->assertSame(400, $this->rufe('disable2FA', ['password' => 'falsch', 'code' => $this->code()])->status);
        $this->assertTrue($this->service->is2FAEnabled($this->admin['id']));

        $this->assertSame(200, $this->rufe('disable2FA', ['password' => $this->admin['password'], 'code' => $this->code()])->status);
        $this->assertFalse($this->service->is2FAEnabled($this->admin['id']));
    }

    public function testBackupCodeGiltAlsBestaetigung(): void
    {
        $backup = $this->service->generateBackupCodes($this->admin['id'], 1)[0];

        $antwort = $this->rufe('regenerateBackupCodes', ['password' => $this->admin['password'], 'code' => $backup]);

        $this->assertSame(200, $antwort->status);
        $this->assertCount(10, $antwort->nutzdaten()['backup_codes']);
    }

    public function testFehlversucheSperrenWieBeiDerAnmeldung(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(400, $this->rufe('disable2FA', ['password' => 'geraten' . $i, 'code' => '000000'])->status);
        }

        $antwort = $this->rufe('disable2FA', ['password' => $this->admin['password'], 'code' => $this->code()]);

        $this->assertSame(429, $antwort->status);
        $this->assertTrue($this->service->is2FAEnabled($this->admin['id']));
    }
    /** Anmeldung mit einer kaputten Schlüsseldatei (leer, wie nach einem abgebrochenen Schreiben) */
    private function anmeldungMitKaputtemSchluessel(string $code): ControllerAntwort
    {
        $datei = tempnam(sys_get_temp_dir(), 'ownshift-2fa-');
        file_put_contents($datei, '');
        try {
            $controller = new class($this->db, $datei) extends \AuthController {
                use EingabeSetzen;
                public function __construct($db, private string $datei) { parent::__construct($db); }
                protected function twoFactor(): \TwoFactorService { return new \TwoFactorService($this->db, $this->datei); }
            };
            $controller->setInput(['username' => $this->admin['username'], 'password' => $this->admin['password'], 'two_factor_code' => $code]);
            return $this->antwort(fn() => $controller->login([]));
        } finally {
            unlink($datei);
        }
    }

    public function testKaputterSchluesselGibtBeiDerAnmeldungEineKlareMeldung(): void
    {
        $antwort = $this->anmeldungMitKaputtemSchluessel($this->code());

        $this->assertSame([500, 'two_factor_key_unavailable'], [$antwort->status, $antwort->code()]);
        $this->assertSame(t('auth.two_factor_key_invalid'), $antwort->fehler());
    }

    public function testMitKaputtemSchluesselBleibtDieAnmeldungMitBackupCode(): void
    {
        $backup = $this->service->generateBackupCodes($this->admin['id'], 1)[0];

        $this->assertSame(200, $this->anmeldungMitKaputtemSchluessel($backup)->status);
    }
}
