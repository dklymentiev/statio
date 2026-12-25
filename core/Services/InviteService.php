<?php

declare(strict_types=1);

namespace Statio\Services;

use Statio\Domain\IpMasker;
use Statio\Domain\TokenGenerator;
use Statio\Storage\AuditRepository;
use Statio\Storage\AuthSessionRepository;
use Statio\Storage\InviteRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\TotpRepository;
use Statio\Storage\UserRepository;
use Statio\Support\Logger;
use Statio\Support\Mailer;

/**
 * Team invitations for a site.
 *
 * Threat model:
 *
 *  - A compromised webmaster should not be able to silently create
 *    arbitrary new user accounts. We cap invites to *unknown* emails at a
 *    per-instance-per-day rate, mark accounts created this way with
 *    `users.created_via = 'invite'`, and verify invitee's email matches the
 *    invite target on accept.
 *  - Re-inviting an existing member must never downgrade their
 *    role. We accept idempotently via `ON CONFLICT DO NOTHING`; role
 *    changes have a separate explicit endpoint.
 *  - Clicking an invite link while already signed in as someone
 *    else must not produce cross-user confusion. Accept always mints a
 *    fresh session; if the existing session's email differs from the
 *    invite target, we refuse and surface a confirmation page.
 *  - Resend generates a brand-new token (revokes the old one).
 *    Old tokens never re-activate, even if reshipped from the inbox.
 *  - Invite email template is fixed. Only the sanitized display
 *    name of the inviter is user-controlled.
 *  - Token lookup/validation returns a single opaque error for
 *    every invalid case so timing doesn't leak which state a token is in.
 */
final class InviteService
{
    public const DEFAULT_TTL_SECONDS = 7 * 24 * 60 * 60;
    private const PER_USER_HOURLY_LIMIT     = 10;
    private const INSTANCE_DAILY_UNKNOWN_CAP = 50;

    public function __construct(
        private readonly InviteRepository $invites,
        private readonly UserRepository $users,
        private readonly SiteRepository $sites,
        private readonly AuthSessionRepository $authSessions,
        private readonly AuditRepository $audit,
        private readonly Mailer $mailer,
        private readonly TokenGenerator $tokens,
        private readonly IpMasker $ipMasker,
        private readonly Logger $logger,
        private readonly string $appUrl,
        private readonly TotpRepository $totp,
        private readonly string $appKey,
    ) {
    }

    /**
     * Send an invite. Caller must have already checked owner/admin
     * permission for the site. Throws on policy violations (rate limit,
     * blocked, invalid role); callers show those as user-friendly messages.
     *
     * @return array{id:int, accept_url:string, block_url:string}
     */
    public function send(
        string $siteId,
        string $email,
        string $role,
        int $invitedBy,
        ?string $ipBucket = null,
        ?string $accessUntil = null,
    ): array {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('invalid email');
        }
        if (!in_array($role, ['admin','viewer','guest'], true)) {
            throw new \InvalidArgumentException('invalid role');
        }
        // Only a guest has an end date, and a guest always has one.
        if ($role !== 'guest') {
            $accessUntil = null;
        } elseif (!self::isTodayOrLater($accessUntil)) {
            throw new \InvalidArgumentException('guest needs an end date, today or later');
        }

        // Recipient-initiated block list. Respect silently, but record the
        // attempt so a malicious inviter can be flagged from audit review.
        if ($this->invites->isBlockedByRecipient($email, $invitedBy)) {
            $this->audit->log($invitedBy, 'invite.blocked_by_recipient',
                'site', $siteId, ['email' => $email], $ipBucket);
            throw new \RuntimeException('recipient has blocked you');
        }

        // Per-user hourly rate. Counts ALL invites this user created,
        // regardless of target email state.
        $recent = $this->invites->countRecentByUser($invitedBy, 3600);
        if ($recent >= self::PER_USER_HOURLY_LIMIT) {
            $this->audit->log($invitedBy, 'invite.rate_limited',
                'site', $siteId, ['recent' => $recent], $ipBucket);
            throw new \RuntimeException('too many invites this hour');
        }

