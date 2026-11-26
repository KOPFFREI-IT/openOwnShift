<?php
/**
 * Der Kalender-Feed (Abo-Link) endet mit dem Zugang: Ein gesperrtes Konto oder
 * ein deaktivierter Mitarbeiter bekommen keinen Kalender mehr, wie bei einem
 * widerrufenen Link. Mitarbeiter ohne Konto behalten ihr Abo.
 */

declare(strict_types=1);

namespace Tests\Security;

use ReflectionMethod;
use Tests\TestCase;

class KalenderAboTest extends TestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $maId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maId = $this->createMitarbeiter('Anna')['id'];
        $this->db->prepare("INSERT INTO calendar_tokens (employee_id, token, active) VALUES (?, ?, 1)")
            ->execute([$this->maId, \Auth::tokenHash(self::TOKEN)]);
    }

    private function aboGilt(): bool
    {
        $methode = new ReflectionMethod(\CalendarController::class, 'feedEmployee');
        return $methode->invoke(new \CalendarController($this->db), self::TOKEN) === $this->maId;
    }

    public function testOhneKontoGiltDasAbo(): void
    {
        $this->assertTrue($this->aboGilt());
    }

    public function testGesperrtesKontoBeendetDasAbo(): void
    {
        $this->db->prepare("INSERT INTO users (id, username, password_hash, role, employee_id, active) VALUES ('u-anna', 'anna', 'x', 'employee', ?, 1)")
            ->execute([$this->maId]);
        $this->assertTrue($this->aboGilt());

        $this->db->exec("UPDATE users SET active = 0 WHERE id = 'u-anna'");

        $this->assertFalse($this->aboGilt());
    }

    public function testDeaktivierterMitarbeiterOderWiderrufenerLink(): void
    {
        $this->db->prepare("UPDATE employees SET active = 0 WHERE id = ?")->execute([$this->maId]);
        $this->assertFalse($this->aboGilt());

        $this->db->prepare("UPDATE employees SET active = 1 WHERE id = ?")->execute([$this->maId]);
        $this->db->exec("UPDATE calendar_tokens SET active = 0");
        $this->assertFalse($this->aboGilt());
    }
}
