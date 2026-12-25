<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Per-site team invitations.
 *
 * Invariants:
 *   - Plaintext tokens are never stored. The column `token_hash` holds a
 *     hex-encoded SHA-256, consistent with `MagicLinkRepository`.
 *   - `create()` returns both the plaintext token (for the email URL) and the
 *     row id. The plaintext is never persisted; callers that need to resend
 *     an invite must call `resend()` which revokes the old row and creates a
 *     brand-new one with a fresh token (an old one never works again).
 *   - `accept()` is atomic: a single UPDATE with RETURNING that checks
 *     expires_at, accepted_at and revoked_at in one statement. Concurrent
 *     accept attempts lose deterministically; no caller ever sees two
 *     successful accepts for the same invite.
 *   - `findByTokenHash()` returns the row regardless of state (accepted,
 *     revoked, expired) so the service layer can emit a uniform 404 for all
 *     invalid cases (the answer does not tell which).
 */
final class InviteRepository
{
    public function __construct(private readonly PDO $db) {}

    private static function hash(string $plaintextToken): string
    {
        return hash('sha256', $plaintextToken);
    }

    /**
     * Create an invitation. Returns the row id and the plaintext token; the
     * caller (InviteService) is responsible for embedding the token in the
     * email URL and never leaking it to the DB.
     *
     * @return array{id:int, token:string}
     */
    public function create(
        string $siteId,
        string $email,
        string $role,
        int $invitedBy,
        string $plaintextToken,
        int $ttlSeconds,
        ?string $accessUntil = null,
    ): array {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.site_invites (
                site_id, email, role, invited_by, token_hash,
                expires_at, access_until
             ) VALUES (
                :site_id, :email, :role, :invited_by, :token_hash,
                NOW() + (:ttl || \' seconds\')::interval, :until
             )
             RETURNING id'
        );
        $stmt->execute([
            'site_id'    => $siteId,
            'email'      => $email,
            'role'       => $role,
            'invited_by' => $invitedBy,
            'token_hash' => self::hash($plaintextToken),
            'ttl'        => $ttlSeconds,
            'until'      => $accessUntil,
        ]);
        return ['id' => (int) $stmt->fetchColumn(), 'token' => $plaintextToken];
    }

    /**
     * Return the invite row for a given plaintext token, regardless of
     * state. Caller must inspect `accepted_at`, `revoked_at`, and
     * `expires_at` to decide validity. Done this way so the service layer
     * can emit the same error response for all invalid cases.
     *
     * @return array<string,mixed>|null
     */
    public function findByTokenHash(string $tokenHash): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, site_id, email, email_lower, role, access_until, invited_by,
                    expires_at, accepted_at, accepted_by, revoked_at
               FROM statio.site_invites
              WHERE token_hash = :h
              LIMIT 1'
        );
        $stmt->execute(['h' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByPlaintextToken(string $token): ?array
    {
        return $this->findByTokenHash(self::hash($token));
    }

    /**
     * Look up an invite by its internal id, regardless of state. Used by
     * the resend flow to read back site/email/role after revoking the old
     * row. Not exposed to any public HTTP path.
     *
     * @return array<string,mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, site_id, email, email_lower, role, access_until, invited_by,
                    expires_at, accepted_at, revoked_at
               FROM statio.site_invites
              WHERE id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Atomic accept. Succeeds only if the invite is still pending and
     * unexpired. Returns the updated row on success or null if the invite
     * can no longer be accepted for any reason (already accepted, revoked,
     * or expired). Safe under concurrent attempts.
     *
     * @return array<string,mixed>|null
     */
    public function accept(int $inviteId, int $acceptedBy): ?array
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.site_invites
                SET accepted_at = NOW(), accepted_by = :u
              WHERE id = :id
                AND accepted_at IS NULL
                AND revoked_at IS NULL
                AND expires_at > NOW()
             RETURNING id, site_id, email, email_lower, role, access_until, invited_by'
        );
        $stmt->execute(['id' => $inviteId, 'u' => $acceptedBy]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Somebody who no longer runs the site must not come back by a link they sent before. */
    public function revokeAllBy(string $siteId, int $inviterId, int $byUserId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.site_invites SET revoked_at = NOW(), revoked_by = :u
              WHERE site_id = :s AND invited_by = :i AND accepted_at IS NULL AND revoked_at IS NULL'
        );
        $stmt->execute(['s' => $siteId, 'i' => $inviterId, 'u' => $byUserId]);
        return $stmt->rowCount();
    }

    /**
     * Atomic revoke. Returns true if the row was transitioned from pending
     * to revoked; false if it was already accepted, already revoked, or not
     * found.
     */
    public function revoke(string $siteId, int $inviteId, int $byUserId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.site_invites
                SET revoked_at = NOW(), revoked_by = :u
              WHERE id = :id
                AND site_id = :s
                AND accepted_at IS NULL
                AND revoked_at IS NULL
             RETURNING id'
        );
        $stmt->execute(['id' => $inviteId, 's' => $siteId, 'u' => $byUserId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function listPendingForSite(string $siteId): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.id, i.email, i.role, i.access_until, i.created_at, i.expires_at,
                    u.email AS inviter_email
               FROM statio.site_invites i
          LEFT JOIN statio.users u ON u.id = i.invited_by
              WHERE i.site_id = :s
                AND i.accepted_at IS NULL
                AND i.revoked_at IS NULL
                AND i.expires_at > NOW()
           ORDER BY i.created_at DESC"
        );
        $stmt->execute(['s' => $siteId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Count invites created by this user in the last N seconds. Used for
     * the 10-per-hour per-user limit.
     */
    public function countRecentByUser(int $userId, int $seconds): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM statio.site_invites
              WHERE invited_by = :u
                AND created_at > NOW() - (:s || ' seconds')::interval"
        );
        $stmt->execute(['u' => $userId, 's' => $seconds]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Increment and return the instance-wide counter of invites to unknown
     * emails for today (UTC). Used to enforce the global cap that limits
     * how many fresh user accounts the invite flow can create in a day.
     */
    public function incrementUnknownEmailToday(): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO statio.invite_rate_day (day_key, unknown_email_invites)
             VALUES (CURRENT_DATE, 1)
             ON CONFLICT (day_key)
             DO UPDATE SET unknown_email_invites = statio.invite_rate_day.unknown_email_invites + 1
             RETURNING unknown_email_invites"
        );
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Recipient-initiated block. Called from the one-click unsubscribe URL
     * in invite emails. Idempotent.
     */
    public function blockInviter(string $emailLower, int $inviterId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.invite_blocks (email_lower, blocked_inviter_id)
             VALUES (:e, :u)
             ON CONFLICT DO NOTHING'
        );
        $stmt->execute(['e' => $emailLower, 'u' => $inviterId]);
    }

    public function isBlockedByRecipient(string $emailLower, int $inviterId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM statio.invite_blocks
              WHERE email_lower = :e AND blocked_inviter_id = :u
              LIMIT 1'
        );
        $stmt->execute(['e' => $emailLower, 'u' => $inviterId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Purge rows older than $olderThanDays past their expiry. Keeps a
     * 30-day post-expiry window for audit; the audit_events table is the
     * long-term record.
     */
    public function cleanExpired(int $olderThanDays = 30): int
    {
        $stmt = $this->db->prepare(
            "DELETE FROM statio.site_invites
              WHERE expires_at < NOW() - (:d || ' days')::interval
                AND accepted_at IS NULL"
        );
        $stmt->execute(['d' => $olderThanDays]);
        return $stmt->rowCount();
    }
}
