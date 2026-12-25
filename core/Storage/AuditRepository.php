<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Append-only log of security-relevant actions: invite sent/accepted/revoked,
 * member role changed, impersonation, etc. Read by the super-admin overview
 * page only. Kept for 2 years per retention policy, then purged.
 */
final class AuditRepository
{
    public function __construct(private readonly PDO $db) {}

    public function log(
        ?int $actorId,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        ?array $metadata = null,
        ?string $ipBucket = null,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.audit_events
                (actor_id, action, target_type, target_id, metadata, ip_bucket)
             VALUES (:a, :act, :tt, :ti, :m, :ip)'
        );
        $stmt->execute([
            'a'   => $actorId,
            'act' => $action,
            'tt'  => $targetType,
            'ti'  => $targetId,
            'm'   => $metadata !== null ? json_encode($metadata) : null,
            'ip'  => $ipBucket,
        ]);
    }

    /** For what anybody can cause without signing in: one row a minute for each network, however many requests come. */
    public function logRefusal(string $action, string $siteId, array $metadata, ?string $ipBucket): void
    {
        $seen = $this->db->prepare(
            "SELECT 1 FROM statio.audit_events
              WHERE created_at > NOW() - INTERVAL '1 minute' AND action = :a AND target_id = :s
                AND ip_bucket IS NOT DISTINCT FROM CAST(:ip AS inet) LIMIT 1"
        );
        $seen->execute(['a' => $action, 's' => $siteId, 'ip' => $ipBucket]);
        if ($seen->fetchColumn() === false) $this->log(null, $action, 'site', $siteId, $metadata, $ipBucket);
    }

}
