<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Tiny per-IP-per-minute counter. Used by BotScorer to add "high rate" points
 * and by RateLimitMiddleware to hard-block runaway abusers.
 */
final class RateLimitRepository
{
    public function __construct(private readonly PDO $db) {}

    public function increment(string $ipBucket): int
    {
        // Current minute, truncated
        $stmt = $this->db->prepare(
            "INSERT INTO statio.rate_limits (ip_bucket, minute_key, requests)
             VALUES (:ip, date_trunc('minute', NOW()), 1)
             ON CONFLICT (ip_bucket, minute_key)
             DO UPDATE SET requests = statio.rate_limits.requests + 1
             RETURNING requests"
        );
        $stmt->execute(['ip' => $ipBucket]);
        return (int) $stmt->fetchColumn();
    }

    public function cleanOlderThan(int $minutes = 10): int
    {
        $stmt = $this->db->prepare(
            "DELETE FROM statio.rate_limits
              WHERE minute_key < NOW() - (:m || ' minutes')::interval"
        );
        $stmt->execute(['m' => $minutes]);
        return $stmt->rowCount();
    }

    /**
     * Per-IP counter for /login POSTs. Separate from the collect-path rate
     * limit because the two share an inet column but track different events
     * and have different thresholds; combining them would let a chatty site
     * lock itself out of the admin UI.
     */
    public function incrementLogin(string $ipBucket): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO statio.login_attempts (ip_bucket, minute_key, requests)
             VALUES (:ip, date_trunc('minute', NOW()), 1)
             ON CONFLICT (ip_bucket, minute_key)
             DO UPDATE SET requests = statio.login_attempts.requests + 1
             RETURNING requests"
        );
        $stmt->execute(['ip' => $ipBucket]);
        return (int) $stmt->fetchColumn();
    }
}
