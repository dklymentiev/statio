<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Session tokens are hashed (SHA-256, hex) before storage — same approach as
 * MagicLinkRepository. The cookie carries the plaintext random token; the
 * DB only sees the hash. A DB compromise cannot resurrect live sessions.
 *
 * Active sessions from before this change (if any) will simply fail lookup
 * and the user re-authenticates -- acceptable one-time cost.
 */
final class AuthSessionRepository
{
    public function __construct(private readonly PDO $db) {}

    public function create(string $token, int $userId, int $ttlSeconds, ?string $userAgent, ?string $ip): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO statio.auth_sessions (token, user_id, expires_at, user_agent, ip)
             VALUES (:t, :u, NOW() + (:ttl || ' seconds')::interval, :ua, :ip)"
        );
        $stmt->execute([
            't'   => self::hash($token),
            'u'   => $userId,
            'ttl' => $ttlSeconds,
            'ua'  => $userAgent,
            'ip'  => (new \Statio\Domain\IpMasker())->maskIp($ip ?? ''),
        ]);
    }

    /**
     * Resolve a cookie token to a user. Returns user row or null.
     * Also sliding-renews last activity implicitly via expires_at check.
     */
    public function findUserByToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.* FROM statio.users u
               JOIN statio.auth_sessions s ON s.user_id = u.id
              WHERE s.token = :t AND s.expires_at > NOW()'
        );
        $stmt->execute(['t' => self::hash($token)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function delete(string $token): void
    {
        $stmt = $this->db->prepare('DELETE FROM statio.auth_sessions WHERE token = :t');
        $stmt->execute(['t' => self::hash($token)]);
    }

    public function cleanExpired(): int
    {
        return (int) $this->db->exec('DELETE FROM statio.auth_sessions WHERE expires_at <= NOW()');
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
