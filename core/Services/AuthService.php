<?php

declare(strict_types=1);

namespace Statio\Services;

use Statio\Domain\TokenGenerator;
use Statio\Storage\AuthSessionRepository;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\TotpRepository;
use Statio\Storage\UserRepository;
use Statio\Support\Logger;
use Statio\Support\Mailer;

/**
 * Magic-link auth flow:
 *   1. User submits email -> requestLink(email) generates a token, stores it,
 *      emails (or file-logs) a URL like /auth/verify/{token}.
 *   2. User clicks the URL -> verifyLink(token) consumes it, finds-or-creates
 *      the user, starts a cookie session, returns (userId, sessionToken).
 *   3. AuthMiddleware reads the cookie on subsequent requests.
 *   4. logout(sessionToken) deletes the row.
 *
 * No passwords. A second factor (TOTP) can be switched on for an account. Tokens and cookies are
 * 32-byte URL-safe base64. Default TTLs: magic-link 15 min, session 30 days.
 */
final class AuthService
{
    public const COOKIE_NAME        = 'statio_session';
    public const PENDING_COOKIE     = 'statio_pending_2fa';
    public const PENDING_TTL_SECONDS = 300;

    public function __construct(
        private readonly UserRepository $users,
        private readonly MagicLinkRepository $links,
        private readonly AuthSessionRepository $sessions,
        private readonly TokenGenerator $tokens,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
        private readonly string $appUrl,
        /** Private-instance flag: when true, only pre-existing users can log in. */
        private readonly bool $closedSignup = false,
        private readonly int $magicLinkTtlSeconds = 900,
        private readonly int $sessionTtlSeconds = 30 * 24 * 60 * 60,
        private readonly ?TotpRepository $totp = null,
    ) {
    }

    public function requestLink(string $email, ?string $ipBucket = null): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('invalid email');
        }

        // Five links an hour for an address from one network, twenty from all of them: a stranger who asks
        // for somebody's links does not lock that person out.
        $recentCount = $this->links->countRecent($email, 3600);
        if ($recentCount >= 20 || $this->links->countRecent($email, 3600, $ipBucket ?? '0.0.0.0') >= 5) {
            $this->logger->warn('auth.link_throttled', ['email_hash' => Logger::hashPii($email), 'count' => $recentCount]);
            return; // Silent: the same page as success, so that nobody learns who has an account
        }

        // Closed-signup mode: silently accept the request, but only issue a
        // link if the user already exists. This avoids leaking which emails
        // are registered (no timing/response diff for unknown emails).
        if ($this->closedSignup && $this->users->findByEmail($email) === null) {
            $this->logger->info('auth.link_blocked_unknown_email', ['email_hash' => Logger::hashPii($email)]);
            return;
        }

        $token = $this->tokens->generate();
        $this->links->create($token, $email, $this->magicLinkTtlSeconds, $ipBucket ?? '0.0.0.0');

        $url = rtrim($this->appUrl, '/') . '/auth/verify/' . $token;
        $body = "Sign in to Statio:\n\n{$url}\n\n"
              . "This link expires in " . ($this->magicLinkTtlSeconds / 60) . " minutes.\n"
              . "If you did not request this, ignore this email.";

        $this->mailer->send($email, 'Your Statio sign-in link', $body);
        $this->logger->info('auth.link_requested', ['email_hash' => Logger::hashPii($email)]);
    }

    /**
     * @return array{user_id:int, session_token?:string, pending_2fa_token?:string}|null
     *   session_token on a full login, pending_2fa_token when TOTP is enrolled
     *   (caller must challenge via /auth/2fa before a full session is issued).
     *   null if the magic-link token was invalid or expired.
     */
    public function verifyLink(string $token, ?string $userAgent, ?string $ip): ?array
    {
        $email = $this->links->consume($token);
        if ($email === null) {
            return null;
        }

        $user = $this->users->findByEmail($email);
        if ($user === null) {
            if ($this->closedSignup) {
                $this->logger->warn('auth.verify_blocked_unknown_email', ['email_hash' => Logger::hashPii($email)]);
                return null;
            }
            $userId = $this->users->createByEmail($email);
        } else {
            $userId = (int) $user['id'];
        }
        $this->users->markVerified($userId);

        // TOTP second factor: issue a pending token, challenge at /auth/2fa.
        if ($this->totp !== null && $this->totp->findByUser($userId) !== null) {
            $pending = $this->tokens->generate();
            $this->totp->createPending($pending, $userId, self::PENDING_TTL_SECONDS, $userAgent, $ip);
            $this->logger->info('auth.pending_2fa', ['user_id' => $userId]);
            return ['user_id' => $userId, 'pending_2fa_token' => $pending];
        }

        $sessionToken = $this->tokens->generate();
        $this->sessions->create($sessionToken, $userId, $this->sessionTtlSeconds, $userAgent, $ip);

        $this->logger->info('auth.login_ok', ['user_id' => $userId, 'email_hash' => Logger::hashPii($email)]);

        return ['user_id' => $userId, 'session_token' => $sessionToken];
    }

    /** A code of the app or a spare one, which is used up by this. */
    public function codeFits(int $userId, string $code): bool
    {
        $row = $this->totp?->findByUser($userId);
        if ($row === null) return false;
        if (preg_match('/^\d{6}$/', $code)) {
            $counter = \Statio\Domain\Totp::verify($row['secret_base32'], $code, (int) $row['last_used_counter']);
            if ($counter === null) return false;
            $this->totp->updateLastUsedCounter($userId, $counter);
            return true;
        }
        return preg_match('/^[A-Za-z0-9\-]{19}$/', $code) === 1 && $this->totp->consumeRecoveryCode($userId, $code);
    }

    /**
     * Promote a pending-2FA token to a full session. Caller already verified
     * the TOTP code or recovery code.
     */
    public function completeTwoFactor(string $pendingToken, ?string $userAgent, ?string $ip): ?array
    {
        if ($this->totp === null) {
            return null;
        }
        $row = $this->totp->findPending($pendingToken);
        if ($row === null) {
            return null;
        }
        $userId = (int) $row['user_id'];
        $this->totp->consumePending($pendingToken);

        $sessionToken = $this->tokens->generate();
        $this->sessions->create($sessionToken, $userId, $this->sessionTtlSeconds, $userAgent, $ip);
        $this->logger->info('auth.login_ok_2fa', ['user_id' => $userId]);
        return ['user_id' => $userId, 'session_token' => $sessionToken];
    }

    public function logout(string $sessionToken): void
    {
        $this->sessions->delete($sessionToken);
    }

    public function currentUser(?string $sessionToken): ?array
    {
        if ($sessionToken === null || $sessionToken === '') return null;
        return $this->sessions->findUserByToken($sessionToken);
    }

    public function isClosed(): bool
    {
        return $this->closedSignup;
    }

    public function sessionTtl(): int
    {
        return $this->sessionTtlSeconds;
    }
}
