<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Storage for the leads inbox. Idempotency is enforced by a UNIQUE index on
 * (site_id, request_id) — `insertIfNew()` inserts on first call, returns the
 * pre-existing row's id on a replay, never two rows for the same request_id.
 */
final class LeadRepository
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Insert a lead, or — if (site_id, request_id) already exists — return
     * the existing lead_id with $isNew=false. Caller skips notification
     * dispatch when $isNew is false.
     *
     * @param array<string,mixed> $metadata
     * @return array{id:int, is_new:bool}
     */
    public function insertIfNew(
        string $siteId,
        ?int   $sessionId,
        string $requestId,
        ?string $email,
        ?string $phone,
        ?string $name,
        ?string $message,
        string  $source,
        array   $metadata,
        bool    $isSuspect,
        ?string $userAgent,
        ?string $ipTruncated,
    ): array {
        // ON CONFLICT DO NOTHING returns no rows on conflict, so we follow up
        // with a SELECT for the duplicate path. Both calls are cheap (the
        // unique index is a single B-tree lookup either way).
        $stmt = $this->db->prepare(
            'INSERT INTO statio.leads
                (site_id, session_id, request_id, email, phone, name, message,
                 source, metadata, is_suspect, user_agent, ip_truncated)
             VALUES
                (:site, :sid, :req, :email, :phone, :name, :msg,
                 :source, :meta, :suspect, :ua, :ip)
             ON CONFLICT (site_id, request_id) DO NOTHING
             RETURNING id'
        );
        $stmt->execute([
            'site'    => $siteId,
            'sid'     => $sessionId,
            'req'     => $requestId,
            'email'   => $email,
            'phone'   => $phone,
            'name'    => $name,
            'msg'     => $message,
            'source'  => $source,
            'meta'    => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'suspect' => $isSuspect ? 1 : 0,
            'ua'      => $userAgent,
            'ip'      => $ipTruncated,
        ]);
        $newId = $stmt->fetchColumn();
        if ($newId !== false) {
            return ['id' => (int) $newId, 'is_new' => true];
        }

        // Duplicate request_id — return the existing row.
        $sel = $this->db->prepare(
            'SELECT id FROM statio.leads
              WHERE site_id = :site AND request_id = :req LIMIT 1'
        );
        $sel->execute(['site' => $siteId, 'req' => $requestId]);
        return ['id' => (int) $sel->fetchColumn(), 'is_new' => false];
    }

    /**
     * External-source variant: idempotent on (site_id, external_source, external_id)
     * instead of (site_id, request_id). request_id is still required by the
     * NOT NULL schema, so the caller passes a fresh UUID — it just isn't the
     * idempotency surface for this path.
     *
     * Returns the existing lead_id with $isNew=false when (site_id,
     * external_source, external_id) is already present. Caller skips
     * notifications on replay.
     *
     * @param array<string,mixed> $metadata
     * @return array{id:int, is_new:bool}
     */
    public function insertExternalIfNew(
        string  $siteId,
        ?int    $sessionId,
        string  $requestId,
        ?string $email,
        ?string $phone,
        ?string $name,
        ?string $message,
        string  $source,
        array   $metadata,
        bool    $isSuspect,
        ?string $userAgent,
        ?string $ipTruncated,
        string  $externalSource,
        string  $externalId,
    ): array {
        // Pre-check the external uniqueness so we can short-circuit and
        // return the original row without burning a request_id slot.
        $existing = $this->db->prepare(
            'SELECT id FROM statio.leads
              WHERE site_id = :site
                AND external_source = :esrc
                AND external_id = :eid
              LIMIT 1'
        );
        $existing->execute(['site' => $siteId, 'esrc' => $externalSource, 'eid' => $externalId]);
        $foundId = $existing->fetchColumn();
        if ($foundId !== false) {
            return ['id' => (int) $foundId, 'is_new' => false];
        }

        // The unique index on (site_id, external_source, external_id) is partial
        // (WHERE external_id IS NOT NULL); ON CONFLICT must repeat that predicate
        // verbatim or PostgreSQL refuses with "no unique or exclusion constraint
        // matching the ON CONFLICT specification" — see migration 010.
        $stmt = $this->db->prepare(
            'INSERT INTO statio.leads
                (site_id, session_id, request_id, email, phone, name, message,
                 source, metadata, is_suspect, user_agent, ip_truncated,
                 external_source, external_id)
             VALUES
                (:site, :sid, :req, :email, :phone, :name, :msg,
                 :source, :meta, :suspect, :ua, :ip, :esrc, :eid)
             ON CONFLICT (site_id, external_source, external_id) WHERE external_id IS NOT NULL DO NOTHING
             RETURNING id'
        );
        $stmt->execute([
            'site'    => $siteId,
            'sid'     => $sessionId,
            'req'     => $requestId,
            'email'   => $email,
            'phone'   => $phone,
            'name'    => $name,
            'msg'     => $message,
            'source'  => $source,
            'meta'    => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'suspect' => $isSuspect ? 1 : 0,
            'ua'      => $userAgent,
            'ip'      => $ipTruncated,
            'esrc'    => $externalSource,
            'eid'     => $externalId,
        ]);
        $newId = $stmt->fetchColumn();
        if ($newId !== false) {
            return ['id' => (int) $newId, 'is_new' => true];
        }

        // Race lost — another concurrent insert won; fetch the winner.
        $sel = $this->db->prepare(
            'SELECT id FROM statio.leads
              WHERE site_id = :site AND external_source = :esrc AND external_id = :eid
              LIMIT 1'
        );
        $sel->execute(['site' => $siteId, 'esrc' => $externalSource, 'eid' => $externalId]);
        return ['id' => (int) $sel->fetchColumn(), 'is_new' => false];
    }

    public function markNotified(int $leadId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.leads SET notified_at = NOW() WHERE id = :id'
        );
        $stmt->execute(['id' => $leadId]);
    }

    /**
     * Look up a lead by id. Used by notification channels and the dashboard
     * detail view.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $leadId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM statio.leads WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $leadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
