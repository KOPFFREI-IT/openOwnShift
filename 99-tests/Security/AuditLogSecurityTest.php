<?php

namespace Tests\Security;

use PDO;

/**
 * Audit-Log: sensible Felder werden geschwärzt, Bereinigung nur mit
 * Mindestfrist, Bereinigungs-Einträge selbst sind unlöschbar.
 * Der Zugriffsschutz steht in AdminEndpunkteTest.
 */
class AuditLogSecurityTest extends \Tests\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestUsers();
    }

    private function createTestUsers(): void
    {
        // Mitarbeiter ZUERST (FK: users.employee_id -> mitarbeiter.id)
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours) 
                         VALUES ('test-ma-1', 'Test Mitarbeiter', 40)");

        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) 
                         VALUES ('admin-1', 'admin_test', '" . password_hash('admin', PASSWORD_DEFAULT) . "', 'admin', 1)");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) 
                         VALUES ('planer-1', 'planer_test', '" . password_hash('planner', PASSWORD_DEFAULT) . "', 'planner', 1)");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active, employee_id) 
                         VALUES ('ma-1', 'mitarbeiter_test', '" . password_hash('mitarbeiter', PASSWORD_DEFAULT) . "', 'employee', 1, 'test-ma-1')");
    }

    // =========================================================================
    // Data Protection Tests
    // =========================================================================

    public function testSensitiveFieldsAreRedacted(): void
    {
        $sensitiveFields = ['password', 'password_hash', 'token', 'secret', 'two_factor_secret', 'backup_codes'];
        
        foreach ($sensitiveFields as $field) {
            $testData = [$field => 'sensitive_value_' . $field, 'safe_field' => 'visible'];
            
            \AuditService::log(
                $this->db,
                ['id' => 'admin-1', 'username' => 'admin_test'],
                'test_sensitive_' . $field,
                'test',
                null,
                null,
                null,
                $testData
            );
        }

        $stmt = $this->db->query("SELECT new_data, action FROM audit_log WHERE action LIKE 'test_sensitive_%'");
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($entries as $entry) {
            $data = json_decode($entry['new_data'], true);
            $this->assertIsArray($data, 'new_data sollte JSON-Array sein');
            
            // Das sensitive Feld muss redacted sein
            foreach ($sensitiveFields as $field) {
                if (isset($data[$field])) {
                    $this->assertEquals('***REDACTED***', $data[$field], 
                        "Feld '$field' sollte redacted sein in Action {$entry['action']}");
                }
            }
            
            // Das sichere Feld muss sichtbar bleiben
            if (isset($data['safe_field'])) {
                $this->assertEquals('visible', $data['safe_field']);
            }
        }
    }

    public function testPurgeVerlangtMindestensSechsMonate(): void
    {
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin_test', 'role' => 'admin']);
        $controller = new class($this->db) extends \AuditLogController { use \Tests\Support\EingabeSetzen; };
        $controller->setInput(['older_than_months' => 5, 'confirm' => true]);

        $this->assertSame(400, $this->antwort(fn() => $controller->purge([]))->status);
    }

    public function testPurgeEntriesCanNeverBeDeleted(): void
    {
        $admin = ['id' => 'admin-1', 'username' => 'admin_test'];
        
        // Erstelle einen sehr alten Purge-Eintrag (5 Jahre)
        $veryOldDate = date('Y-m-d H:i:s', strtotime('-60 months'));
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, entity_name, timestamp) VALUES (?, ?, 'audit_log_purge', 'audit_log', 'Historische Bereinigung', ?)")
            ->execute(['admin-1', 'admin_test', $veryOldDate]);

        // Fuehre aggressives Purge aus (nur 6 Monate behalten)
        $result = \AuditService::purge($this->db, $admin, 6);

        // Der alte Purge-Eintrag muss noch da sein
        $oldPurge = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'audit_log_purge' AND entity_name = 'Historische Bereinigung'")->fetchColumn();
        $this->assertEquals(1, (int)$oldPurge, 'Alter Purge-Eintrag darf nicht geloescht werden');
    }

    // =========================================================================
    // Konfiguration
    // =========================================================================

    public function testAuditLogConfigDefaultExists(): void
    {
        $configs = \Settings::all($this->db, 'general');
        $this->assertSame('1', $configs['audit_log_enabled']);
        $this->assertSame('36', $configs['audit_log_retention_months']);
    }

    // =========================================================================
    // Multiple Entries Test
    // =========================================================================

    public function testMultipleAuditEntriesAreOrdered(): void
    {
        $admin = ['id' => 'admin-1', 'username' => 'admin_test'];
        
        for ($i = 1; $i <= 5; $i++) {
            \AuditService::log($this->db, $admin, "action_{$i}", 'test', "id-{$i}", "Name {$i}");
        }

        $stmt = $this->db->query("SELECT action FROM audit_log ORDER BY id ASC");
        $actions = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertCount(5, $actions);
        $this->assertEquals('action_1', $actions[0]);
        $this->assertEquals('action_5', $actions[4]);
    }

    public function testAuditLogHandlesSpecialCharacters(): void
    {
        $admin = ['id' => 'admin-1', 'username' => 'admin_test'];
        
        \AuditService::log(
            $this->db,
            $admin,
            'test_special',
            'test',
            null,
            'Müller-Lüdenscheid <script>alert("xss")</script>',
            null,
            ['note' => "O'Brien & Sons \"GmbH\""]
        );

        $stmt = $this->db->query("SELECT entity_name, new_data FROM audit_log WHERE action = 'test_special'");
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertStringContainsString('Müller', $entry['entity_name']);
        $this->assertStringContainsString('<script>', $entry['entity_name']); // Gespeichert, aber Frontend escaped
        
        $data = json_decode($entry['new_data'], true);
        $this->assertStringContainsString("O'Brien", $data['note']);
    }
}
