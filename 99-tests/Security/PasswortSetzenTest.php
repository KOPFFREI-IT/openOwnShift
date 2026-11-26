<?php
/**
 * Ein Passwort wird auf jedem Weg gleich gesetzt: Regeln geprüft, Sperre
 * aufgehoben, Sitzungen beendet (beim eigenen Wechsel außer der eigenen).
 * Zufallspasswörter für Einladungen erfüllen die Regeln.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\TestCase;

class PasswortSetzenTest extends TestCase
{
    private \Auth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = new \Auth($this->db);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, failed_login_attempts, locked_until)
                         VALUES ('u-1', 'paula', 'x', 'employee', 5, '2099-01-01 00:00:00')");
        $sitzung = $this->db->prepare("INSERT INTO user_sessions (user_id, token, expires_at) VALUES ('u-1', ?, '2099-01-01 00:00:00')");
        $sitzung->execute([\Auth::tokenHash('eigene')]);
        $sitzung->execute([\Auth::tokenHash('fremde')]);
    }

    private function sitzungen(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM user_sessions WHERE user_id = 'u-1'")->fetchColumn();
    }

    public function testSetzenHebtSperreAufUndBeendetSitzungen(): void
    {
        $this->assertTrue($this->auth->setPassword('u-1', 'Neu!Pass2026', true)['success']);
        $konto = $this->db->query("SELECT must_change_password, failed_login_attempts, locked_until FROM users WHERE id = 'u-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame([1, 0, null], [(int)$konto['must_change_password'], (int)$konto['failed_login_attempts'], $konto['locked_until']]);
        $this->assertSame(0, $this->sitzungen());
    }

    public function testEigenerWechselBehaeltDieEigeneSitzung(): void
    {
        $this->auth->setPassword('u-1', 'Neu!Pass2026', false, 'eigene');
        $this->assertSame(1, $this->sitzungen());
    }

    public function testRegelnGeltenAufJedemWeg(): void
    {
        $this->assertFalse($this->auth->setPassword('u-1', 'ohneregeln', false)['success']);
        $this->assertSame('x', $this->db->query("SELECT password_hash FROM users WHERE id = 'u-1'")->fetchColumn());
    }

    public function testZufallspasswortErfuelltDieRegeln(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->assertNull(\Auth::passwordRuleError($this->auth->randomPassword(), 'paula', 8));
        }
    }
}
