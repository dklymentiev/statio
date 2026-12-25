<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Domain\IpMasker;
use Statio\Services\InviteService;
use Statio\Server\RequestContext;
use Statio\Storage\AuditRepository;
use Statio\Storage\InviteRepository;
use Statio\Storage\SiteRepository;

/**
 * Team management for a single site: list members + pending invites,
 * send/revoke/resend invites, remove members, change member roles.
 *
 * Every endpoint (including the read-only list) routes through
 * `requireRole()` first. Callers without sufficient permission see a 404,
 * not a 403 — we don't want to leak whether a given site id exists to
 * someone who has no business knowing about it.
 */
final class TeamController
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly InviteRepository $inviteRepo,
        private readonly SiteRepository $sites,
        private readonly AuditRepository $audit,
        private readonly RequestContext $context,
        private readonly IpMasker $ipMasker,
    ) {
    }

    /**
     * Permission gate. Super-admin always passes. Otherwise the user must
     * hold one of the allowed roles on the site (owner is implicit from
     * `sites.owner_id`, other roles from `site_members`).
     *
     * On failure this renders a generic 404 and exits the request so
     * callers don't need to litter the code with return guards.
     */
    private function requireRole(string $siteId, array $allowedRoles): string
    {
        $userId = $this->context->userId();
        if ($this->context->isSuperAdmin) {
            return 'super-admin';
        }
        $role = $this->sites->userRoleForSite($userId, $siteId);
        if ($role === null || !in_array($role, $allowedRoles, true)) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }
        return $role;
    }

    private function ipBucket(): ?string
    {
        return $this->ipMasker->maskIp(ClientIp::resolve()) ?? null;
    }

    /** GET /sites/{id}/team */
    public function index(string $siteId): void
    {
        $this->requireRole($siteId, ['owner', 'admin', 'viewer']);

        $site = $this->sites->findById($siteId);
        if ($site === null) {
            http_response_code(404);
            echo json_encode(['error' => 'not found']);
            return;
        }

        $members = $this->sites->listMembers($siteId);
        $pending = $this->inviteRepo->listPendingForSite($siteId);

        $myRole = $this->sites->userRoleForSite($this->context->userId(), $siteId);
        $canMutate = $this->context->isSuperAdmin
            || in_array($myRole, ['owner', 'admin'], true);
        $canChangeRole = $this->context->isSuperAdmin
            || $myRole === 'owner';

        require __DIR__ . '/../../dashboard/views/team.php';
    }

    /** POST /sites/{id}/team/invites */
    public function sendInvite(string $siteId): void
    {
        $this->requireRole($siteId, ['owner', 'admin']);

        $email = trim((string) ($_POST['email'] ?? ''));
        $role  = trim((string) ($_POST['role']  ?? 'viewer'));

        try {
            $this->invites->send(
                $siteId, $email, $role, $this->context->userId(), $this->ipBucket(),
                trim((string) ($_POST['access_until'] ?? '')),
            );
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=invited');
        } catch (\InvalidArgumentException $e) {
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=invalid');
        } catch (\RuntimeException $e) {
            // Rate-limit, blocked-by-recipient, daily cap — treat as soft
            // failure. User gets a generic message; the audit log has the
            // specific reason.
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=rate_limited');
        }
    }

    /** POST /sites/{id}/team/invites/{inviteId}/revoke */
    public function revokeInvite(string $siteId, string $inviteId): void
    {
        $this->requireRole($siteId, ['owner', 'admin']);

        $this->invites->revoke($siteId, (int) $inviteId, $this->context->userId(), $this->ipBucket());
        header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=revoked');
    }

    /** POST /sites/{id}/team/invites/{inviteId}/resend */
    public function resendInvite(string $siteId, string $inviteId): void
    {
        $this->requireRole($siteId, ['owner', 'admin']);

        try {
            $this->invites->resend($siteId, (int) $inviteId, $this->context->userId(), $this->ipBucket());
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=resent');
        } catch (\InvalidArgumentException $e) {
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=invalid');
        } catch (\RuntimeException $e) {
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=rate_limited');
        }
    }

    /** POST /sites/{id}/team/members/{userId}/remove */
    public function removeMember(string $siteId, string $userId): void
    {
        $this->requireRole($siteId, ['owner', 'admin']);

        $site = $this->sites->findById($siteId);
        if ($site !== null && (int) $site['owner_id'] === (int) $userId) {
            // Ownership transfer is a separate flow; refuse to remove the
            // owner via the team endpoint.
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=cannot_remove_owner');
            return;
        }

        $this->sites->removeMember($siteId, (int) $userId);
        $this->inviteRepo->revokeAllBy($siteId, (int) $userId, $this->context->userId());
        $this->audit->log(
            $this->context->userId(),
            'member.removed',
            'site', $siteId,
            ['target_user_id' => (int) $userId],
            $this->ipBucket(),
        );
        header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=member_removed');
    }

    /** POST /sites/{id}/team/members/{userId}/role */
    public function changeRole(string $siteId, string $userId): void
    {
        // Role changes are owner-only (or super-admin). Admins can invite
        // and remove but not promote; that prevents an admin from making
        // themselves owner-equivalent.
        $this->requireRole($siteId, ['owner']);

        $role = trim((string) ($_POST['role'] ?? ''));
        if (!in_array($role, ['admin', 'viewer'], true)) {
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=invalid_role');
            return;
        }
        if (!$this->sites->updateMemberRole($siteId, (int) $userId, $role)) {
            header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=invalid_role');
            return;
        }
        if ($role !== 'admin') $this->inviteRepo->revokeAllBy($siteId, (int) $userId, $this->context->userId());
        $this->audit->log(
            $this->context->userId(),
            'member.role_changed',
            'site', $siteId,
            ['target_user_id' => (int) $userId, 'new_role' => $role],
            $this->ipBucket(),
        );
        header('Location: /sites/' . rawurlencode($siteId) . '/team?notice=role_changed');
    }
}
