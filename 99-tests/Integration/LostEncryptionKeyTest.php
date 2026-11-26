<?php
/**
 * Lost encryption keys: when the key of the 2FA secrets or of the SMTP
 * password disappears (key file not restored, environment variable gone after
 * an update replaced the .htaccess that set it), OwnShift must not silently
 * create a new key, and admins see a warning (GET /system/warnings).
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class LostEncryptionKeyTest extends TestCase
{
    private string $folder;
    private string $keyFile;
    private string $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir() . '/ownshift-key-' . bin2hex(random_bytes(4));
        mkdir($this->folder, 0700);
        $this->keyFile = $this->folder . '/.2fa-key';
        $this->adminId = createTestAdmin($this->db)['id'];
        putenv('OWNSHIFT_2FA_KEY');
        putenv('OWNSHIFT_SMTP_KEY');
        (new \ReflectionClass(\EmailService::class))->setStaticPropertyValue('encryptionKey', null);
    }

    protected function tearDown(): void
    {
        putenv('OWNSHIFT_2FA_KEY');
        putenv('OWNSHIFT_SMTP_KEY');
        (new \ReflectionClass(\EmailService::class))->setStaticPropertyValue('encryptionKey', null);
        foreach (glob($this->folder . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->folder);
        parent::tearDown();
    }

    /** 2FA set up with the key from the environment variable, which is gone afterwards */
    private function secretWithLostEnvironmentKey(): \TwoFactorService
    {
        putenv('OWNSHIFT_2FA_KEY=key-from-the-htaccess');
        $service = new \TwoFactorService($this->db, $this->keyFile);
        $service->enable2FA($this->adminId, 'JBSWY3DPEHPK3PXP');
        putenv('OWNSHIFT_2FA_KEY');
        return $service;
    }

    private function warnings(string $keyFile): array
    {
        $this->alsBenutzer(['id' => $this->adminId, 'role' => 'admin', 'username' => 'admin']);
        $controller = new class($this->db, $keyFile) extends \SystemController {
            public function __construct(\PDO $db, private string $file) { parent::__construct($db); }
            protected function twoFactor(): \TwoFactorService { return new \TwoFactorService($this->db, $this->file); }
        };
        $response = $this->antwort(fn() => $controller->warnings());
        $this->assertSame(200, $response->status);
        return $response->nutzdaten();
    }

    public function testNoNewKeyWhileSecretsExist(): void
    {
        $service = $this->secretWithLostEnvironmentKey();

        try {
            $service->getSecret($this->adminId);
            $this->fail('A new key would make the stored secret unreadable');
        } catch (\RuntimeException $e) {
            $this->assertSame(t('auth.two_factor_key_missing'), $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->keyFile);

        // Back with the old key, the secret is readable again
        putenv('OWNSHIFT_2FA_KEY=key-from-the-htaccess');
        $this->assertSame('JBSWY3DPEHPK3PXP', $service->getSecret($this->adminId));
    }

    public function testNewKeyOnceNoSecretIsLeft(): void
    {
        $service = $this->secretWithLostEnvironmentKey();
        $service->disable2FA($this->adminId);

        $service->ensureKey();
        $this->assertFileExists($this->keyFile);
    }

    public function testWarningForTheAdminAboutTheLostTwoFactorKey(): void
    {
        $this->assertSame([], $this->warnings($this->keyFile));
        $this->assertFileDoesNotExist($this->keyFile, 'The check never creates a key');

        $this->secretWithLostEnvironmentKey();
        $this->assertSame([['code' => 'two_factor_key', 'message' => t('auth.two_factor_key_missing')]], $this->warnings($this->keyFile));
        $this->assertFileDoesNotExist($this->keyFile);
    }

    public function testWarningForTheAdminAboutTheLostSmtpKey(): void
    {
        if (is_file(BASE_PATH . '/.smtp-key')) {
            $this->markTestSkipped('This installation has its own .smtp-key');
        }
        putenv('OWNSHIFT_SMTP_KEY=key-from-the-htaccess');
        \Settings::save($this->db, 'mail', [
            'enabled' => '1', 'host' => 'smtp.example.org', 'from_email' => 'plan@example.org',
            'password' => \EmailService::encryptPassword('Secret!123'),
        ]);
        $this->assertSame([], $this->warnings($this->keyFile));

        putenv('OWNSHIFT_SMTP_KEY');
        (new \ReflectionClass(\EmailService::class))->setStaticPropertyValue('encryptionKey', null);
        $this->assertSame([['code' => 'smtp_key', 'message' => t('mail.key_missing')]], $this->warnings($this->keyFile));
        $this->assertFileDoesNotExist(BASE_PATH . '/.smtp-key');
    }

    public function testOnlyForAdmins(): void
    {
        $this->alsBenutzer(['id' => $this->adminId, 'role' => 'planner', 'username' => 'admin']);
        $response = $this->antwort(fn() => (new \SystemController($this->db))->warnings());
        $this->assertSame(403, $response->status);
    }
}
