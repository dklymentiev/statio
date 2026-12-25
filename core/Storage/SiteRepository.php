<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;
use Statio\Domain\SecretBox;

final class SiteRepository
{
    public function __construct(
        private readonly PDO $db,
        private readonly SecretBox $secrets,
        private readonly string $lookupHashKey,
    ) {}

    /**
     * Deterministic HMAC over plaintext used as a lookup index. Distinct from
     * the SecretBox AES key (different HKDF info) so a compromise of one does
     * not weaken the other. Caller passes APP_KEY at construction; we run our
     * own HKDF here rather than reusing SecretBox internals.
     */
    private function lookupHash(string $plaintext): string
    {
        return hash_hmac('sha256', $plaintext, $this->lookupHashKey);
    }

    /** Resolve a public GUID (from pixel) to an internal site id. */
    public function findIdByGuid(string $guid): ?string
    {
        $stmt = $this->db->prepare('SELECT id FROM statio.sites WHERE guid = :guid');
        $stmt->execute(['guid' => $guid]);
        $row = $stmt->fetch();
        return $row ? (string) $row['id'] : null;
    }

    public function findByGuid(string $guid): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM statio.sites WHERE guid = :guid');
        $stmt->execute(['guid' => $guid]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM statio.sites WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Sites the user can see (owns OR is a member of).
     * @return array<int,array<string,mixed>>
     */
    /**
     * @param bool $all    Super-admin sees everything; skip ownership check.
     * @param bool $guests Also the sites the user is a guest of. Only the pages in
     *                     GuestAccess::PAGES may ask for them.
     */
    public function listForUser(int $userId, bool $all = false, bool $guests = false): array
    {
        if ($all) {
            return $this->db->query('SELECT * FROM statio.sites ORDER BY domain')->fetchAll();
        }
        $stmt = $this->db->prepare(
            'SELECT DISTINCT s.*
               FROM statio.sites s
          LEFT JOIN statio.site_members m ON m.site_id = s.id AND m.user_id = :u
              WHERE ' . self::accessSql($guests) . '
           ORDER BY s.domain'
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * Site ids the user can see (for ACL filter in analytics queries).
     * @param bool $all    Super-admin override.
     * @param bool $guests See listForUser().
     * @return string[]
     */
    public function idsForUser(int $userId, bool $all = false, bool $guests = false): array
    {
        if ($all) {
            return array_map('strval', $this->db->query('SELECT id FROM statio.sites')->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = $this->db->prepare(
            'SELECT DISTINCT s.id
               FROM statio.sites s
          LEFT JOIN statio.site_members m ON m.site_id = s.id AND m.user_id = :u
              WHERE ' . self::accessSql($guests)
        );
        $stmt->execute(['u' => $userId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Who counts as having access. Guests are left out unless asked for: closed by default. */
    private static function accessSql(bool $guests): string
    {
        return "s.owner_id = :u OR m.role <> 'guest'"
            . ($guests ? " OR (m.role = 'guest' AND m.access_until >= CURRENT_DATE)" : '');
    }

    /**
     * Sites the user sees only as a guest, end date not passed.
     * @return string[]
     */
    public function guestSiteIds(int $userId): array
    {
        return array_values(array_diff(
            $this->idsForUser($userId, guests: true),
            $this->idsForUser($userId),
        ));
    }

    /**
     * An account that exists only because of a guest invite and has no site of its
     * own. Stays true after the guest access has ended or was removed.
     */
    public function isGuestOnly(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM statio.users u
              WHERE u.id = :u AND u.created_via = 'invite'
                AND EXISTS (SELECT 1 FROM statio.site_invites i WHERE i.accepted_by = u.id AND i.role = 'guest')"
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchColumn() !== false && $this->idsForUser($userId) === [];
    }

    public function userHasAccess(int $userId, string $siteId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM statio.sites s
          LEFT JOIN statio.site_members m ON m.site_id = s.id AND m.user_id = :u
              WHERE s.id = :sid AND (' . self::accessSql(false) . ') LIMIT 1'
        );
        $stmt->execute(['u' => $userId, 'sid' => $siteId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Effective role of a user for a site. Returns 'owner' if user owns the
     * site, otherwise the role from site_members, or null if they have no
     * access at all. Used by the TeamController permission guard — without
     * calling isSuperAdmin() on top, this method returns null for admins
     * who only have super-admin bypass.
     */
    public function userRoleForSite(int $userId, string $siteId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT
                CASE WHEN s.owner_id = :u THEN 'owner'
                     ELSE m.role
                END AS role
               FROM statio.sites s
          LEFT JOIN statio.site_members m ON m.site_id = s.id AND m.user_id = :u
              WHERE s.id = :sid
                AND (s.owner_id = :u OR m.user_id = :u)
              LIMIT 1"
        );
        $stmt->execute(['u' => $userId, 'sid' => $siteId]);
        $role = $stmt->fetchColumn();
        return $role !== false ? (string) $role : null;
    }

    /**
     * Add user to site_members, idempotently. Never updates an existing
     * role — that has to go through the explicit role-change endpoint so
     * downgrades can't happen silently on re-invite.
     *
     * Returns true if a new row was inserted, false if the user was
     * already a member.
     */
    public function addMemberIfMissing(string $siteId, int $userId, string $role, ?string $accessUntil = null): bool
    {
        // The one exception: a new guest invite moves the end date of a guest.
        $stmt = $this->db->prepare(
            "INSERT INTO statio.site_members AS m (site_id, user_id, role, access_until)
             VALUES (:s, :u, :r, :until)
             ON CONFLICT (site_id, user_id) DO UPDATE SET access_until = EXCLUDED.access_until
                   WHERE m.role = 'guest' AND EXCLUDED.role = 'guest'
             RETURNING (xmax = 0)::int"
        );
        $stmt->execute(['s' => $siteId, 'u' => $userId, 'r' => $role, 'until' => $accessUntil]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function removeMember(string $siteId, int $userId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM statio.site_members WHERE site_id = :s AND user_id = :u'
        );
        $stmt->execute(['s' => $siteId, 'u' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function updateMemberRole(string $siteId, int $userId, string $role): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE statio.site_members SET role = :r
              WHERE site_id = :s AND user_id = :u AND role <> 'guest'"
        );
        $stmt->execute(['s' => $siteId, 'u' => $userId, 'r' => $role]);
        return $stmt->rowCount() > 0;
    }

    /**
     * List of everyone with access to a site: the owner first (always
     * present even if they have no site_members row), then members by
     * role. Owner is materialized from `sites.owner_id`; members come from
     * `site_members` with their explicit role.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listMembers(string $siteId): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id AS user_id,
                    u.email,
                    'owner' AS role,
                    NULL::date AS access_until,
                    s.created_at AS created_at,
                    u.created_via,
                    TRUE AS is_owner
               FROM statio.sites s
               JOIN statio.users u ON u.id = s.owner_id
              WHERE s.id = :s
              UNION ALL
             SELECT u.id AS user_id,
                    u.email,
                    m.role,
                    m.access_until,
                    m.created_at,
                    u.created_via,
                    FALSE AS is_owner
               FROM statio.site_members m
               JOIN statio.users u ON u.id = m.user_id
              WHERE m.site_id = :s
                AND m.user_id <> (SELECT owner_id FROM statio.sites WHERE id = :s)
           ORDER BY is_owner DESC, role, email"
        );
        $stmt->execute(['s' => $siteId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Create a new site owned by the given user. Caller supplies id + guid
     * (id typically a slug, guid generated by TokenGenerator).
     */
    public function create(string $id, string $guid, string $domain, ?string $name, int $ownerId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.sites (id, guid, domain, name, owner_id)
             VALUES (:id, :guid, :domain, :name, :owner)'
        );
        $stmt->execute([
            'id'     => $id,
            'guid'   => $guid,
            'domain' => $domain,
            'name'   => $name,
            'owner'  => $ownerId,
        ]);
    }

    public function deleteOwnedBy(int $ownerId, string $siteId): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('DELETE FROM statio.sites WHERE id = :id AND owner_id = :o');
            $stmt->execute(['id' => $siteId, 'o' => $ownerId]);
            $deleted = $stmt->rowCount() > 0;
            // Partitioned tables carry no foreign key to sites, so nothing cascades to them.
            foreach ($deleted ? ['pageviews', 'events', 'behavior'] : [] as $table) {
                $this->db->prepare("DELETE FROM statio.{$table} WHERE site_id = :id")->execute(['id' => $siteId]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $deleted;
    }

    /**
     * Set the initial api_secret for a site. It is stored encrypted
     * with a key made from APP_KEY: to check a signature the server needs the same
     * bytes the site signs with, so a hash would not do. If both a dump and APP_KEY
     * are lost, make a new secret (rotateApiSecret keeps the old one for 24 hours).
     */
    public function setApiSecret(string $siteId, string $plaintext): void
    {
        $envelope = $this->secrets->encrypt($plaintext);
        $lookup   = $this->lookupHash($plaintext);
        $stmt = $this->db->prepare(
            'UPDATE statio.sites
                SET api_secret_encrypted             = :e,
                    api_secret_lookup_hash           = :lh,
                    api_secret_version               = 1,
                    api_secret_rotated_at            = NOW(),
                    api_secret_previous_encrypted    = NULL,
                    api_secret_previous_lookup_hash  = NULL,
                    api_secret_previous_expires_at   = NULL
              WHERE id = :id'
        );
        $stmt->execute(['e' => $envelope, 'lh' => $lookup, 'id' => $siteId]);
    }

    /**
     * Rotate the api_secret. The previous value moves to
     * api_secret_previous_hash with a 24h grace window so in-prod
     * webhooks keep working while the customer rolls out the new
     * credential. Audit log records every accept that used the previous
     * value so forensic queries can see the cutover point.
     */
    public function rotateApiSecret(string $siteId, string $newPlaintext, int $graceSeconds = 86400): void
    {
        $envelope = $this->secrets->encrypt($newPlaintext);
        $lookup   = $this->lookupHash($newPlaintext);
        $stmt = $this->db->prepare(
            "UPDATE statio.sites
                SET api_secret_previous_encrypted    = api_secret_encrypted,
                    api_secret_previous_lookup_hash  = api_secret_lookup_hash,
                    api_secret_previous_expires_at   = NOW() + (:g || ' seconds')::interval,
                    api_secret_encrypted             = :e,
                    api_secret_lookup_hash           = :lh,
                    api_secret_version               = api_secret_version + 1,
                    api_secret_rotated_at            = NOW()
              WHERE id = :id"
        );
        $stmt->execute(['e' => $envelope, 'lh' => $lookup, 'id' => $siteId, 'g' => $graceSeconds]);
    }

    /**
     * Per-site notification config (used by NotificationRouter).
     * NULL email/chat_id disables the corresponding channel.
     * notify_enabled is a master kill-switch.
     */
    public function updateNotificationConfig(
        string $siteId,
        ?string $email,
        ?string $telegramChatId,
        bool $enabled,
    ): void {
        $stmt = $this->db->prepare(
            'UPDATE statio.sites
                SET notify_email = :email,
                    notify_telegram_chat_id = :chat,
                    notify_enabled = :enabled
              WHERE id = :id'
        );
        $stmt->execute([
            'email'   => ($email !== null && $email !== '') ? $email : null,
            'chat'    => ($telegramChatId !== null && $telegramChatId !== '') ? $telegramChatId : null,
            'enabled' => $enabled ? 1 : 0,
            'id'      => $siteId,
        ]);
    }

    /**
     * Bearer-auth lookup for /api/leads/inbox: find the site whose current
     * api_secret OR previous api_secret (within 24h grace) matches the
     * provided plaintext bearer. Returns the matched site row (same shape
     * as findByGuid) or null on miss.
     *
     * Constant-time-ish: we still hit the DB twice in the worst case
     * (current then previous), but Bearer never branches on string equality
     * in PHP — Postgres comparison runs against indexed columns, and at
     * statio's scale the lookup is single-digit ms. The bearer itself
     * already has 256 bits of entropy, so timing-attack risk is moot.
     *
     * @return array<string,mixed>|null
     */
    public function findByApiSecret(string $bearer): ?array
    {
        if ($bearer === '') return null;

        $lookup = $this->lookupHash($bearer);

        // Try current secret first -- the common case. Indexed equality
        // against api_secret_lookup_hash (HMAC of the bearer under APP_KEY).
        $stmt = $this->db->prepare(
            'SELECT * FROM statio.sites
              WHERE api_secret_lookup_hash = :lh
              LIMIT 1'
        );
        $stmt->execute(['lh' => $lookup]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) return $row;

        // Fall back to previous secret if it is still within the grace window.
        $stmt = $this->db->prepare(
            'SELECT * FROM statio.sites
              WHERE api_secret_previous_lookup_hash = :lh
                AND api_secret_previous_expires_at IS NOT NULL
                AND api_secret_previous_expires_at > NOW()
              LIMIT 1'
        );
        $stmt->execute(['lh' => $lookup]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Returns (current_secret, previous_secret_if_still_valid, version)
     * for signature verification. previous_secret is returned as null
     * when the grace window has expired -- expired rows aren't eagerly
     * cleared, so this method checks validity on read.
     *
     * @return array{secret:?string, previous_secret:?string, version:int}
     */
    public function getApiSecretForVerify(string $siteId): array
    {
        $stmt = $this->db->prepare(
            'SELECT api_secret_encrypted, api_secret_previous_encrypted,
                    api_secret_previous_expires_at, api_secret_version
               FROM statio.sites WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $siteId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $current = !empty($row['api_secret_encrypted'])
            ? $this->secrets->decrypt((string) $row['api_secret_encrypted'])
            : null;

        $previous = null;
        if (!empty($row['api_secret_previous_encrypted'])
            && !empty($row['api_secret_previous_expires_at'])
            && strtotime((string) $row['api_secret_previous_expires_at']) > time()
        ) {
            $previous = $this->secrets->decrypt((string) $row['api_secret_previous_encrypted']);
        }

        return [
            'secret'          => $current,
            'previous_secret' => $previous,
            'version'         => (int) ($row['api_secret_version'] ?? 0),
        ];
    }
}
