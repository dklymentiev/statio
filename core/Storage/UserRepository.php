<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class UserRepository
{
    public function __construct(private readonly PDO $db) {}

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM statio.users WHERE email = :e');
        $stmt->execute(['e' => strtolower(trim($email))]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM statio.users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function createByEmail(string $email, string $createdVia = 'signup'): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.users (email, email_verified_at, created_via)
             VALUES (:e, NOW(), :cv)
             RETURNING id'
        );
        $stmt->execute([
            'e'  => strtolower(trim($email)),
            'cv' => $createdVia,
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function markVerified(int $userId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE statio.users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = :id'
        );
        $stmt->execute(['id' => $userId]);
    }

    /** How the user set up the admin: cards, their order, the last site and period. */
    public function settings(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT settings FROM statio.users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        return json_decode($stmt->fetchColumn() ?: '{}', true) ?: [];
    }

    /** Changes the given keys and leaves the others: two open tabs must not undo each other. */
    public function saveSettings(int $userId, array $changes): void
    {
        $this->db->prepare('UPDATE statio.users SET settings = settings || CAST(:s AS jsonb) WHERE id = :id')
            ->execute(['s' => json_encode((object) $changes, JSON_THROW_ON_ERROR), 'id' => $userId]);
    }

    public function ownedSitesCount(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM statio.sites WHERE owner_id = :id');
        $stmt->execute(['id' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * GDPR Art. 17 erasure. The user row itself stays (FKs from audit_events
     * may point here), but everything that could re-identify the person is
     * either deleted or nulled. Runs inside a single transaction so a
     * failure mid-way leaves the row untouched rather than half-anonymized.
     *
     * Blocked upstream if the user still solely owns sites -- they must
     * transfer ownership or delete those sites first.
     */
    public function anonymize(int $userId): void
    {
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT lower(email) FROM statio.users WHERE id = :id');
            $find->execute(['id' => $userId]);
            $email = (string) $find->fetchColumn();
            foreach ([
                'DELETE FROM statio.magic_links WHERE lower(email) = :e',
                'DELETE FROM statio.site_invites WHERE email_lower = :e',
                'DELETE FROM statio.invite_blocks WHERE email_lower = :e',
                'UPDATE statio.sites SET notify_email = NULL WHERE lower(notify_email) = :e',
                "UPDATE statio.audit_events SET metadata = metadata - 'email' WHERE lower(metadata->>'email') = :e",
            ] as $sql) {
                $this->db->prepare($sql)->execute(['e' => $email]);
            }
            $this->db->prepare('DELETE FROM statio.site_members WHERE user_id = :id')->execute(['id' => $userId]);
            $this->db->prepare('DELETE FROM statio.auth_sessions WHERE user_id = :id')->execute(['id' => $userId]);
            $this->db->prepare('DELETE FROM statio.personal_access_tokens WHERE user_id = :id')->execute(['id' => $userId]);
            $this->db->prepare('DELETE FROM statio.site_invites WHERE invited_by = :id')->execute(['id' => $userId]);
            $this->db->prepare('UPDATE statio.audit_events SET actor_id = NULL WHERE actor_id = :id')->execute(['id' => $userId]);
            $this->db->prepare(
                "UPDATE statio.users
                    SET email = 'deleted-' || id || '@deleted.local',
                        email_verified_at = NULL
                  WHERE id = :id"
            )->execute(['id' => $userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
