<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Authenticated encryption for secrets persisted at rest (TOTP seeds, per-site
 * api_secret bytes used for inbound HMAC verification, etc.).
 *
 * Algorithm: AES-256-GCM. Per-encryption nonce is fresh random_bytes(12); the
 * 16-byte GCM auth tag is appended. The data-encryption key is HKDF-SHA256
 * derived from APP_KEY with a domain-separation label, so this class never
 * touches APP_KEY directly during encrypt/decrypt -- a future rotation that
 * keeps APP_KEY but changes the label would invalidate every envelope without
 * decrypting first, which is exactly what we want for a kill-switch.
 *
 * Envelope format (binary, then base64): version(1) || nonce(12) || ct || tag(16)
 *
 * The version byte is reserved: today we only emit 0x01. A future scheme
 * change (different KDF info, different cipher) bumps this byte and decrypt
 * fails fast on any envelope it doesn't recognise -- callers can then run a
 * one-shot reencryption pass instead of silently producing garbage.
 *
 * **Operational note:** losing APP_KEY makes every envelope unrecoverable.
 * The DB still has the rows, but the plaintext is gone. Document this in
 * SECURITY.md and in the .env.example comment around APP_KEY.
 */
final class SecretBox
{
    private const VERSION   = 0x01;
    private const NONCE_LEN = 12;
    private const TAG_LEN   = 16;
    private const KDF_INFO  = 'statio.secretbox.v1';

    /** Derived 32-byte AES key. Held in memory only; never persisted. */
    private readonly string $key;

    /**
     * @param string $appKey Raw APP_KEY (>= 32 bytes; Config::appKey() enforces this).
     */
    public function __construct(string $appKey)
    {
        if (strlen($appKey) < 32) {
            throw new \InvalidArgumentException('SecretBox requires APP_KEY >= 32 bytes');
        }
        // HKDF with empty salt is fine when the input keying material already
        // has high entropy (APP_KEY is required to be >= 32 bytes of random
        // hex). The info label is the domain-separation tag.
        $derived = hash_hkdf('sha256', $appKey, 32, self::KDF_INFO);
        if ($derived === false || strlen($derived) !== 32) {
            throw new \RuntimeException('SecretBox key derivation failed');
        }
        $this->key = $derived;
    }

    /**
     * Returns base64-encoded envelope. Safe to store in a text column.
     */
    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_LEN);
        $tag   = '';
        $ct = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::TAG_LEN,
        );
        if ($ct === false || strlen($tag) !== self::TAG_LEN) {
            throw new \RuntimeException('SecretBox encrypt failed');
        }
        return base64_encode(chr(self::VERSION) . $nonce . $ct . $tag);
    }

    /**
     * Returns the original plaintext. Throws on tamper, wrong key, malformed
     * envelope, or unrecognised version byte. Callers should treat any
     * exception as "secret unavailable" and fail closed.
     */
    public function decrypt(string $envelope): string
    {
        $bin = base64_decode($envelope, true);
        if ($bin === false) {
            throw new \RuntimeException('SecretBox: not valid base64');
        }
        if (strlen($bin) < 1 + self::NONCE_LEN + self::TAG_LEN) {
            throw new \RuntimeException('SecretBox: envelope too short');
        }
        if (ord($bin[0]) !== self::VERSION) {
            throw new \RuntimeException('SecretBox: unknown envelope version');
        }
        $nonce = substr($bin, 1, self::NONCE_LEN);
        $tag   = substr($bin, -self::TAG_LEN);
        $ct    = substr($bin, 1 + self::NONCE_LEN, -self::TAG_LEN);

        $pt = openssl_decrypt(
            $ct,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
        );
        if ($pt === false) {
            throw new \RuntimeException('SecretBox: decrypt failed (tamper or wrong key)');
        }
        return $pt;
    }
}
