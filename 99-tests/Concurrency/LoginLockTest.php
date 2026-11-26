<?php
/**
 * Paralleler Login -> "database is locked" (500)
 *
 * Auth::login() hielt das SELECT-Statement (Lese-Transaktion) offen, während
 * markLoginSuccess()/markLoginFailure() und das Session-INSERT schrieben. Hat in
 * diesem Moment eine andere Verbindung geschrieben (zweiter Login), muss SQLite im
 * WAL-Modus die veraltete Lese- nicht zu einer Schreib-Transaktion hochstufen ->
 * SQLITE_BUSY sofort, busy_timeout greift nicht.
 *
 * Braucht eine echte Datei-DB mit zwei Verbindungen (In-Memory teilt keine Locks).
 */

declare(strict_types=1);

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__ . '/../../api/core/Auth.php';
require_once __DIR__ . '/../../api/core/MigrationManager.php';

/** Simuliert einen parallelen Login genau zwischen SELECT und Schreibzugriff */
class AuthMitParallelemSchreiber extends \Auth
{
    public ?PDO $andereVerbindung = null;

    private function schreibeParallel(string $userId): void
    {
        $this->andereVerbindung?->prepare("UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id != ?")
            ->execute([$userId]);
    }

    public function markLoginSuccess($userId)
    {
        $this->schreibeParallel($userId);
        parent::markLoginSuccess($userId);
    }

    public function markLoginFailure($userId)
    {
        $this->schreibeParallel($userId);
        return parent::markLoginFailure($userId);
    }
}

class LoginLockTest extends TestCase
{
    private string $dir;
    private PDO $db;
    private PDO $db2;

    private static function verbinde(string $file): PDO
    {
        $db = new PDO('sqlite:' . $file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=2000');
        return $db;
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ownshift-loginlock-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $file = $this->dir . '/test.db';

        $this->db = self::verbinde($file);
        (new \MigrationManager($this->db, __DIR__ . '/../../migrations', $file))->runMigrations();
        $this->db2 = self::verbinde($file);

        $insert = $this->db->prepare("INSERT INTO users (id, username, password_hash, role, active, must_change_password) VALUES (?, ?, ?, 'admin', 1, 0)");
        foreach (['u1' => 'anna', 'u2' => 'bernd'] as $id => $name) {
            $insert->execute([$id, $name, password_hash('Geheim!123', PASSWORD_DEFAULT)]);
        }
    }

    protected function tearDown(): void
    {
        unset($this->db, $this->db2);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function auth(): AuthMitParallelemSchreiber
    {
        $auth = new AuthMitParallelemSchreiber($this->db);
        $auth->andereVerbindung = $this->db2;
        return $auth;
    }

    public function testErfolgreicherLoginTrotzParallelemSchreibzugriff(): void
    {
        $result = $this->auth()->login('anna', 'Geheim!123');

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['token']);
    }

    public function testFehlgeschlagenerLoginTrotzParallelemSchreibzugriff(): void
    {
        $result = $this->auth()->login('anna', 'falsch');

        $this->assertFalse($result['success']);
        $attempts = $this->db->query("SELECT failed_login_attempts FROM users WHERE id = 'u1'")->fetchColumn();
        $this->assertSame(1, (int)$attempts);
    }
}
