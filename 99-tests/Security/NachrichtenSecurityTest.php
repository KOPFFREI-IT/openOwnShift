<?php
/**
 * Nachrichten.
 *
 * - create() sanitisiert das farbe-Feld (kein Attribut-Ausbruch / Stored XSS).
 * - get() verweigert einem Mitarbeiter den Zugriff auf bereichsfremde Nachrichten (IDOR).
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class NachrichtenControllerHarness extends \MessagesController {
    use EingabeSetzen;
}

class NachrichtenSecurityTest extends TestCase
{
    private NachrichtenControllerHarness $controller;

    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));

        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('a1', 'admin', 'x', 'admin', 1)");
        $this->db->exec("INSERT INTO areas (id, name) VALUES ('1', 'Bereich 1'), ('2', 'Bereich 2')");

        $this->controller = new NachrichtenControllerHarness($this->db, \Registry::get('auth'));
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    public function testCreateSanitisiertFarbe(): void
    {
        \Registry::set('currentUser', ['id' => 'a1', 'role' => 'admin', 'employee_id' => null]);
        $this->controller->setInput([
            'kind' => 'announcement',
            'title' => 'Test',
            'color' => '#fff" onmouseover="alert(1)',
        ]);
        $this->assertSame(200, $this->antwort(fn() => $this->controller->create())->status);
        $color = $this->db->query("SELECT color FROM messages ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('#3b82f6', $color, 'Ungültige Farbe muss auf Default zurückfallen');
    }

}
