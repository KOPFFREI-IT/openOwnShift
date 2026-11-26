<?php
/**
 * Basis für Tests, die Benutzerkonten und Sitzungen in der Datenbank brauchen
 */

declare(strict_types=1);

namespace Tests;

abstract class ApiTestCase extends TestCase
{
    /** Legt eine gültige Sitzung an und gibt ihr Token im Klartext zurück (gespeichert ist der Hash) */
    protected function createSession(string $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare("
            INSERT INTO user_sessions (id, user_id, token, expires_at, ip_address, user_agent)
            VALUES (?, ?, ?, ?, '127.0.0.1', 'PHPUnit Test')
        ")->execute(['session-' . uniqid(), $userId, \Auth::tokenHash($token), gmdate('Y-m-d H:i:s', strtotime('+8 hours'))]);

        return $token;
    }

    /**
     * Legt ein aktives Konto der Rolle an (ohne Passwortzwang, 2FA nach Wahl)
     *
     * @return array{id: string, username: string, email: string, password: string, role: string, employee_id: ?string, two_factor_enabled: bool}
     */
    protected function createUserWithRole(string $role, ?string $employeeId = null, bool $enable2FA = false): array
    {
        $userId = 'user-' . uniqid();
        $username = 'test_' . $role . '_' . uniqid();

        $this->db->prepare("
            INSERT INTO users (id, username, email, password_hash, role, employee_id, active, must_change_password, two_factor_enabled)
            VALUES (?, ?, ?, ?, ?, ?, 1, 0, ?)
        ")->execute([
            $userId, $username, $username . '@test.local', password_hash('Test123!', PASSWORD_DEFAULT),
            $role, $employeeId, $enable2FA ? 1 : 0,
        ]);

        return [
            'id' => $userId,
            'username' => $username,
            'email' => $username . '@test.local',
            'password' => 'Test123!',
            'role' => $role,
            'employee_id' => $employeeId,
            'two_factor_enabled' => $enable2FA,
        ];
    }

    protected function createAdminUser(): array
    {
        return $this->createUserWithRole('admin');
    }
}
