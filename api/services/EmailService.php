<?php
/**
 * Sends mails through SMTP with PHPMailer.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../../lib/PHPMailer/SMTP.php';

class EmailService {
    /** Seconds to wait for the mail server (PHPMailer default: 300) */
    private const SMTP_TIMEOUT = 15;
    /** Run time granted anew for every mail of the request (sending to many recipients) */
    private const RUNTIME_PER_MAIL = 60;

    private $db;
    private $config;
    private static $encryptionKey = null;
    /** One SMTP connection for all mails of this instance */
    private ?PHPMailer $mailer = null;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->loadConfig();
    }

    private function loadConfig() {
        $this->config = Settings::all($this->db, 'mail');

        if ($this->config['enabled'] !== '1') {
            throw new Exception(t('mail.not_configured'));
        }

        if ($this->config['password']) {
            $this->config['password'] = $this->decryptPassword($this->config['password']);
        }
    }

    /** Marks passwords stored with AES-256-GCM (outside the Base64 alphabet) */
    private const GCM = 'gcm:';
    private const GCM_IV = 12;
    private const GCM_TAG = 16;

    /** IV length in bytes of the former storage (AES-256-CBC) */
    private const IV_LENGTH = 16;

    /**
     * 32-byte key for AES-256-GCM: the generated key (64 hex characters) as
     * bytes, a freely chosen one (OWNSHIFT_SMTP_KEY) through SHA-256
     */
    private static function aeadKey(string $key): string {
        $key = trim($key);
        return strlen($key) === 64 && ctype_xdigit($key) ? (string)hex2bin($key) : hash('sha256', $key, true);
    }

    /**
     * Encrypts a password for storage (AES-256-GCM, authenticated: a modified
     * password cannot be decrypted)
     */
    public static function encryptPassword($password) {
        if (empty($password)) {
            return '';
        }
        $iv = random_bytes(self::GCM_IV);
        $tag = '';
        $encrypted = openssl_encrypt($password, 'aes-256-gcm', self::aeadKey(self::getEncryptionKey(true)), OPENSSL_RAW_DATA, $iv, $tag, '', self::GCM_TAG);
        return self::GCM . base64_encode($iv . $tag . $encrypted);
    }

    /**
     * Decrypts a stored password. Passwords of earlier versions stay readable:
     * AES-256-CBC (Base64 of IV, "::", text) and unencrypted ones.
     */
    private function decryptPassword($encryptedPassword) {
        if (empty($encryptedPassword)) {
            return '';
        }

        if (str_starts_with($encryptedPassword, self::GCM)) {
            $data = base64_decode(substr($encryptedPassword, strlen(self::GCM)), true);
            $decrypted = $data === false || strlen($data) <= self::GCM_IV + self::GCM_TAG ? false : openssl_decrypt(
                substr($data, self::GCM_IV + self::GCM_TAG), 'aes-256-gcm', self::aeadKey(self::getEncryptionKey(false)),
                OPENSSL_RAW_DATA, substr($data, 0, self::GCM_IV), substr($data, self::GCM_IV, self::GCM_TAG)
            );
        } else {
            // Layout: IV (raw bytes, fixed length), "::", encrypted text. The IV
            // may itself contain "::", so split by length instead of separator.
            $data = base64_decode($encryptedPassword, true);
            if ($data === false || strlen($data) <= self::IV_LENGTH + 2 || substr($data, self::IV_LENGTH, 2) !== '::') {
                // Stored unencrypted
                return $encryptedPassword;
            }
            $decrypted = openssl_decrypt(substr($data, self::IV_LENGTH + 2), 'AES-256-CBC', self::getEncryptionKey(false), 0, substr($data, 0, self::IV_LENGTH));
        }
        if ($decrypted === false) {
            // Do not send the encrypted text as the password: that would only
            // give a puzzling "authentication failed"
            throw new RuntimeException(t('mail.password_undecryptable'));
        }
        return $decrypted;
    }

    /**
     * Key for the SMTP password: environment variable OWNSHIFT_SMTP_KEY or the
     * file .smtp-key in the main directory (shared hosting). A new key is only
     * created when saving a password ($create), never when reading: otherwise a
     * stored password could silently become unreadable.
     */
    private static function getEncryptionKey(bool $create) {
        if (self::$encryptionKey !== null) {
            return self::$encryptionKey;
        }

        $envKey = getenv('OWNSHIFT_SMTP_KEY');
        if ($envKey !== false && $envKey !== '') {
            return self::$encryptionKey = $envKey;
        }

        $keyFile = __DIR__ . '/../../.smtp-key';
        if (is_readable($keyFile)) {
            return self::$encryptionKey = (string)file_get_contents($keyFile);
        }
        if (!$create) {
            throw new RuntimeException(t('mail.key_missing'));
        }

        $new = bin2hex(random_bytes(32));
        if (file_put_contents($keyFile, $new) === false) {
            throw new RuntimeException(t('mail.key_not_writable'));
        }
        chmod($keyFile, 0600);
        return self::$encryptionKey = $new;
    }

    /**
     * Sends a text mail with the closing line of all mails
     *
     * @param array{0: string, 1: string, 2: string, 3: string}|null $attachment content, file name, encoding, type
     * @return array{success: bool, error?: string}
     */
    private function deliver(string $to, ?string $name, string $subject, string $text, ?array $attachment = null): array {
        // Without a new time budget sending to many recipients would stop at
        // max_execution_time; at hosts without set_time_limit it stays as it was
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::RUNTIME_PER_MAIL);
        }
        try {
            $mail = $this->mailer ??= $this->createMailer();
            $mail->clearAddresses();
            $mail->clearAttachments();
            $mail->addAddress($to, (string)$name);
            $mail->Subject = $subject;
            $mail->Body = rtrim($text) . "\n\n" . t('mail.closing', ['sender' => $this->config['from_name'] ?: $this->getAppName()]);
            if ($attachment) {
                $mail->addStringAttachment(...$attachment);
            }
            $mail->send();
            return ['success' => true];
        } catch (Exception $e) {
            // Even the setup can fail (e.g. invalid sender address)
            return ['success' => false, 'error' => (isset($mail) ? $mail->ErrorInfo : '') ?: $e->getMessage()];
        }
    }

    /**
     * Sends an ICS file to an employee
     */
    public function sendICS($toEmail, $toName, $icsContent, $year, $week) {
        $result = $this->deliver($toEmail, $toName, t('mail.ics_subject', ['week' => $week, 'year' => $year, 'name' => $toName]), $this->getICSEmailBody($toName, $week, $year),
            [$icsContent, "dienstplan_kw{$week}_{$year}_{$toName}.ics", 'base64', 'text/calendar']);
        return $result + ['message' => $result['success'] ? t('mail.ics_sent') : t('mail.ics_failed')];
    }

    public function sendTestEmail($toEmail) {
        $result = $this->deliver($toEmail, null, t('mail.test_subject'), $this->getTestEmailBody());
        return $result + ['message' => $result['success'] ? t('mail.test_sent') : t('mail.test_failed')];
    }

    private function createMailer() {
        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = $this->config['host'];
        // Without a username: server without authentication (e.g. a relay in the local network)
        $mail->SMTPAuth = trim((string)$this->config['username']) !== '';
        $mail->Username = $this->config['username'];
        $mail->Password = $this->config['password']; // already decrypted
        $mail->Port = $this->config['port'];

        if ($this->config['encryption'] === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($this->config['encryption'] === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->setFrom($this->config['from_email'], $this->config['from_name']);

        $mail->CharSet = 'UTF-8';

        // A hanging mail server must not block the request until PHP aborts it
        $mail->Timeout = self::SMTP_TIMEOUT;
        // Timeout only covers connecting; when reading PHPMailer would wait 300 seconds
        $mail->getSMTPInstance()->Timelimit = self::SMTP_TIMEOUT;
        // Several mails of one request over the same connection (see __destruct)
        $mail->SMTPKeepAlive = true;

        return $mail;
    }

    public function __destruct() {
        $this->mailer?->smtpClose();
    }

    private function getICSEmailBody($toName, $week, $year) {
        return t('mail.ics_body', ['name' => $toName, 'week' => $week, 'year' => $year]);
    }

    private function getTestEmailBody() {
        return t('mail.test_body', [
            'host' => $this->config['host'],
            'port' => $this->config['port'],
            'encryption' => $this->config['encryption'],
            'sender' => $this->config['from_email'],
        ]);
    }


    /**
     * Whether sending mail is possible; without an exception, so it can be
     * called before creating an instance
     *
     * @param PDO $db
     * @return bool
     */
    public static function isEmailEnabled($db) {
        return Settings::enabled($db, 'mail', 'enabled');
    }

    /**
     * Sends the invitation mail for a new user
     *
     * @param string $toEmail
     * @param string $toName
     * @param string $username
     * @param string $password temporary password
     * @param string|null $loginUrl optional, determined automatically
     * @return array ['success' => bool, 'error' => string|null]
     */
    public function sendInvitationEmail($toEmail, $toName, $username, $password, $loginUrl = null) {
        if (!$loginUrl) {
            $loginUrl = $this->getLoginUrl();
        }

        $appName = $this->getAppName();

        $subject = t('mail.invitation_subject', ['app' => $appName]);
        $body = $this->buildInvitationEmailBody($toName, $username, $password, $loginUrl, $appName);

        return $this->sendEmail($toEmail, $toName, $subject, $body);
    }

    private function buildInvitationEmailBody($name, $username, $password, $loginUrl, $appName) {
        return t('mail.invitation_body', [
            'name' => $name,
            'app' => $appName,
            'url' => $loginUrl,
            'username' => $username,
            'password' => $password,
        ]);
    }

    private function getLoginUrl() {
        $appUrl = $this->getAppUrl();
        return rtrim($appUrl, '/') . '/login.html';
    }

    /**
     * Configured base URL; otherwise that of the signed-in sender (invitations
     * are only sent by a signed-in admin or planner, whose Host header comes
     * from their browser).
     */
    private function getAppUrl() {
        $url = trim(Settings::get($this->db, 'general', 'app_url'));
        return preg_match('#^https?://#i', $url) ? rtrim($url, '/') : Auth::urlFromRequest();
    }

    private function getAppName() {
        return Settings::get($this->db, 'general', 'app_name') ?: 'OwnShift';
    }

    /**
     * Sends a change notification to an employee
     *
     * @param string $toEmail
     * @param string $toName
     * @param int $year
     * @param int $week calendar week
     * @param array $changes
     * @return array ['success' => bool, 'error' => string|null]
     */
    public function sendChangeNotification($toEmail, $toName, $year, $week, $changes) {
        $result = $this->deliver($toEmail, $toName, t('mail.change_subject', ['week' => $week, 'year' => $year]),
            $this->getChangeNotificationBody($toName, $year, $week, $changes));
        if (!$result['success']) {
            error_log("Sending mail failed: " . $result['error']);
        }
        return $result;
    }

    private function getChangeNotificationBody($name, $year, $week, $changes) {
        $body = t('mail.change_intro', ['name' => $name, 'week' => $week, 'year' => $year]) . "\n\n";

        $leadLabel = lead_label($this->db);
        foreach ($changes as $change) {
            $date = date('d.m.Y', strtotime($change['date']));
            $shiftName = $change['shift_name'] ?? t('mail.change_shift_fallback');

            $new = json_decode((string)($change['new_value'] ?? ''), true) ?: [];
            $times = isset($new['start_time']) ? ' ' . t('mail.change_new_times', ['start' => substr($new['start_time'], 0, 5), 'end' => substr($new['end_time'], 0, 5)]) : '';
            $params = ['shift' => $shiftName, 'date' => $date, 'role' => $leadLabel, 'times' => $times];
            $body .= '  ' . match ($change['change_type']) {
                'assignment_add' => t('mail.change_assignment_add', $params),
                'assignment_remove' => t('mail.change_assignment_remove', $params),
                'assignment_change' => t('mail.change_assignment_change', $params),
                'lead_add' => t('mail.change_lead_add', $params),
                'lead_remove' => t('mail.change_lead_remove', $params),
                default => t('mail.change_other', $params),
            } . "\n";
        }

        $body .= "\n";
        $body .= t('mail.change_outro');

        return $body;
    }

    /**
     * Sends a plain text mail
     *
     * @param string $toEmail
     * @param string $toName
     * @param string $subject
     * @param string $body plain text
     * @return array ['success' => bool, 'error' => string|null]
     */
    public function sendEmail($toEmail, $toName, $subject, $body) {
        return $this->deliver($toEmail, $toName, $subject, $body);
    }
}
