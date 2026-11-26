<?php

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * Export-Token Scope Enforcement Tests
 * 
 * Testet dass:
 * - Export-Tokens nur für den gespeicherten Scope gültig sind
 * - Query-Token-Fallback nur für erlaubte Routen funktioniert
 * - Passwort-Komplexität bei User-Erstellung geprüft wird
 * - Secrets über Env-Variablen priorisiert werden
 */
class ExportTokenScopeTest extends TestCase
{
    private \PDO $db;
    private \Auth $auth;

    protected function setUp(): void
    {
        $this->db = \createTestDatabase();

        // Abhängigkeiten laden
        if (!class_exists('Registry', false)) {
            require_once API_PATH . '/core/Registry.php';
        }
        if (!class_exists('AuthMiddleware', false)) {
            require_once API_PATH . '/middleware/AuthMiddleware.php';
        }

        \Registry::set('db', $this->db);
        $this->auth = new \Auth($this->db);
        \Registry::set('auth', $this->auth);

        // Test-User anlegen
        $this->db->exec("INSERT OR IGNORE INTO employees (id, name, weekly_hours)
                         VALUES ('test-ma-scope', 'Scope Tester', 40)");
        $this->db->exec("INSERT OR IGNORE INTO users (id, username, password_hash, role, active, employee_id)
                         VALUES ('user-scope', 'scope_user', '" . password_hash('Test1234!', PASSWORD_DEFAULT) . "', 'admin', 1, 'test-ma-scope')");
    }

    public function testExportTokenEinesDeaktiviertenMitarbeitersGiltNicht(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare("INSERT INTO export_tokens (token, user_id, scope, expires_at)
                            VALUES (?, 'user-scope', '/export/employees', datetime('now', '+5 minutes'))")
            ->execute([\Auth::tokenHash($token)]);
        $this->db->exec("UPDATE employees SET active = 0 WHERE id = 'test-ma-scope'");

        $this->assertNull(\AuthMiddleware::verifyExportToken($this->db, $this->auth, $token, '/export/employees/2026/4'));
    }

    /**
     * Testet dass verifyExportToken bei passendem Scope den User zurückgibt
     */
    public function testExportTokenValidScopeReturnsUser(): void
    {
        // Export-Token erstellen
        $token = bin2hex(random_bytes(32));
        $scope = '/export/employees';
        $this->db->prepare("INSERT INTO export_tokens (token, user_id, scope, expires_at) 
                            VALUES (?, 'user-scope', ?, datetime('now', '+5 minutes'))")
            ->execute([\Auth::tokenHash($token), $scope]);

        // Scope-passende Route prüfen
        $user = \AuthMiddleware::verifyExportToken($this->db, $this->auth, $token, '/export/employees/2026/4');
        $this->assertNotNull($user, 'Token mit passendem Scope-Prefix sollte akzeptiert werden');
        $this->assertEquals('user-scope', $user['id']);
    }

    /**
     * Testet dass verifyExportToken bei NICHT passendem Scope null zurückgibt
     */
    public function testExportTokenInvalidScopeReturnsNull(): void
    {
        $token = bin2hex(random_bytes(32));
        $scope = '/export/employees';
        $this->db->prepare("INSERT INTO export_tokens (token, user_id, scope, expires_at) 
                            VALUES (?, 'user-scope', ?, datetime('now', '+5 minutes'))")
            ->execute([\Auth::tokenHash($token), $scope]);

        // error_log output unterdrücken (erwarteter Security-Log)
        $this->expectOutputRegex('/.*scope mismatch.*/');

        // Andere Route sollte abgelehnt werden
        $user = \AuthMiddleware::verifyExportToken($this->db, $this->auth, $token, '/export/areas/2026/4');

        $this->assertNull($user, 'Token mit nicht-passendem Scope sollte abgelehnt werden');
    }

    /**
     * Testet dass abgelaufene Export-Tokens nicht akzeptiert werden
     */
    public function testExpiredExportTokenReturnsNull(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare("INSERT INTO export_tokens (token, user_id, scope, expires_at) 
                            VALUES (?, 'user-scope', '/export/test', datetime('now', '-1 minute'))")
            ->execute([\Auth::tokenHash($token)]);

        $user = \AuthMiddleware::verifyExportToken($this->db, $this->auth, $token, '/export/test');
        $this->assertNull($user, 'Abgelaufener Token sollte abgelehnt werden');
    }

    /**
     * Ein Token ohne Scope gilt für keine Route (früher als Platzhalter für alle)
     */
    public function testLeererScopeGiltFuerKeineRoute(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare("INSERT INTO export_tokens (token, user_id, scope, expires_at) 
                            VALUES (?, 'user-scope', '', datetime('now', '+5 minutes'))")
            ->execute([\Auth::tokenHash($token)]);

        $this->expectOutputRegex('/.*scope mismatch.*/');
        $this->assertNull(\AuthMiddleware::verifyExportToken($this->db, $this->auth, $token, '/export/employees/2026/4'));
    }

    /**
     * Testet Query-Token Whitelist
     */
    public function testQueryTokenAllowedRoutes(): void
    {
        $reflection = new \ReflectionClass(\AuthMiddleware::class);
        $method = $reflection->getMethod('isQueryTokenAllowed');

        // Erlaubte Routen
        $this->assertTrue($method->invoke(null, '/export/employees/2026/4'));
        $this->assertFalse($method->invoke(null, '/display/tokens'));
        $this->assertFalse($method->invoke(null, '/system/backup'));

        // Nicht erlaubte Routen
        $this->assertFalse($method->invoke(null, '/users'));
        $this->assertFalse($method->invoke(null, '/employees'));
        $this->assertFalse($method->invoke(null, '/dienstplan/2026/1'));
        $this->assertFalse($method->invoke(null, '/admin/audit-log'));
        $this->assertFalse($method->invoke(null, '/auth/me'));
    }

    /**
     * Testet Passwort-Komplexität bei User-Erstellung
     */
    public function testPasswordComplexityOnUserCreation(): void
    {
        // Zu einfaches Passwort (nur Kleinbuchstaben)
        $result = $this->auth->validateNewUser([
            'username' => 'new_user_test',
            'password' => 'einfachespasswort'
        ]);
        $this->assertFalse($result['valid'], 'Einfaches Passwort sollte abgelehnt werden');

        // Zu kurz
        $result = $this->auth->validateNewUser([
            'username' => 'new_user_test',
            'password' => 'Ab1!'
        ]);
        $this->assertFalse($result['valid'], 'Zu kurzes Passwort sollte abgelehnt werden');

        // Ohne Sonderzeichen
        $result = $this->auth->validateNewUser([
            'username' => 'new_user_test',
            'password' => 'TestPasswort123'
        ]);
        $this->assertFalse($result['valid'], 'Passwort ohne Sonderzeichen sollte abgelehnt werden');

        // Gültiges Passwort
        $result = $this->auth->validateNewUser([
            'username' => 'new_user_test',
            'password' => 'SicheresPasswort1!'
        ]);
        $this->assertTrue($result['valid'], 'Komplexes Passwort sollte akzeptiert werden');
    }

    /**
     * Testet dass createUser die Komplexitätsprüfung nutzt
     */
    public function testCreateUserRejectsWeakPassword(): void
    {
        $result = $this->auth->createUser([
            'username' => 'weak_pw_user',
            'password' => 'schwach',
            'role' => 'employee'
        ]);
        $this->assertFalse($result['success'], 'createUser sollte schwaches Passwort ablehnen');
        $this->assertStringContainsString('Passwort', $result['error']);
    }

    /**
     * Testet dass Passwort den Benutzernamen nicht enthalten darf
     */
    public function testPasswordMustNotContainUsername(): void
    {
        $result = $this->auth->validatePasswordComplexity('Admin1234!', 'admin');
        $this->assertFalse($result['valid'], 'Passwort das Benutzernamen enthält sollte abgelehnt werden');
    }
}
