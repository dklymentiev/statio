<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Deduplication cache for server-ingest requests, keyed by (site_id,
 * SHA-256 of the raw request body). An attacker who captures a valid
 * request can replay the exact same bytes up to 100/min within the
 * timestamp window; this cache blocks that.
 *
 * TTL should be at least 2x the timestamp acceptance window so a late
 * replay right at the window edge is still caught. Rows expire via the
 * cron cleanup, not at read time -- a collision lookup stays O(1).
 */
final class IngestReplayCache
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Record a body-hash for this site. Returns true if the row was
     * freshly inserted (not a replay), false if we already had it.
     *
     * Atomic: PRIMARY KEY conflict means someone else recorded the same
     * body within the TTL, so the caller treats that as a replay.
     */
    public function recordOrReject(string $siteId, string $bodySha256, int $ttlSeconds): bool
    {
        $stmt = $this->db->prepare(
            "INSERT INTO statio.ingest_replay_cache (site_id, body_sha256, expires_at)
             VALUES (:s, :h, NOW() + (:ttl || ' seconds')::interval)
             ON CONFLICT (site_id, body_sha256) DO NOTHING
             RETURNING body_sha256"
        );
        $stmt->execute(['s' => $siteId, 'h' => $bodySha256, 'ttl' => $ttlSeconds]);
        return $stmt->fetchColumn() !== false;
    }

    /** Cron: drop rows whose TTL has passed. */
    public function cleanExpired(): int
    {
        $stmt = $this->db->prepare(
            'DELETE FROM statio.ingest_replay_cache WHERE expires_at < NOW()'
        );
        $stmt->execute();
        return $stmt->rowCount();
    }
}
