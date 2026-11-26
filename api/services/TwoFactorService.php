<?php
/**
 * TwoFactorService - TOTP-based two-factor authentication
 *
 * - setup (secret generation, QR code)
 * - code validation
 * - backup codes
 * - encrypted secret storage
 */

require_once __DIR__ . '/../../lib/TOTP/TOTP.php';

class TwoFactorService {
    private $db;
    private $totp;
    /** Fallback key file when OWNSHIFT_2FA_KEY is not set */
    private string $keyFile;

    public function __construct($db, ?string $keyFile = null) {
        $this->db = $db;
        $this->totp = new TOTP($this->getIssuer());
        $this->keyFile = $keyFile ?? __DIR__ . '/../../.2fa-key';
    }

    /**
     * Makes sure the encryption key exists before 2FA is set up
     *
     * @throws RuntimeException with a message from the language file if the key file cannot be written
     */
    public function ensureKey(): void {
        $this->getEncryptionKey();
    }

    public function generateSecret() {
        return $this->totp->createSecret();
    }

    /** Provisioning URI for the QR code */
    public function getProvisioningUri($secret, $userLabel) {
        return $this->totp->getProvisioningUri($secret, $userLabel);
    }

    public function verifyCode(#[\SensitiveParameter] $secret, #[\SensitiveParameter] $code) {
        return $this->totp->verifyCode($secret, $code);
    }