        // Instance-wide daily cap on invites to UNKNOWN emails. Known
        // users (already registered) are unlimited within the per-user cap
        // above; the concern is spammy account creation, not cross-site
        // team-building.
        $recipient = $this->users->findByEmail($email);
        if ($recipient === null) {
            $dailyCount = $this->invites->incrementUnknownEmailToday();
            if ($dailyCount > self::INSTANCE_DAILY_UNKNOWN_CAP) {
                $this->audit->log($invitedBy, 'invite.instance_cap_hit',
                    'site', $siteId, ['count_today' => $dailyCount], $ipBucket);
                throw new \RuntimeException('daily invite quota exhausted');
            }
        }

        $token = $this->tokens->generate();
        $created = $this->invites->create(
            $siteId, $email, $role, $invitedBy, $token, self::DEFAULT_TTL_SECONDS, $accessUntil
        );

        $site = $this->sites->findById($siteId);
        $domain = $site['domain'] ?? $siteId;
        $inviter = $this->users->findById($invitedBy);
        $inviterName = (string) ($inviter['email'] ?? 'A Statio user');

        $base = rtrim($this->appUrl, '/');
        $acceptUrl = $base . '/invite/accept/' . $token;
        $blockUrl  = $base . '/invite/block?inviter=' . $invitedBy
                         . '&email=' . rawurlencode($email) . '&sig=' . $this->blockSignature($email, $invitedBy);

        $this->mailer->sendInvite($email, $inviterName, $domain, $role, $acceptUrl, $blockUrl, $accessUntil);

        $this->audit->log($invitedBy, 'invite.sent',
            'site', $siteId, [
                'invite_id' => $created['id'],
                'email'     => $email,
                'role'      => $role,
                'until'     => $accessUntil,
            ], $ipBucket);

