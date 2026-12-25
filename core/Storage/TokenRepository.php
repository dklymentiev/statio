<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Personal access token CRUD + lookup.
 *
 * Format: stk_{prefix8}_{secret32}
 *   - prefix: stored plaintext (for UI "ends in..." label + index lookup)
 *   - secret: hash-with-pepper only; plaintext never persisted
 *
 * The "pepper" is a server-side secret (APP_KEY env) mixed into the hash so
 * a DB-only leak can't be brute-forced into live tokens.
 */
final class TokenRepository
{
    public function __construct(
        private readonly PDO $db,
        private readonly string $pepper,
    ) {}

    /**
     * Generate plaintext + matching hash. Caller stores the hash via create().
     * Returns [plaintext, prefix, hash].
     */
    public function mintToken(): array
    {
        $prefix = bin2hex(random_bytes(4));            // 8 chars
        $secret = bin2hex(random_bytes(16));           // 32 chars
        $plain  = 'stk_' . $prefix . '_' . $secret;
        $hash   = $this->hashSecret($secret);
        return [$plain, $prefix, $hash];
    }

    /**
     * @param list<string> $scopes
     */
    public function create(
        int $userId,
        string $name,
        string $prefix,
        string $hash,
        ?string $expiresAt = null,
        ?string $siteId = null,
        array $scopes = ['read:stats', 'read:events', 'write:settings'],
    ): int {
        $s = $this->db->prepare(
            'INSERT INTO statio.personal_access_tokens
                 (user_id, name, prefix, token_hash, expires_at, site_id, scopes)
             VALUES (:u, :n, :p, :h, :e, :s, :sc)
             RETURNING id'
        );
        $s->execute([
            'u'  => $userId,
            'n'  => $name,
            'p'  => $prefix,
            'h'  => $hash,
            'e'  => $expiresAt,
            's'  => $siteId,
            'sc' => '{' . implode(',', array_map(fn($x) => '"' . str_replace('"', '\"', $x) . '"', $scopes)) . '}',
        ]);
        return (int) $s->fetchColumn();
    }

    public function listForUser(int $userId): array
    {
        $s = $this->db->prepare(
            'SELECT id, name, prefix, last_used_at, created_at, revoked_at, expires_at,
                    site_id, scopes
               FROM statio.personal_access_tokens
              WHERE user_id = :u
              ORDER BY created_at DESC'
        );
        $s->execute(['u' => $userId]);
        return $s->fetchAll();
    }

    public function revoke(int $userId, int $tokenId): bool
    {
        $s = $this->db->prepare(
            'UPDATE statio.personal_access_tokens
                SET revoked_at = NOW()
              WHERE id = :id AND user_id = :u AND revoked_at IS NULL'
        );
        $s->execute(['id' => $tokenId, 'u' => $userId]);
        return $s->rowCount() > 0;
    }

    /**
     * Look up a live token by plaintext and return user_id + site_id + scopes,
     * or null if invalid / revoked / expired.
     *
     * @return array{user_id:int, site_id:?string, scopes:list<string>}|null
     */
    public function resolveToken(string $plaintext): ?array
    {
        if (!preg_match('/^stk_([a-f0-9]{8})_([a-f0-9]{32})$/', $plaintext, $m)) {
            return null;
        }
        $prefix = $m[1];
        $secret = $m[2];

        $s = $this->db->prepare(
            'SELECT id, user_id, token_hash, site_id, scopes
               FROM statio.personal_access_tokens
              WHERE prefix = :p
                AND revoked_at IS NULL
                AND (expires_at IS NULL OR expires_at > NOW())'
        );
        $s->execute(['p' => $prefix]);
        $row = $s->fetch();
        if ($row === false) {
            return null;
        }
        if (!hash_equals((string) $row['token_hash'], $this->hashSecret($secret))) {
            return null;
        }

        // Throttle last_used_at writes to at most once per 5 min per token.
        $this->db->prepare(
            'UPDATE statio.personal_access_tokens
                SET last_used_at = NOW()
              WHERE id = :id
                AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL \'5 minutes\')'
        )->execute(['id' => $row['id']]);

        return [
            'user_id' => (int) $row['user_id'],
            'site_id' => $row['site_id'] !== null ? (string) $row['site_id'] : null,
            'scopes'  => self::parsePgArray((string) $row['scopes']),
        ];
    }

    /**
     * Revoke a specific token regardless of owner. For super-admin use.
     */
    public function revokeAny(int $tokenId): bool
    {
        $s = $this->db->prepare(
            'UPDATE statio.personal_access_tokens
                SET revoked_at = NOW()
              WHERE id = :id AND revoked_at IS NULL'
        );
        $s->execute(['id' => $tokenId]);
        return $s->rowCount() > 0;
    }

    /**
     * Parse a Postgres text[] literal like {"read:stats","read:events"} into a PHP list.
     *
     * @return list<string>
     */
    private static function parsePgArray(string $raw): array
    {
        if ($raw === '' || $raw === '{}') return [];
        $inner = trim($raw, '{}');
        $out = [];
        // Simple split: scopes never contain commas, so this is safe enough.
        foreach (explode(',', $inner) as $item) {
            $out[] = trim($item, '"\\ ');
        }
        return $out;
    }

    private function hashSecret(string $secret): string
    {
        return hash_hmac('sha256', $secret, $this->pepper);
    }
}