    /**
     * Enables 2FA with the secret. $setupCode is the code that confirmed the
     * setup: its time step is stored as used, so the same code does not also
     * sign in afterwards (verifyUserCode).
     */
    public function enable2FA($userId, #[\SensitiveParameter] $secret, #[\SensitiveParameter] ?string $setupCode = null) {
        $encryptedSecret = $this->encryptSecret($secret);
        $step = $setupCode !== null ? $this->totp->findTimeStep($secret, $setupCode) : null;

        $stmt = $this->db->prepare("
            UPDATE users
            SET two_factor_secret = ?,
                two_factor_enabled = 1,
                two_factor_last_step = ?
            WHERE id = ?
        ");
        $stmt->execute([$encryptedSecret, $step, $userId]);

        return $stmt->rowCount() > 0;
    }

    /** Disables 2FA and deletes the backup codes */
    public function disable2FA($userId) {
        $stmt = $this->db->prepare("
            UPDATE users
            SET two_factor_secret = NULL,
                two_factor_enabled = 0
            WHERE id = ?
        ");
        $stmt->execute([$userId]);

        $this->deleteBackupCodes($userId);

        return $stmt->rowCount() > 0;
    }

    public function is2FAEnabled($userId) {
        $stmt = $this->db->prepare("SELECT two_factor_enabled FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return (bool)$stmt->fetchColumn();
    }

    /** The user's decrypted 2FA secret */
    public function getSecret($userId) {
        $stmt = $this->db->prepare("
            SELECT two_factor_secret FROM users WHERE id = ?
        ");
        $stmt->execute([$userId]);
        $encrypted = $stmt->fetchColumn();

        if (!$encrypted) {
            return null;
        }

        return $this->decryptSecret($encrypted);
    }

    /**
     * Validates a user's TOTP code. Each code is valid only once: the time step
     * of an accepted code is stored, the same and older steps are rejected
     * afterwards.
     */
    public function verifyUserCode($userId, #[\SensitiveParameter] $code) {
        $secret = $this->getSecret($userId);
        if (!$secret) {
            return false;
        }
        $step = $this->totp->findTimeStep($secret, $code);
        if ($step === null) {
            return false;
        }

        $stmt = $this->db->prepare("
            UPDATE users SET two_factor_last_step = ?
            WHERE id = ? AND (two_factor_last_step IS NULL OR two_factor_last_step < ?)
        ");
        $stmt->execute([$step, $userId, $step]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Generates and stores new backup codes, replacing the old ones
     *
     * @return array the generated codes (only available this once, stored hashed)
     */
    public function generateBackupCodes($userId, $count = 10) {
        $this->deleteBackupCodes($userId);

        $codes = [];
        $stmt = $this->db->prepare("
            INSERT INTO user_backup_codes (user_id, code_hash)
            VALUES (?, ?)
        ");

        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper(bin2hex(random_bytes(4)));
            // XXXX-XXXX for readability
            $formattedCode = substr($code, 0, 4) . '-' . substr($code, 4, 4);
            $codes[] = $formattedCode;

            $stmt->execute([$userId, password_hash($code, PASSWORD_DEFAULT)]);
        }

        return $codes;
    }

    public function verifyBackupCode($userId, #[\SensitiveParameter] $code) {
        $code = str_replace('-', '', strtoupper($code));

        $stmt = $this->db->prepare("
            SELECT id, code_hash FROM user_backup_codes
            WHERE user_id = ? AND used = 0
        ");
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            if (password_verify($code, $row['code_hash'])) {
                // used = 0 in the condition: two concurrent sign-ins with the
                // same code must not both succeed
                $updateStmt = $this->db->prepare("
                    UPDATE user_backup_codes SET used = 1 WHERE id = ? AND used = 0
                ");
                $updateStmt->execute([$row['id']]);
                return $updateStmt->rowCount() === 1;
            }
        }

        return false;
    }

    public function countBackupCodes($userId) {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM user_backup_codes
            WHERE user_id = ? AND used = 0
        ");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    public function deleteBackupCodes($userId) {
        $stmt = $this->db->prepare("DELETE FROM user_backup_codes WHERE user_id = ?");
        $stmt->execute([$userId]);
    }

    private function encryptSecret(#[\SensitiveParameter] $secret) {
        $key = $this->getEncryptionKey();
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt($secret, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $encrypted);
    }

    private function decryptSecret($encrypted) {
        $key = $this->getEncryptionKey();
        $data = base64_decode($encrypted);

        if (strlen($data) < 17) {
            return null;
        }

        $iv = substr($data, 0, 16);
        $encryptedData = substr($data, 16);

        return openssl_decrypt($encryptedData, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    }

    /**
     * Encryption key, in this order:
     * 1. environment variable OWNSHIFT_2FA_KEY (safest)
     * 2. file .2fa-key in the root (fallback for shared hosting)
     * 3. newly generated and stored as that file, but only while no user has
     *    an encrypted secret: if users have set up 2FA, the key they were
     *    encrypted with is lost (file deleted, environment variable gone, for
     *    example after an update replaced the .htaccess that set it), and a
     *    new key would silently make every secret unreadable
     *
     * @throws RuntimeException with a message from the language file if the key
     *         file cannot be written, exists but is unreadable, empty or
     *         incomplete, or is missing while secrets exist
     */
    private function getEncryptionKey() {
        $envKey = getenv('OWNSHIFT_2FA_KEY');
        if ($envKey !== false && !empty($envKey)) {
            return hash('sha256', $envKey, true);
        }

        if (!file_exists($this->keyFile)) {
            $secrets = $this->db->query("SELECT COUNT(*) FROM users WHERE two_factor_secret IS NOT NULL AND two_factor_secret <> ''")->fetchColumn();
            if ((int)$secrets > 0) {
                throw new RuntimeException(t('auth.two_factor_key_missing'));
            }
            $this->writeNewKey();
        }
        return hash('sha256', $this->readKey(), true);
    }

    /**
     * Key from the key file: exactly 64 hex digits as written by writeNewKey.
     * Never an empty or partial key, which would silently encrypt with a
     * different key than before.
     *
     * @throws RuntimeException
     */
    private function readKey(): string {
        $content = @file_get_contents($this->keyFile);
        $key = $content === false ? '' : trim($content);
        if (preg_match('/^[0-9a-f]{64}$/i', $key) !== 1) {
            throw new RuntimeException(t('auth.two_factor_key_invalid'));
        }
        return $key;
    }

    /**
     * Writes a new random key atomically: first into a temporary file next to
     * the key file, then linked or renamed into place, so a reader never sees
     * a partly written key. If another request stored its key first, that one
     * stays (link fails for an existing file).
     *
     * @throws RuntimeException if the key cannot be stored
     */
    private function writeNewKey(): void {
        $tmp = $this->keyFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // Without a stored key the secret could not be decrypted at the next sign-in
        if (@file_put_contents($tmp, bin2hex(random_bytes(32))) === false) {
            @unlink($tmp);
            throw new RuntimeException(t('auth.two_factor_key_not_writable'));
        }
        @chmod($tmp, 0600);
        $stored = @link($tmp, $this->keyFile) || (!file_exists($this->keyFile) && @rename($tmp, $this->keyFile));
        @unlink($tmp);
        if (!$stored && !file_exists($this->keyFile)) {
            throw new RuntimeException(t('auth.two_factor_key_not_writable'));
        }
    }

    private function getIssuer() {
        return Settings::get($this->db, 'general', 'app_name') ?: 'OwnShift';
    }

    /** 2FA status of all active users */
    public function getAll2FAStatus() {
        $stmt = $this->db->query("
            SELECT id, username, two_factor_enabled
            FROM users
            WHERE active = 1
            ORDER BY username
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function adminReset2FA($userId) {
        return $this->disable2FA($userId);
    }
}
