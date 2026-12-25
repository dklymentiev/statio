<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;
use Statio\Domain\SecretBox;
use Statio\Domain\Totp;

/**
 * Persistence for TOTP enrollment, recovery codes, and pending-2FA partial
 * sessions. Pending tokens are hashed the same way full sessions are
 * (SHA-256) so a DB dump doesn't hand out live tokens.
 *
 * The TOTP secret itself is stored encrypted at rest via SecretBox (AES-GCM
 * with a key derived from APP_KEY). The legacy plaintext column secret_base32
 * was dropped by migration 012; only secret_encrypted is read or written.
 */
final class TotpRepository
{
    public function __construct(
        private readonly PDO $db,
        private readonly SecretBox $secrets,
    ) {}

    /* -------- enrollment ---------------------------------------------- */

    /**
     * Returns the user_totp row with `secret_base32` synthesised from the
     * decrypted envelope, so callers can keep treating that array key as the
     * plaintext seed without knowing it lives encrypted on disk.
     */
    public function findByUser(int $userId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM statio.user_totp WHERE user_id = :u');
        $s->execute(['u' => $userId]);
        $row = $s->fetch();
        if ($row === false) return null;
        $row['secret_base32'] = $this->secrets->decrypt((string) $row['secret_encrypted']);
        return $row;
    }

    public function enroll(int $userId, string $secretBase32): void
    {
        $envelope = $this->secrets->encrypt($secretBase32);
        $s = $this->db->prepare(
            'INSERT INTO statio.user_totp (user_id, secret_encrypted)
             VALUES (:u, :e)
             ON CONFLICT (user_id) DO UPDATE SET
                 secret_encrypted  = EXCLUDED.secret_encrypted,
                 enrolled_at       = NOW(),
                 last_used_counter = 0'
        );
        $s->execute(['u' => $userId, 'e' => $envelope]);
    }

    public function disable(int $userId): void
    {
        $this->db->prepare('DELETE FROM statio.user_totp WHERE user_id = :u')
                 ->execute(['u' => $userId]);
        $this->db->prepare('DELETE FROM statio.user_recovery_codes WHERE user_id = :u')
                 ->execute(['u' => $userId]);
    }

    public function updateLastUsedCounter(int $userId, int $counter): void
    {
        $s = $this->db->prepare(
            'UPDATE statio.user_totp SET last_used_counter = :c WHERE user_id = :u'
        );
        $s->execute(['u' => $userId, 'c' => $counter]);
    }

    /* -------- recovery codes ------------------------------------------ */

    public function replaceRecoveryCodes(int $userId, array $plaintextCodes): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM statio.user_recovery_codes WHERE user_id = :u')
                     ->execute(['u' => $userId]);
            $ins = $this->db->prepare(
                'INSERT INTO statio.user_recovery_codes (user_id, code_hash)
                 VALUES (:u, :h)'
            );
            foreach ($plaintextCodes as $code) {
                $ins->execute(['u' => $userId, 'h' => Totp::hashRecoveryCode($code)]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Look up an unused recovery code by its hash and mark it consumed
     * atomically. Returns true if a code was burned.
     */
    public function consumeRecoveryCode(int $userId, string $plaintextCode): bool
    {
        $hash = Totp::hashRecoveryCode($plaintextCode);
        $s = $this->db->prepare(
            'UPDATE statio.user_recovery_codes
                SET used_at = NOW()
              WHERE user_id = :u AND code_hash = :h AND used_at IS NULL
              RETURNING id'
        );
        $s->execute(['u' => $userId, 'h' => $hash]);
        return $s->fetch() !== false;
    }

    public function unusedRecoveryCodeCount(int $userId): int
    {
        $s = $this->db->prepare(
            'SELECT COUNT(*) FROM statio.user_recovery_codes
              WHERE user_id = :u AND used_at IS NULL'
        );
        $s->execute(['u' => $userId]);
        return (int) $s->fetchColumn();
    }

    /* -------- pending 2FA --------------------------------------------- */

    public function createPending(string $token, int $userId, int $ttlSeconds, ?string $userAgent, ?string $ip): void
    {
        $s = $this->db->prepare(
            "INSERT INTO statio.auth_pending_2fa (token, user_id, user_agent, ip, expires_at)
             VALUES (:t, :u, :ua, :ip, NOW() + make_interval(secs => :ttl))"
        );
        $s->execute([
            't'   => self::hash($token),
            'u'   => $userId,
            'ua'  => $userAgent,
            'ip'  => (new \Statio\Domain\IpMasker())->maskIp($ip ?? ''),
            'ttl' => $ttlSeconds,
        ]);
    }

    public function findPending(string $token): ?array
    {
        $s = $this->db->prepare(
            'SELECT user_id, user_agent, ip
               FROM statio.auth_pending_2fa
              WHERE token = :t AND expires_at > NOW()'
        );
        $s->execute(['t' => self::hash($token)]);
        $row = $s->fetch();
        return $row ?: null;
    }

    public function consumePending(string $token): void
    {
        $this->db->prepare('DELETE FROM statio.auth_pending_2fa WHERE token = :t')
                 ->execute(['t' => self::hash($token)]);
    }

    public function cleanExpiredPending(): int
    {
        return (int) $this->db->exec(
            'DELETE FROM statio.auth_pending_2fa WHERE expires_at <= NOW()'
        );
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
