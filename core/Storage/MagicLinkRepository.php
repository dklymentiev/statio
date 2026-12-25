<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Magic-link tokens are never stored in plaintext. We SHA-256 them on the
 * write path (`create`) and again on the read path (`consume`) before the
 * SELECT/UPDATE. A database dump or SQL injection yields only hashes.
 *
 * The `token` column keeps its name to avoid a schema rename; it holds a
 * hex-encoded hash, so old rows (if any) will fail to validate and expire
 * naturally at 15 minutes TTL.
 */
final class MagicLinkRepository
{
    public function __construct(private readonly PDO $db) {}

    public function create(string $token, string $email, int $ttlSeconds, ?string $ipBucket = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.magic_links (token, email, expires_at, ip_bucket)
             VALUES (:t, :e, NOW() + (:ttl || \' seconds\')::interval, :ip)'
        );
        $stmt->execute([
            't'   => self::hash($token),
            'e'   => strtolower(trim($email)),
            'ttl' => $ttlSeconds,
            'ip'  => $ipBucket,
        ]);
    }

    /**
     * Consume the token if valid. Returns the email on success, null otherwise.
     * A consumed token cannot be reused.
     */
    public function consume(string $token): ?string
    {
        $hash = self::hash($token);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT email FROM statio.magic_links
                  WHERE token = :t AND used_at IS NULL AND expires_at > NOW()
                  FOR UPDATE'
            );
            $stmt->execute(['t' => $hash]);
            $email = $stmt->fetchColumn();
            if (!$email) {
                $this->db->rollBack();
                return null;
            }

            $upd = $this->db->prepare('UPDATE statio.magic_links SET used_at = NOW() WHERE token = :t');
            $upd->execute(['t' => $hash]);

            $this->db->commit();
            return (string) $email;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Count magic links created for this email in the last $seconds. */
    public function countRecent(string $email, int $seconds, ?string $ipBucket = null): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM statio.magic_links
              WHERE email = :e AND expires_at > NOW() - (:ttl || ' seconds')::interval
                AND (CAST(:ip AS inet) IS NULL OR ip_bucket = CAST(:ip AS inet))"
        );
        $stmt->execute(['e' => strtolower(trim($email)), 'ttl' => $seconds, 'ip' => $ipBucket]);
        return (int) $stmt->fetchColumn();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
