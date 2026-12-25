<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Domain\IpMasker;
use Statio\Services\AuthService;
use Statio\Services\InviteService;
use Statio\Server\Middleware\CsrfMiddleware;
use Statio\Server\RequestContext;
use Statio\Storage\RateLimitRepository;

/**
 * Public-facing invite endpoints: accept, confirm-switch-account, and
 * one-click block. All surfaces are IP-rate-limited and return a uniform
 * error page for every invalid case so token state cannot be probed.
 */
final class InviteController
{
    private const ACCEPT_IP_RATE_LIMIT = 10;  // per minute per /24

    public function __construct(
        private readonly InviteService $invites,
        private readonly RateLimitRepository $rateLimits,
        private readonly IpMasker $ipMasker,
        private readonly RequestContext $context,
    ) {
    }

    private function ipBucket(): string
    {
        return $this->ipMasker->maskIp(ClientIp::resolve()) ?? '0.0.0.0';
    }

    /** GET /invite/accept/{token} */
    public function accept(string $token): void
    {
        // Per-IP rate limit on accept attempts. Tight enough to stop token
        // enumeration at scale, loose enough to not annoy a real invitee
        // clicking the same link twice.
        if ($this->rateLimits->incrementLogin($this->ipBucket()) > self::ACCEPT_IP_RATE_LIMIT) {
            $this->renderInvalid('Too many attempts. Try again in a minute.');
            return;
        }

        $currentToken = $_COOKIE[AuthService::COOKIE_NAME] ?? null;
        $result = $this->invites->accept(
            $token,
            $currentToken,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
            ClientIp::resolve(),
        );

        if ($result['outcome'] === 'invalid') {
            $this->renderInvalid('This invite link is no longer valid.');
            return;
        }

        if ($result['outcome'] === 'session_mismatch') {
            $this->renderConfirmSwitch($token, $result['current_email'] ?? '', $result['invited_email'] ?? '');
            return;
        }

        $this->completeLogin($result);
    }

    /** POST /invite/accept/{token}/confirm — user explicitly switches accounts */
    public function confirmSwitch(string $token): void
    {
        // Same rate limit as accept itself.
        if ($this->rateLimits->incrementLogin($this->ipBucket()) > self::ACCEPT_IP_RATE_LIMIT) {
            $this->renderInvalid('Too many attempts. Try again in a minute.');
            return;
        }

        // Force a fresh session by calling accept with no current cookie.
        $result = $this->invites->accept(
            $token,
            null,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
            ClientIp::resolve(),
        );

        if ($result['outcome'] !== 'ok') {
            $this->renderInvalid('This invite link is no longer valid.');
            return;
        }

        $this->completeLogin($result);
    }

    /** GET asks, because programs that check mail open its links; POST blocks, from the button or a mail client. */
    public function block(bool $sure): void
    {
        $inviterId = (int) ($_GET['inviter'] ?? 0);
        $email     = trim((string) ($_GET['email'] ?? ''));
        $signature = (string) ($_GET['sig'] ?? '');
        if (!($sure ? $this->invites->blockInviter($email, $inviterId, $signature) : $this->invites->mayBlock($email, $inviterId, $signature))) {
            $this->renderInvalid('Invalid unsubscribe link.');
            return;
        }

        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><body style="font-family:system-ui;padding:40px;max-width:600px;margin:auto;">';
        echo $sure
            ? '<h1>Blocked.</h1><p>You won\'t receive further invite emails from this sender through Statio.</p>'
            : '<h1>No more invitations from this sender?</h1><form method="post"><button style="font:inherit;padding:8px 16px;">Block</button></form>';
        echo '</body></html>';
    }

    /** @param array<string,mixed> $result of InviteService::accept() */
    private function completeLogin(array $result): void
    {
        $secure = !empty($_SERVER['HTTPS'])
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

        if (isset($result['pending_2fa_token'])) {
            setcookie(AuthService::PENDING_COOKIE, $result['pending_2fa_token'], [
                'expires'  => time() + AuthService::PENDING_TTL_SECONDS,
                'path'     => '/',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            header('Location: /auth/2fa');
            return;
        }

        // Session cookie is Lax, not Strict — see AuthController for why
        // (Strict blocks first-request delivery on external redirects,
        // breaks the click-from-email flow). CSRF cookie stays Strict.
        setcookie(AuthService::COOKIE_NAME, $result['session_token'], [
            'expires'  => time() + 30 * 24 * 60 * 60,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        setcookie(CsrfMiddleware::COOKIE_NAME, bin2hex(random_bytes(32)), [
            'expires'  => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        header('Location: /app#' . rawurlencode((string) $result['site_id']));
    }

    private function renderInvalid(string $message): void
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><body style="font-family:system-ui;padding:40px;max-width:600px;margin:auto;">';
        echo '<h1>Invite link not valid</h1>';
        echo '<p>' . htmlspecialchars($message) . '</p>';
        echo '<p>If you expected this link to work, ask the person who invited you to send a fresh one.</p>';
        echo '<p><a href="/login">Sign in</a></p>';
        echo '</body></html>';
    }

    private function renderConfirmSwitch(string $token, string $currentEmail, string $invitedEmail): void
    {
        $csrf = $_COOKIE[CsrfMiddleware::COOKIE_NAME] ?? '';
        $postUrl = '/invite/accept/' . rawurlencode($token) . '/confirm';

        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><body style="font-family:system-ui;padding:40px;max-width:600px;margin:auto;">';
        echo '<h1>Switch account?</h1>';
        echo '<p>You are currently signed in as <strong>' . htmlspecialchars($currentEmail) . '</strong>.</p>';
        echo '<p>This invite is for <strong>' . htmlspecialchars($invitedEmail) . '</strong>.</p>';
        echo '<p>Accepting will sign you out and sign you in as the invited address.</p>';
        echo '<form method="post" action="' . htmlspecialchars($postUrl) . '" style="margin-top:24px;">';
        echo '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrf) . '">';
        echo '<button type="submit" style="padding:10px 20px;">Sign out and accept invite</button>';
        echo ' <a href="/app" style="margin-left:12px;">Cancel</a>';
        echo '</form>';
        echo '</body></html>';
    }
}
