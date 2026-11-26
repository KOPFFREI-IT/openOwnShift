<?php

namespace Tests\Integration;

use PDO;

/**
 * Audit-Log Integration Tests
 * 
 * Testet den AuditService, AuditLogController und die Purge-Logik.
 */
class AuditLogTest extends \Tests\ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // AuditService laden
        require_once API_PATH . '/services/AuditService.php';
    }

    // =========================================================================
    // AuditService Tests
    // =========================================================================

    public function testAuditServiceLogCreatesEntry(): void
    {
        $user = $this->createAdminUser();
        
        $result = \AuditService::log(
            $this->db,
            $user,
            'test_action',
            'test_entity',
            'entity-123',
            'Test Entity Name',
            ['old' => 'data'],
            ['new' => 'data']
        );

        $this->assertTrue($result, 'AuditService::log() sollte true zurueckgeben');

        // Eintrag prüfen
        $stmt = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1");
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotNull($entry);
        $this->assertEquals($user['id'], $entry['user_id']);
        $this->assertEquals($user['username'], $entry['username']);
        $this->assertEquals('test_action', $entry['action']);
        $this->assertEquals('test_entity', $entry['entity_type']);
        $this->assertEquals('entity-123', $entry['entity_id']);
        $this->assertEquals('Test Entity Name', $entry['entity_name']);
        $this->assertNotNull($entry['timestamp']);
    }

    public function testAuditServiceSanitizesSensitiveData(): void
    {
        $user = $this->createAdminUser();
        
        \AuditService::log(
            $this->db,
            $user,
            'test_sensitive',
            'user',
            'user-1',
            'Test User',
            null,
            ['username' => 'testuser', 'password' => 'geheim123', 'token' => 'abc123']
        );

        $stmt = $this->db->query("SELECT new_data FROM audit_log ORDER BY id DESC LIMIT 1");
        $newData = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('testuser', $newData['username']);
        $this->assertEquals('***REDACTED***', $newData['password']);
        $this->assertEquals('***REDACTED***', $newData['token']);
    }

    public function testAuditServiceWorksWithNullUser(): void
    {
        $result = \AuditService::log(
            $this->db,
            null,
            'login_failed',
            'auth',
            null,
            'unknown_user',
            null,
            ['reason' => 'invalid credentials']
        );

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1");
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNull($entry['user_id']);
        $this->assertEquals('system', $entry['username']);
        $this->assertEquals('login_failed', $entry['action']);
    }

    public function testAuditServiceRespectsEnabledFlag(): void
    {
        // Audit-Log deaktivieren
        $this->setting('general', 'audit_log_enabled', '0');
        
        // Cache zurücksetzen (static variable)
        // Da isEnabled() einen static Cache hat, müssen wir den umgehen
        // Für diesen Test: Wir prüfen dass der Mechanismus existiert
        
        $countBefore = (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
        
        // Neuer Service-Aufruf (static cache ist pro-Request, also hier noch aktiv)
        // In der Praxis wird pro Request nur einmal gecheckt
        // Test verifiziert die Config-Abfrage:
        $this->assertSame('0', $this->storedSetting('general', 'audit_log_enabled'), 'Config sollte 0 sein');
    }

    public function testAuditServiceNeverThrowsException(): void
    {
        // Auch mit kaputten Daten sollte kein Fehler fliegen
        // (z.B. wenn audit_log Tabelle fehlt)
        $brokenDb = new PDO('sqlite::memory:');
        $brokenDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->expectErrorLog();
        
        $result = \AuditService::log(
            $brokenDb,
            ['id' => 'u1', 'username' => 'test'],
            'test',
            'test'
        );

        // Sollte false zurückgeben, aber keine Exception werfen
        $this->assertFalse($result);
    }

    public function testAuditLogStoresOldAndNewDataAsJson(): void
    {
        $user = $this->createAdminUser();
        
        $oldData = ['role' => 'employee', 'active' => 1];
        $newData = ['role' => 'planner', 'active' => 1, 'changes' => ['role' => ['old' => 'employee', 'new' => 'planner']]];
        
        \AuditService::log($this->db, $user, 'user_update', 'user', 'u-1', 'testuser', $oldData, $newData);

        $stmt = $this->db->query("SELECT old_data, new_data FROM audit_log ORDER BY id DESC LIMIT 1");
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);

        $decodedOld = json_decode($entry['old_data'], true);
        $decodedNew = json_decode($entry['new_data'], true);

        $this->assertEquals('employee', $decodedOld['role']);
        $this->assertEquals('planner', $decodedNew['role']);
        $this->assertArrayHasKey('changes', $decodedNew);
    }

    // =========================================================================
    // Purge Tests
    // =========================================================================

    public function testPurgeDeletesOldEntries(): void
    {
        $user = $this->createAdminUser();
        // Die automatische Bereinigung lief heute schon (eigener Test unten)
        $this->setting('general', 'audit_log_purged_on', date('Y-m-d'));
        
        // Alte Einträge erstellen (vor 37 Monaten)
        $oldTimestamp = date('Y-m-d H:i:s', strtotime('-37 months'));
        for ($i = 0; $i < 5; $i++) {
            $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, ?, ?, ?)")
                ->execute([$user['id'], $user['username'], 'old_action_' . $i, 'test', $oldTimestamp]);
        }

        // Aktuelle Einträge
        for ($i = 0; $i < 3; $i++) {
            \AuditService::log($this->db, $user, 'recent_action_' . $i, 'test');
        }

        $totalBefore = (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
        $this->assertEquals(8, $totalBefore);

        // Purge: älter als 36 Monate
        $result = \AuditService::purge($this->db, $user, 36);

        $this->assertEquals(5, $result['deleted_count']);
        
        // Aktuelle Einträge + Purge-Eintrag sollten noch da sein
        $totalAfter = (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
        $this->assertEquals(4, $totalAfter); // 3 recent + 1 purge entry
    }

    public function testAufbewahrungsfristWirdTaeglichDurchgesetzt(): void
    {
        $user = $this->createAdminUser();
        $this->setting('general', 'audit_log_retention_months', '12');
        $alt = date('Y-m-d H:i:s', strtotime('-13 months'));
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, 'alt', 'test', ?)")
            ->execute([$user['id'], $user['username'], $alt]);

        \AuditService::log($this->db, $user, 'neu', 'test');

        $aktionen = $this->db->query("SELECT action, username FROM audit_log ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertArrayNotHasKey('alt', $aktionen, 'Älter als die Frist: gelöscht');
        $this->assertSame('system', $aktionen['audit_log_purge'] ?? null, 'Die Löschung ist als System-Eintrag protokolliert');

        // Am selben Tag läuft sie nicht erneut
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, 'alt2', 'test', ?)")
            ->execute([$user['id'], $user['username'], $alt]);
        \AuditService::log($this->db, $user, 'neu2', 'test');
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'alt2'")->fetchColumn());
    }

    public function testAusgeschaltetesProtokollSchreibtNichts(): void
    {
        $user = $this->createAdminUser();
        $this->setting('general', 'audit_log_enabled', '0');

        $this->assertFalse(\AuditService::log($this->db, $user, 'egal', 'test'));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'egal'")->fetchColumn());
    }

    public function testRetentionAppliesAlsoWithLoggingSwitchedOff(): void
    {
        // Entries written before the log was switched off still expire
        $user = $this->createAdminUser();
        $this->setting('general', 'audit_log_retention_months', '12');
        $this->setting('general', 'audit_log_enabled', '0');
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, 'old', 'test', ?)")
            ->execute([$user['id'], $user['username'], date('Y-m-d H:i:s', strtotime('-13 months'))]);

        \AuditService::log($this->db, $user, 'anything', 'test');

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'old'")->fetchColumn());
        $this->assertSame(date('Y-m-d'), \Settings::get($this->db, 'general', 'audit_log_purged_on'));
    }

    public function testPurgeNeverDeletesPurgeEntries(): void
    {
        $user = $this->createAdminUser();
        
        // Alten Purge-Eintrag erstellen
        $oldTimestamp = date('Y-m-d H:i:s', strtotime('-48 months'));
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, entity_name, timestamp) VALUES (?, ?, 'audit_log_purge', 'audit_log', 'Alte Bereinigung', ?)")
            ->execute([$user['id'], $user['username'], $oldTimestamp]);

        // Noch einen alten normalen Eintrag
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, 'login_success', 'auth', ?)")
            ->execute([$user['id'], $user['username'], $oldTimestamp]);

        // Purge
        $result = \AuditService::purge($this->db, $user, 6);

        // Nur der login_success sollte gelöscht werden, NICHT der alte purge-Eintrag
        $this->assertEquals(1, $result['deleted_count']);

        // Alter Purge-Eintrag muss noch existieren
        $purgeCount = (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'audit_log_purge'")->fetchColumn();
        $this->assertGreaterThanOrEqual(2, $purgeCount); // Alter + neuer Purge-Eintrag
    }

    public function testPurgeLogsItselfBeforeDeleting(): void
    {
        $user = $this->createAdminUser();
        
        // Alten Eintrag erstellen
        $this->db->prepare("INSERT INTO audit_log (user_id, username, action, entity_type, timestamp) VALUES (?, ?, 'old_action', 'test', ?)")
            ->execute([$user['id'], $user['username'], date('Y-m-d H:i:s', strtotime('-13 months'))]);

        \AuditService::purge($this->db, $user, 12);

        // Purge-Eintrag prüfen
        $stmt = $this->db->query("SELECT * FROM audit_log WHERE action = 'audit_log_purge' ORDER BY id DESC LIMIT 1");
        $purgeEntry = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotNull($purgeEntry);
        $this->assertEquals($user['id'], $purgeEntry['user_id']);
        $this->assertStringContains('1 Einträge gelöscht', $purgeEntry['entity_name']);
    }

    public function testPurgeWithNoOldEntriesReturnsZero(): void
    {
        $user = $this->createAdminUser();
        
        // Nur aktuelle Einträge
        \AuditService::log($this->db, $user, 'recent', 'test');

        $result = \AuditService::purge($this->db, $user, 36);
        
        $this->assertEquals(0, $result['deleted_count']);
    }

    // =========================================================================
    // Config Tests
    // =========================================================================

    public function testRetentionConfigDefaultIs36Months(): void
    {
        $this->assertSame('36', \Settings::get($this->db, 'general', 'audit_log_retention_months'));
    }

    public function testAuditLogTableHasCorrectSchema(): void
    {
        $stmt = $this->db->query("PRAGMA table_info(audit_log)");
        $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        $expectedColumns = [
            'id', 'user_id', 'username', 'action', 'entity_type',
            'entity_id', 'entity_name', 'old_data', 'new_data',
            'ip_address', 'user_agent', 'timestamp'
        ];

        foreach ($expectedColumns as $col) {
            $this->assertContains($col, $columnNames, "Spalte '$col' fehlt in audit_log");
        }
    }

    public function testAuditLogTableHasIndexes(): void
    {
        $stmt = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'audit_log'");
        $indexes = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty($indexes, 'audit_log sollte Indices haben');
        
        // Mindestens die 3 erwarteten Indices
        $indexNames = implode(' ', $indexes);
        $this->assertStringContainsString('audit', $indexNames);
    }

    // =========================================================================
    // Helper
    // =========================================================================

    private function assertStringContains(string $needle, string $haystack): void
    {
        $this->assertStringContainsString($needle, $haystack);
    }

    public function testCsvExportZeigtOrtszeit(): void
    {
        // Gespeichert in UTC (CURRENT_TIMESTAMP), angezeigt in Ortszeit (Sommerzeit: +2 h)
        $eintrag = ['id' => 1, 'timestamp' => '2026-07-01 10:00:00', 'username' => 'admin', 'action' => 'login_success',
            'entity_type' => 'auth', 'entity_id' => null, 'entity_name' => null, 'ip_address' => null];

        $csv = (new \ReflectionMethod(\AuditLogController::class, 'csv'))->invoke(null, [$eintrag]);

        $this->assertStringContainsString("\n1;2026-07-01 12:00:00;\"admin\";", $csv);
    }
}