        return [
            'id'         => $created['id'],
            'accept_url' => $acceptUrl,
            'block_url'  => $blockUrl,
        ];
    }

    /**
     * Accept an invite using the plaintext token from the URL.
     *
     * Outcome codes returned to the caller:
     *   'invalid'         — token unknown / expired / revoked / already accepted
     *   'session_mismatch' — caller is logged in as a different email; caller
     *                        should render a confirmation page with a POST
     *                        button that logs out and retries
     *   'ok'              — success; use returned session_token as new cookie, or pending_2fa_token
     *                        when this person also has a code at sign-in
     *
     * @return array{
     *   outcome:string,
     *   site_id?:string,
     *   session_token?:string,
     *   pending_2fa_token?:string,
     *   user_id?:int,
     *   current_email?:string,
     *   invited_email?:string,
     * }
     */
    public function accept(
        string $token,
        ?string $currentSessionToken,
        ?string $userAgent,
        ?string $ip,
    ): array {
        $row = $this->invites->findByPlaintextToken($token);
        if ($row === null
            || $row['accepted_at'] !== null
            || $row['revoked_at']  !== null
            || strtotime((string) $row['expires_at']) <= time()
        ) {
            return ['outcome' => 'invalid'];
        }

        $inviteEmail = (string) $row['email_lower'];
        $currentUser = $currentSessionToken !== null
            ? $this->authSessions->findUserByToken($currentSessionToken)
            : null;

        // If the caller is already signed in under a different
        // address, bounce to a confirmation page instead of silently
        // switching accounts. Explicit user click is the only way
        // through. Same address is fine — we still rotate the cookie.
        if ($currentUser !== null
            && strcasecmp((string) $currentUser['email'], $inviteEmail) !== 0
        ) {
            return [
                'outcome'       => 'session_mismatch',
                'current_email' => (string) $currentUser['email'],
                'invited_email' => $inviteEmail,
                'site_id'       => (string) $row['site_id'],
            ];
        }

        // Either reuse an existing user who matches the invite
        // email, or create a brand-new one marked as invite-origin. The
        // only way into this branch is a valid, unexpired, unrevoked
        // token whose target is this email, so the webmaster cannot
        // launder an arbitrary new account through this endpoint.
        $user = $this->users->findByEmail($inviteEmail);
        $userId = $user !== null
            ? (int) $user['id']
            : $this->users->createByEmail($inviteEmail, 'invite');
        $this->users->markVerified($userId);

        // Atomic accept. Loses deterministically to a concurrent accept
        // on the same row — only one of them sees a returned row.
        $accepted = $this->invites->accept((int) $row['id'], $userId);
        if ($accepted === null) {
            return ['outcome' => 'invalid'];
        }

        // Add membership idempotently. If the invitee was already
        // a member (e.g. re-invited manually), no role change happens —
        // we keep the existing role and tell the UI "you're already in".
        $this->sites->addMemberIfMissing(
            (string) $accepted['site_id'],
            $userId,
            (string) $accepted['role'],
            $accepted['access_until'],
        );

        // Fresh session always. Invalidates whichever cookie the
        // browser was carrying before, mints a new one.
        if ($currentSessionToken !== null) {
            $this->authSessions->delete($currentSessionToken);
        }
        $newToken = $this->tokens->generate();
        // The link proves only the mailbox. Who has the code at sign-in on is asked for it here too,
        // unless already signed in as the same person.
        $needsCode = $currentUser === null && $this->totp->findByUser($userId) !== null;
        if ($needsCode) $this->totp->createPending($newToken, $userId, AuthService::PENDING_TTL_SECONDS, $userAgent, $ip);
        else $this->authSessions->create($newToken, $userId, 30 * 24 * 60 * 60, $userAgent, $ip);

        $ipBucket = $ip !== null ? ($this->ipMasker->maskIp($ip) ?? null) : null;
        $this->audit->log(
            $userId,
            'invite.accepted',
            'site',
            (string) $accepted['site_id'],
            [
                'invite_id'  => (int) $accepted['id'],
                'invited_by' => (int) $accepted['invited_by'],
                'role'       => (string) $accepted['role'],
                'was_user'   => $currentUser !== null ? (int) $currentUser['id'] : null,
            ],
            $ipBucket,
        );
        $this->logger->info('auth.invite_accept', [
            'user_id' => $userId,
            'site_id' => $accepted['site_id'],
        ]);

        return [
            'outcome'       => 'ok',
            'site_id'       => (string) $accepted['site_id'],
            'user_id'       => $userId,
            ($needsCode ? 'pending_2fa_token' : 'session_token') => $newToken,
        ];
    }

    public function revoke(string $siteId, int $inviteId, int $byUser, ?string $ipBucket): bool
    {
        $ok = $this->invites->revoke($siteId, $inviteId, $byUser);
        if ($ok) {
            $this->audit->log($byUser, 'invite.revoked', 'invite', (string) $inviteId, null, $ipBucket);
        }
        return $ok;
    }

    /**
     * Resend revokes the existing row and issues a brand-new
     * token. Any previous email or screenshot of the old URL becomes
     * inert the instant this method returns.
     *
     * @return array{id:int, accept_url:string, block_url:string}
     */
    public function resend(string $siteId, int $oldInviteId, int $byUser, ?string $ipBucket): array
    {
        // Look up first, then revoke — if the row doesn't exist we don't
        // want to have made any DB changes.
        $row = $this->invites->findById($oldInviteId);
        if ($row === null || $row['site_id'] !== $siteId) {
            throw new \RuntimeException('invite not found');
        }
        if ($row['role'] === 'guest' && !self::isTodayOrLater($row['access_until'])) {
            throw new \InvalidArgumentException('guest access date has passed');
        }
        $this->invites->revoke($siteId, $oldInviteId, $byUser);
        return $this->send(
            (string) $row['site_id'],
            (string) $row['email'],
            (string) $row['role'],
            $byUser,
            $ipBucket,
            $row['access_until'],
        );
    }

    private static function isTodayOrLater(?string $ymd): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $ymd, new \DateTimeZone('UTC'));
        return $d !== false && $d->format('Y-m-d') === $ymd && $ymd >= gmdate('Y-m-d');
    }

    /** Only the link from the mail blocks: anybody else could cut two people off from each other. */
    public function blockInviter(string $email, int $inviterId, string $signature): bool
    {
        if (!$this->mayBlock($email, $inviterId, $signature)) return false;
        $this->invites->blockInviter(strtolower(trim($email)), $inviterId);
        return true;
    }

    public function mayBlock(string $email, int $inviterId, string $signature): bool
    {
        return hash_equals($this->blockSignature($email, $inviterId), $signature);
    }

    private function blockSignature(string $email, int $inviterId): string
    {
        return hash_hmac('sha256', "invite-block|{$inviterId}|" . strtolower(trim($email)), $this->appKey);
    }
}
