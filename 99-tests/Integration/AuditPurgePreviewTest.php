<?php
/**
 * Purge-Preview liefert die Felder im 'data'-Wrapper,
 * damit das Frontend (audit-log.js liest preview.data.affected_count) das Purge
 * überhaupt anbieten kann.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AuditLogHarness extends \AuditLogController {
    use EingabeSetzen;
}

class AuditPurgePreviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
        \Registry::set('currentUser', ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        parent::tearDown();
    }

    public function testPreviewLiefertAffectedCountImDataWrapper(): void
    {
        // Zwei alte Einträge (10 Monate) + einer frisch
        $alt = date('Y-m-d H:i:s', strtotime('-10 months'));
        $this->db->exec("INSERT INTO audit_log (action, entity_type, username, timestamp) VALUES ('login','auth','u1','$alt')");
        $this->db->exec("INSERT INTO audit_log (action, entity_type, username, timestamp) VALUES ('login','auth','u2','$alt')");
        $this->db->exec("INSERT INTO audit_log (action, entity_type, username, timestamp) VALUES ('login','auth','u3', datetime('now'))");

        $controller = new AuditLogHarness($this->db);
        $controller->setInput(['older_than_months' => 6, 'confirm' => false]);

        $r = $this->antwort(fn() => $controller->purge([]));
        $this->assertSame(200, $r->status);
        $this->assertArrayHasKey('data', $r->daten, 'Antwort muss data-Wrapper haben');
        $this->assertArrayHasKey('affected_count', $r->nutzdaten());
        $this->assertSame(2, (int)$r->nutzdaten()['affected_count'], 'Nur die zwei alten Einträge zählen');
        $this->assertArrayHasKey('cutoff_date', $r->nutzdaten());
    }
}
