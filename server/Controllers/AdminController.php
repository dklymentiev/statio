<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use PDO;
use Statio\Server\Middleware\AuthMiddleware;
use Statio\Server\RequestContext;
use Statio\Storage\AuditRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\TokenRepository;
use Statio\Storage\UserRepository;

/**
 * Super-admin control surface. All routes are gated by AuthMiddleware::requireSuperAdmin().
 *
 * Surfaces:
 *   - GET  /admin/users           — list every user + site-access summary
 *   - GET  /admin/users/{id}      — one user: profile, sites with roles, tokens
 *   - POST /admin/users/{id}/tokens         — issue PAT on behalf of user
 *   - POST /admin/users/{id}/tokens/{tid}/revoke — revoke any user's PAT
 *
 * Token issuance writes an audit_events row so there's a paper trail of
 * "super-admin X issued token Y for user Z scoped to site W".
 */
final class AdminController
{
    private const ONCE_COOKIE = 'statio_admin_token_once';

    public function __construct(
        private readonly PDO $db,
        private readonly UserRepository $users,
        private readonly SiteRepository $sites,
        private readonly TokenRepository $tokens,
        private readonly AuditRepository $audit,
        private readonly AuthMiddleware $authMw,
        private readonly RequestContext $context,
    ) {}

    public function indexUsers(): void
    {
        $this->authMw->requireSuperAdmin();

        $stmt = $this->db->prepare(
            "SELECT u.id, u.email, u.plan_tier, u.created_at, u.created_via,
                    u.email_verified_at,
                    (SELECT COUNT(*) FROM statio.sites s WHERE s.owner_id = u.id) AS owned_sites,
                    (SELECT COUNT(*) FROM statio.site_members m WHERE m.user_id = u.id) AS member_sites,
                    (SELECT COUNT(*) FROM statio.personal_access_tokens t
                       WHERE t.user_id = u.id AND t.revoked_at IS NULL
                         AND (t.expires_at IS NULL OR t.expires_at > NOW())) AS active_tokens
               FROM statio.users u
              ORDER BY u.id"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $title  = 'All users';
        $active = 'admin-users';
        $users  = $rows;
        $notice = $_GET['notice'] ?? null;

        require __DIR__ . '/../../dashboard/views/admin-users.php';
    }

    public function showUser(string $id): void
    {
        $this->authMw->requireSuperAdmin();

        $userId = (int) $id;
        $user   = $this->users->findById($userId);
        if ($user === null) {
            http_response_code(404);
            echo 'user not found';
            return;
        }

        // Sites the user can access (owner OR member), with role per site.
        $sitesRows = $this->sites->listForUser($userId, all: false);
        $accessibleSites = [];
        foreach ($sitesRows as $row) {
            $accessibleSites[] = [
                'id'     => (string) $row['id'],
                'domain' => (string) $row['domain'],
                'role'   => (string) ($this->sites->userRoleForSite($userId, (string) $row['id']) ?? 'unknown'),
            ];
        }

        // All tokens (active and revoked) for visibility.
        $tokens = $this->tokens->listForUser($userId);

        $title       = 'User #' . $userId . ' — ' . (string) $user['email'];
        $active      = 'admin-users';
        $justMinted  = $_COOKIE[self::ONCE_COOKIE] ?? null;
        if ($justMinted !== null) {
            setcookie(self::ONCE_COOKIE, '', ['expires' => time() - 3600, 'path' => '/admin/users/' . $userId]);
        }
        $notice      = $_GET['notice'] ?? null;

        require __DIR__ . '/../../dashboard/views/admin-user.php';
    }

    public function issueToken(string $id): void
    {
        $this->authMw->requireSuperAdmin();

        $userId = (int) $id;
        $user   = $this->users->findById($userId);
        if ($user === null) {
            http_response_code(404);
            echo 'user not found';
            return;
        }

        $name      = trim((string) ($_POST['name'] ?? ''));
        $siteId    = trim((string) ($_POST['site_id'] ?? ''));
        $expiresIn = (string) ($_POST['expires_in'] ?? '1y');
        $scopes    = is_array($_POST['scopes'] ?? null) ? array_values(array_filter($_POST['scopes'], 'is_string')) : [];

        if ($name === '' || strlen($name) > 128) {
            header('Location: /admin/users/' . $userId . '?notice=bad_name');
            return;
        }

        // Validate scopes against the known set.
        $valid = ['read:stats', 'read:events', 'read:keywords', 'write:settings', 'write:invites'];
        $scopes = array_values(array_intersect($scopes, $valid));
        if ($scopes === []) {
            header('Location: /admin/users/' . $userId . '?notice=bad_scopes');
            return;
        }

        // Validate site_id: empty string = unscoped (all of user's sites), or
        // must be a site the user actually has access to.
        $siteIdOrNull = null;
        if ($siteId !== '') {
            if (!$this->sites->userHasAccess($userId, $siteId)) {
                header('Location: /admin/users/' . $userId . '?notice=site_not_accessible');
                return;
            }
            $siteIdOrNull = $siteId;
        }

        $expiresAt = match ($expiresIn) {
            '30d'   => (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP'),
            '90d'   => (new \DateTimeImmutable('+90 days'))->format('Y-m-d H:i:sP'),
            '1y'    => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:sP'),
            'never' => null,
            default => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:sP'),
        };

        [$plain, $prefix, $hash] = $this->tokens->mintToken();
        $tokenId = $this->tokens->create($userId, $name, $prefix, $hash, $expiresAt, $siteIdOrNull, $scopes);

        $this->audit->log(
            actorId: $this->context->userId(),
            action: 'admin.token.issued_on_behalf',
            targetType: 'user',
            targetId: (string) $userId,
            metadata: [
                'token_id' => $tokenId,
                'name'     => $name,
                'site_id'  => $siteIdOrNull,
                'scopes'   => $scopes,
                'expires_at' => $expiresAt,
            ],
        );

        // Shown once, on the next page. Never in the address: that stays in server logs and history.
        setcookie(self::ONCE_COOKIE, $plain, [
            'expires'  => time() + 120,
            'path'     => '/admin/users/' . $userId,
            'secure'   => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        header('Location: /admin/users/' . $userId . '?notice=created');
    }

    public function revokeToken(string $id, string $tokenId): void
    {
        $this->authMw->requireSuperAdmin();

        $userId  = (int) $id;
        $tokenIntId = (int) $tokenId;

        $ok = $this->tokens->revokeAny($tokenIntId);
        if ($ok) {
            $this->audit->log(
                actorId: $this->context->userId(),
                action: 'admin.token.revoked',
                targetType: 'user',
                targetId: (string) $userId,
                metadata: ['token_id' => $tokenIntId],
            );
        }

        header('Location: /admin/users/' . $userId . '?notice=' . ($ok ? 'revoked' : 'revoke_failed'));
    }
}
