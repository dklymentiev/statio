<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * RFC 6238 Time-based One-Time Password.
 *
 * Pure PHP, no external dependency. 160-bit secrets (20 random bytes,
 * 32-char base32), SHA-1 HMAC, 30-second step, 6-digit output -- the
 * defaults every authenticator app expects.
 *
 * Replay protection: verify() returns the counter value that matched so
 * callers can store it and reject any code whose counter is <= last_used.
 * Without this a captured code could be reused within the +/- 1 step
 * tolerance window.
 */
final class Totp
{
    private const PERIOD  = 30;
    private const DIGITS  = 6;
    private const WINDOW  = 1; // accept current +/- WINDOW steps

    /** Generate a fresh 20-byte (160-bit) secret, base32-encoded. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /**
     * Verify a user-entered code against the secret.
     * @param int $lastUsedCounter last successful counter seen for this user;
     *                             pass 0 on first use.
     * @return int|null counter value that matched (> $lastUsedCounter), or null.
     */
    public static function verify(string $secret, string $code, int $lastUsedCounter = 0): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!is_string($code) || !preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = (int) floor(time() / self::PERIOD);
        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            $counter = $now + $offset;
            if ($counter <= $lastUsedCounter) {
                continue; // replay protection
            }
            if (hash_equals(self::computeCode($secret, $counter), $code)) {
                return $counter;
            }
        }
        return null;
    }

    /**
     * otpauth:// URL for authenticator enrollment (scannable QR payload).
     * Apps also accept the raw secret pasted manually.
     */
    public static function otpauthUrl(string $secret, string $accountEmail, string $issuer = 'Statio'): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($accountEmail);
        $qs = http_build_query([
            'secret'    => $secret,
            'issuer'    => $issuer,
            'algorithm' => 'SHA1',
            'digits'    => self::DIGITS,
            'period'    => self::PERIOD,
        ]);
        return "otpauth://totp/{$label}?{$qs}";
    }

    /**
     * Generate N one-time recovery codes (plaintext). Caller must hash
     * before storing; display to user exactly once.
     * Format: 4 groups of 4 base32 chars, e.g. "A4G2-XQK7-M3P9-NB1C".
     */
    public static function generateRecoveryCodes(int $count = 10): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = random_bytes(10);
            $b32 = self::base32Encode($raw);
            // take first 16 chars, split into 4-char groups
            $trim = substr($b32, 0, 16);
            $codes[] = implode('-', str_split($trim, 4));
        }
        return $codes;
    }

    public static function hashRecoveryCode(string $code): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }

    private static function computeCode(string $secret, int $counter): string
    {
        $key = self::base32Decode($secret);
        $bin = pack('J', $counter); // 64-bit big-endian counter
        $hmac = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hmac[19]) & 0x0f;
        $truncated = ((ord($hmac[$offset]) & 0x7f) << 24)
                   | ((ord($hmac[$offset + 1]) & 0xff) << 16)
                   | ((ord($hmac[$offset + 2]) & 0xff) << 8)
                   |  (ord($hmac[$offset + 3]) & 0xff);
        return str_pad((string) ($truncated % 1_000_000), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private const B32_ALPHA = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private static function base32Encode(string $bytes): string
    {
        $bits = '';
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        // pad to multiple of 5
        if (strlen($bits) % 5 !== 0) {
            $bits = str_pad($bits, strlen($bits) + (5 - strlen($bits) % 5), '0');
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32_ALPHA[bindec($chunk)];
        }
        return $out;
    }

    private static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim($encoded, '='));
        $bits = '';
        for ($i = 0, $n = strlen($encoded); $i < $n; $i++) {
            $v = strpos(self::B32_ALPHA, $encoded[$i]);
            if ($v === false) {
                throw new \InvalidArgumentException('bad base32 char');
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $out;
    }
}
