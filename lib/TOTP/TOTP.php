<?php
/**
 * TOTP - Time-based One-Time Password Implementation
 *
 * Implements RFC 6238 (TOTP) and RFC 4226 (HOTP)
 * Compatible with Google Authenticator, Microsoft Authenticator, Authy, etc.
 *
 * No external dependencies - uses only PHP's built-in openssl functions.
 */

class TOTP {
    private $issuer;
    private $digits;
    private $period;
    private $algorithm;

    // Base32 alphabet for encoding/decoding secrets
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * Constructor
     *
     * @param string $issuer Name shown in authenticator app (e.g., "OwnShift")
     * @param int $digits Number of digits in the code (default: 6)
     * @param int $period Time period in seconds (default: 30)
     * @param string $algorithm Hash algorithm (default: sha1)
     */
    public function __construct($issuer = 'OwnShift', $digits = 6, $period = 30, $algorithm = 'sha1') {
        $this->issuer = $issuer;
        $this->digits = $digits;
        $this->period = $period;
        $this->algorithm = $algorithm;
    }

    /**
     * Generate a new random secret (Base32 encoded)
     *
     * @param int $bits Number of bits for the secret (default: 160 = 20 bytes = 32 base32 chars)
     * @return string Base32-encoded secret
     */
    public function createSecret($bits = 160) {
        $bytes = ceil($bits / 8);
        $randomBytes = random_bytes($bytes);
        return $this->base32Encode($randomBytes);
    }

    /**
     * Get current TOTP code for a secret
     *
     * @param string $secret Base32-encoded secret
     * @param int|null $timestamp Unix timestamp (default: current time)
     * @return string TOTP code (zero-padded)
     */
    public function getCode($secret, $timestamp = null) {
        if ($timestamp === null) {
            $timestamp = time();
        }

        // Calculate time counter
        $counter = floor($timestamp / $this->period);

        // Convert counter to 8-byte binary (big-endian)
        $counterBytes = pack('J', $counter);

        // Decode the secret from Base32
        $secretBytes = $this->base32Decode($secret);

        // Calculate HMAC
        $hash = hash_hmac($this->algorithm, $counterBytes, $secretBytes, true);

        // Dynamic truncation (RFC 4226)
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary =
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF);

        // Calculate code
        $code = $binary % pow(10, $this->digits);

        // Zero-pad to required length
        return str_pad($code, $this->digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a TOTP code
     *
     * @param string $secret Base32-encoded secret
     * @param string $code Code to verify
     * @param int $discrepancy Number of periods to check before/after current time (default: 1)
     * @param int|null $timestamp Unix timestamp (default: current time)
     * @return bool True if code is valid
     */
    public function verifyCode($secret, $code, $discrepancy = 1, $timestamp = null) {
        return $this->findTimeStep($secret, $code, $discrepancy, $timestamp) !== null;
    }

    /**
     * Time step (counter) a valid code belongs to, or null if the code is invalid.
     * Callers use it to reject a code that was already used.
     *
     * @param string $secret Base32-encoded secret
     * @param string $code Code to verify
     * @param int $discrepancy Number of periods to check before/after current time (default: 1)
     * @param int|null $timestamp Unix timestamp (default: current time)
     */
    public function findTimeStep($secret, $code, $discrepancy = 1, $timestamp = null): ?int {
        if ($timestamp === null) {
            $timestamp = time();
        }

        // Normalize code (remove spaces, ensure string)
        $code = preg_replace('/\s+/', '', (string)$code);

        // Check length
        if (strlen($code) !== $this->digits) {
            return null;
        }

        // Check codes within the discrepancy window
        for ($i = -$discrepancy; $i <= $discrepancy; $i++) {
            $checkTime = $timestamp + ($i * $this->period);
            if (hash_equals($this->getCode($secret, $checkTime), $code)) {
                return (int)floor($checkTime / $this->period);
            }
        }

        return null;
    }

    /**
     * Get the provisioning URI for QR code generation
     *
     * @param string $secret Base32-encoded secret
     * @param string $label Account label (e.g., username or email)
     * @return string otpauth:// URI
     */
    public function getProvisioningUri($secret, $label) {
        $params = [
            'secret' => $secret,
            'issuer' => $this->issuer,
            'algorithm' => strtoupper($this->algorithm),
            'digits' => $this->digits,
            'period' => $this->period
        ];

        // URL encode the label and issuer
        $encodedLabel = rawurlencode($label);
        $encodedIssuer = rawurlencode($this->issuer);

        // Build URI
        $uri = "otpauth://totp/{$encodedIssuer}:{$encodedLabel}?" . http_build_query($params);

        return $uri;
    }

    /**
     * Base32 encode binary data
     *
     * @param string $data Binary data
     * @return string Base32-encoded string
     */
    private function base32Encode($data) {
        $binary = '';
        foreach (str_split($data) as $char) {
            $binary .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        // Pad to multiple of 5
        $padLength = (5 - strlen($binary) % 5) % 5;
        $binary .= str_repeat('0', $padLength);

        $encoded = '';
        for ($i = 0; $i < strlen($binary); $i += 5) {
            $chunk = substr($binary, $i, 5);
            $index = bindec($chunk);
            $encoded .= self::BASE32_ALPHABET[$index];
        }

        return $encoded;
    }

    /**
     * Base32 decode to binary data
     *
     * @param string $data Base32-encoded string
     * @return string Binary data
     */
    private function base32Decode($data) {
        // Convert to uppercase and remove padding
        $data = strtoupper(rtrim($data, '='));

        $binary = '';
        foreach (str_split($data) as $char) {
            $index = strpos(self::BASE32_ALPHABET, $char);
            if ($index === false) {
                continue; // Skip invalid characters
            }
            $binary .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        // Convert to bytes
        $decoded = '';
        for ($i = 0; $i + 8 <= strlen($binary); $i += 8) {
            $byte = substr($binary, $i, 8);
            $decoded .= chr(bindec($byte));
        }

        return $decoded;
    }
}
