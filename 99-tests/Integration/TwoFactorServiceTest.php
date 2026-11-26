<?php
/**
 * Zwei-Faktor-Anmeldung: TOTP-Berechnung (lib/TOTP), verschlüsselte Ablage des
 * Secrets, Code-Prüfung und Backup-Codes (api/services/TwoFactorService.php).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

require_once BASE_PATH . '/lib/TOTP/TOTP.php';

class TwoFactorServiceTest extends TestCase
{
    private const SCHLUESSEL_VARIABLE = 'OWNSHIFT_2FA_KEY';

    private \TwoFactorService $service;
    private string $userId;

    protected function setUp(): void
    {
        parent::setUp();
        // Schlüssel aus der Umgebung, damit kein .2fa-key im Projekt entsteht
        putenv(self::SCHLUESSEL_VARIABLE . '=test-schluessel');
        $this->service = new \TwoFactorService($this->db);
        $this->userId = createTestAdmin($this->db)['id'];
    }

    protected function tearDown(): void
    {
        putenv(self::SCHLUESSEL_VARIABLE);
        parent::tearDown();
    }

    public function testTotpEntsprichtRfc6238(): void
    {
        // Testvektoren aus RFC 6238, Anhang B (SHA-1), auf 6 Stellen gekürzt
        $totp = new \TOTP('OwnShift', 6, 30, 'sha1');
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // Base32 von "12345678901234567890"

        $this->assertSame('287082', $totp->getCode($secret, 59));
        $this->assertSame('081804', $totp->getCode($secret, 1111111109));
        $this->assertSame('050471', $totp->getCode($secret, 1111111111));
        $this->assertSame('005924', $totp->getCode($secret, 1234567890));
    }

    public function testCodeDesVorherigenZeitfenstersWirdAkzeptiertAelterNicht(): void
    {
        $totp = new \TOTP();
        $secret = $totp->createSecret();
        $jetzt = 1_800_000_000;

        $this->assertTrue($totp->verifyCode($secret, $totp->getCode($secret, $jetzt - 30), 1, $jetzt));
        $this->assertFalse($totp->verifyCode($secret, $totp->getCode($secret, $jetzt - 90), 1, $jetzt));
    }

    public function testSecretWirdVerschluesseltGespeichert(): void
    {
        $secret = $this->service->generateSecret();

        $this->service->enable2FA($this->userId, $secret);

        $gespeichert = $this->db->query("SELECT two_factor_secret FROM users WHERE id = '{$this->userId}'")->fetchColumn();
        $this->assertNotSame($secret, $gespeichert);
        $this->assertStringNotContainsString($secret, (string)base64_decode($gespeichert));
        $this->assertSame($secret, $this->service->getSecret($this->userId));
        $this->assertTrue($this->service->is2FAEnabled($this->userId));
    }

    /** The code that confirmed the setup is used up: it does not sign in afterwards */
    public function testSetupCodeIsNotValidForSignInAfterwards(): void
    {
        $secret = $this->service->generateSecret();
        $code = (new \TOTP())->getCode($secret);

        $this->service->enable2FA($this->userId, $secret, $code);

        $this->assertFalse($this->service->verifyUserCode($this->userId, $code));
    }

    public function testBenutzercodeWirdGegenGespeichertesSecretGeprueft(): void
    {
        $secret = $this->service->generateSecret();
        $this->service->enable2FA($this->userId, $secret);
        $code = (new \TOTP())->getCode($secret);

        $this->assertTrue($this->service->verifyUserCode($this->userId, $code));
        $falsch = str_pad((string)(((int)$code + 1) % 1_000_000), 6, '0', STR_PAD_LEFT);
        $this->assertFalse($this->service->verifyUserCode($this->userId, $falsch));
    }

    public function testCodeGiltNurEinmal(): void
    {
        $secret = $this->service->generateSecret();
        $this->service->enable2FA($this->userId, $secret);
        $totp = new \TOTP();

        $this->assertTrue($this->service->verifyUserCode($this->userId, $totp->getCode($secret)));
        $this->assertFalse($this->service->verifyUserCode($this->userId, $totp->getCode($secret)), 'Derselbe Code ein zweites Mal');
        $this->assertFalse($this->service->verifyUserCode($this->userId, $totp->getCode($secret, time() - 30)), 'Älterer Code danach');
    }

    public function testOhneAktivierte2FAGibtEsKeinGueltigenCode(): void
    {
        $this->assertFalse($this->service->is2FAEnabled($this->userId));
        $this->assertFalse($this->service->verifyUserCode($this->userId, '000000'));
    }

    public function testBackupCodeFunktioniertGenauEinmal(): void
    {
        $codes = $this->service->generateBackupCodes($this->userId, 3);

        $this->assertCount(3, $codes);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', $codes[0]);
        $this->assertTrue($this->service->verifyBackupCode($this->userId, strtolower($codes[0])));
        $this->assertFalse($this->service->verifyBackupCode($this->userId, $codes[0]), 'Zweite Verwendung muss scheitern');
        $this->assertSame(2, $this->service->countBackupCodes($this->userId));
    }

    public function testNeueBackupCodesErsetzenDieAlten(): void
    {
        $alt = $this->service->generateBackupCodes($this->userId, 2);

        $this->service->generateBackupCodes($this->userId, 2);

        $this->assertFalse($this->service->verifyBackupCode($this->userId, $alt[0]));
    }

    public function testBackupCodesSindNurFuerIhrenBenutzerGueltig(): void
    {
        $codes = $this->service->generateBackupCodes($this->userId, 1);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-2', 'zweiter', 'x', 'planner')");

        $this->assertFalse($this->service->verifyBackupCode('u-2', $codes[0]));
    }

    public function testDeaktivierenEntferntSecretUndBackupCodes(): void
    {
        $this->service->enable2FA($this->userId, $this->service->generateSecret());
        $this->service->generateBackupCodes($this->userId, 2);

        $this->service->disable2FA($this->userId);

        $this->assertFalse($this->service->is2FAEnabled($this->userId));
        $this->assertNull($this->service->getSecret($this->userId));
        $this->assertSame(0, $this->service->countBackupCodes($this->userId));
    }

    public function testNichtSchreibbareSchluesseldateiGibtKlareMeldung(): void
    {
        putenv(self::SCHLUESSEL_VARIABLE);
        $ordner = sys_get_temp_dir() . '/ownshift-2fa-' . bin2hex(random_bytes(4));
        mkdir($ordner, 0500);
        try {
            $service = new \TwoFactorService($this->db, $ordner . '/.2fa-key');
            try {
                $service->enable2FA($this->userId, $service->generateSecret());
                $this->fail('Ohne gespeicherten Schlüssel darf 2FA nicht aktiviert werden');
            } catch (\RuntimeException $e) {
                $this->assertSame(t('auth.two_factor_key_not_writable'), $e->getMessage());
            }
            $this->assertFalse($service->is2FAEnabled($this->userId));
        } finally {
            chmod($ordner, 0700);
            @unlink($ordner . '/.2fa-key');
            rmdir($ordner);
        }
    }
    /** Führt $test mit einer eigenen Schlüsseldatei in einem leeren Ordner aus */
    private function mitSchluesseldatei(callable $test): void
    {
        putenv(self::SCHLUESSEL_VARIABLE);
        $ordner = sys_get_temp_dir() . '/ownshift-2fa-' . bin2hex(random_bytes(4));
        mkdir($ordner, 0700);
        try {
            $test($ordner . '/.2fa-key');
        } finally {
            foreach (glob($ordner . '/{,.}*', GLOB_BRACE) ?: [] as $datei) {
                if (is_file($datei)) {
                    chmod($datei, 0600);
                    unlink($datei);
                }
            }
            rmdir($ordner);
        }
    }

    /** @return string Meldung der RuntimeException aus ensureKey, sonst '' */
    private function schluesselfehler(string $datei): string
    {
        try {
            (new \TwoFactorService($this->db, $datei))->ensureKey();
            return '';
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    public function testNeuerSchluesselEntstehtVollstaendigUndOhneZwischendatei(): void
    {
        $this->mitSchluesseldatei(function (string $datei) {
            $service = new \TwoFactorService($this->db, $datei);
            $service->enable2FA($this->userId, 'JBSWY3DPEHPK3PXP');

            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string)file_get_contents($datei));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($datei)), -4));
            $this->assertSame([$datei], glob(dirname($datei) . '/{,.}*[!.]', GLOB_BRACE));
            // Ein zweiter Dienst liest denselben Schlüssel
            $this->assertSame('JBSWY3DPEHPK3PXP', (new \TwoFactorService($this->db, $datei))->getSecret($this->userId));
        });
    }

    public function testLeereOderUnvollstaendigeSchluesseldateiWirdNichtBenutzt(): void
    {
        $this->mitSchluesseldatei(function (string $datei) {
            foreach (['', "\n", substr(bin2hex(random_bytes(32)), 0, 40), str_repeat('x', 64)] as $inhalt) {
                file_put_contents($datei, $inhalt);
                $this->assertSame(t('auth.two_factor_key_invalid'), $this->schluesselfehler($datei), var_export($inhalt, true));
                $this->assertSame($inhalt, file_get_contents($datei), 'Die Datei bleibt, wie sie ist');
            }
        });
    }

    public function testUnlesbareSchluesseldateiGibtKlareMeldung(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Als root ist jede Datei lesbar');
        }
        $this->mitSchluesseldatei(function (string $datei) {
            file_put_contents($datei, bin2hex(random_bytes(32)));
            chmod($datei, 0000);
            $this->assertSame(t('auth.two_factor_key_invalid'), $this->schluesselfehler($datei));
        });
    }
}
