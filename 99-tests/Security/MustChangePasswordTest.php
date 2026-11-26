<?php
/**
 * Security Tests: Serverseitige Erzwingung der Passwortänderung
 *
 * Verhindert, dass ein Initial-/Temporär-Passwort (must_change_password=1) für
 * beliebige API-Aufrufe genutzt wird. Bisher lag die Erzwingung nur im Frontend.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\ApiTestCase;
use PDO;


class MustChangePasswordTest extends ApiTestCase
{
    private function makeUser(int $mustChange): array
    {
        $id = 'pw-' . uniqid();
        $stmt = $this->db->prepare("
            INSERT INTO users (id, username, email, password_hash, role, active, must_change_password)
            VALUES (?, ?, ?, ?, 'admin', 1, ?)
        ");
        $stmt->execute([$id, 'user_' . $id, $id . '@test.local', password_hash('Temp123!', PASSWORD_DEFAULT), $mustChange]);
        return ['id' => $id, 'must_change_password' => $mustChange];
    }

    // ---- Middleware-Entscheidungslogik ----

    public function testBlocksArbitraryRouteWhenPasswordChangeRequired(): void
    {
        $user = ['must_change_password' => 1];
        $this->assertTrue(\AuthMiddleware::mustBlockForPasswordChange($user, '/employees'));
        $this->assertTrue(\AuthMiddleware::mustBlockForPasswordChange($user, '/dienstplan/2026/30'));
        $this->assertTrue(\AuthMiddleware::mustBlockForPasswordChange($user, '/users'));
    }

    public function testAllowsPasswordChangeAndSelfStatusRoutes(): void
    {
        $user = ['must_change_password' => 1];
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange($user, '/auth/change-password'));
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange($user, '/auth/logout'));
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange($user, '/auth/me'));
    }

    public function testDoesNotBlockWhenFlagNotSet(): void
    {
        $user = ['must_change_password' => 0];
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange($user, '/employees'));

        // Fehlendes Feld (z.B. Export-Token-User) darf ebenfalls nicht blocken
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange([], '/employees'));
    }

    // ---- Daten-Plumbing: verifySession liefert das Flag ----

    public function testVerifySessionExposesMustChangePasswordFlag(): void
    {
        $auth = new \Auth($this->db);
        $user = $this->makeUser(1);
        $token = $this->createSession($user['id']);

        $sessionUser = $auth->verifySession($token);
        $this->assertNotFalse($sessionUser);
        $this->assertArrayHasKey('must_change_password', $sessionUser, 'verifySession muss das Flag liefern, damit die Middleware es auswerten kann');
        $this->assertEquals(1, (int)$sessionUser['must_change_password']);

        // Middleware würde diesen User auf beliebiger Route blocken
        $this->assertTrue(\AuthMiddleware::mustBlockForPasswordChange($sessionUser, '/employees'));
    }

    public function testFlagClearedAfterResetUnblocksAccess(): void
    {
        $auth = new \Auth($this->db);
        $user = $this->makeUser(1);
        $token = $this->createSession($user['id']);

        // Passwortänderung setzt das Flag zurück (siehe Auth::changePassword / DB)
        $this->db->prepare("UPDATE users SET must_change_password = 0 WHERE id = ?")->execute([$user['id']]);

        $sessionUser = $auth->verifySession($token);
        $this->assertEquals(0, (int)$sessionUser['must_change_password']);
        $this->assertFalse(\AuthMiddleware::mustBlockForPasswordChange($sessionUser, '/employees'));
    }
}
