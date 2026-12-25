<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class VisitorRepository
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Upsert by (site_id, visitor_token). Returns visitor id.
     */
    public function upsert(string $siteId, string $visitorToken): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.visitors (site_id, visitor_token)
             VALUES (:site_id, :token)
             ON CONFLICT (site_id, visitor_token)
             DO UPDATE SET last_seen_at = NOW()
             RETURNING id'
        );
        $stmt->execute(['site_id' => $siteId, 'token' => $visitorToken]);
        return (int) $stmt->fetchColumn();
    }

    public function incrementPageview(int $visitorId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.visitors
                SET total_pageviews = total_pageviews + 1,
                    last_seen_at    = NOW()
              WHERE id = :id'
        );
        $stmt->execute(['id' => $visitorId]);
    }
}
