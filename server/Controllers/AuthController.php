<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Domain\IpMasker;
use Statio\Services\AuthService;
use Statio\Server\Middleware\CsrfMiddleware;
use Statio\Server\RequestContext;
use Statio\Storage\RateLimitRepository;

final class AuthController
{
    /** Max POST /login attempts per minute per truncated-IP bucket. */
    private const LOGIN_IP_RATE_LIMIT = 10;

    public function __construct(
        private readonly AuthService $auth,
        private readonly RequestContext $context,
        private readonly RateLimitRepository $rateLimits,
        private readonly IpMasker $ipMasker,
    ) {
    }

    /** GET /login */
    public function showLogin(): void
    {
        $notice = $_GET['notice'] ?? null;
        $closed = $this->auth->isClosed();
        require __DIR__ . '/../../dashboard/views/auth/login.php';
    }

    /** POST /login -- request magic link */
    public function requestLink(): void
    {
        // Per-IP rate limit. Silently accept once the quota is blown so that an
        // attacker cannot distinguish throttled vs fresh requests (same UX as
        // closed-signup in AuthService::requestLink).
        // Resolve through ClientIp so that traffic via Cloudflare / reverse
        // proxy is bucketed by the originating IP, not by the proxy's
        // REMOTE_ADDR (which would lump every user into one bucket and
        // either trivially DoS legitimate logins or hide a real brute-force).
        $ip = ClientIp::resolve();
        $bucket = $this->ipMasker->maskIp($ip) ?? '0.0.0.0';
        if ($this->rateLimits->incrementLogin($bucket) > self::LOGIN_IP_RATE_LIMIT) {
            header('Location: /login?notice=sent');
            return;
        }

        $email = trim((string) ($_POST['email'] ?? ''));
        try {
            $this->auth->requestLink($email, $bucket);
        } catch (\InvalidArgumentException) {
            header('Location: /login?notice=invalid');
            return;
        } catch (\Throwable) {
            header('Location: /login?notice=error');
            return;
        }
        header('Location: /login?notice=sent');
    }

    /** GET /auth/verify/{token} */
    public function verify(string $token): void
    {
        // Reject garbage tokens before they reach the DB. TokenGenerator
        // emits 32-byte URL-safe base64 (= 43 chars of [A-Za-z0-9_-]).
        // Anything else is a crawler / mistyped URL / someone fuzzing;
        // bounce to /login with the same notice we'd give an expired
        // token so the response looks identical.
        if (!preg_match('/^[A-Za-z0-9_\-]{32,64}$/', $token)) {
            header('Location: /login?notice=expired');
            return;
        }

        $ip = ClientIp::resolve();
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $result = $this->auth->verifyLink($token, $ua, $ip);
        if ($result === null) {
            header('Location: /login?notice=expired');
            return;
        }

        // Production is HTTPS-only (the proxy terminates TLS). Keep the
        // $_SERVER['HTTPS'] check as a belt-and-braces for local dev over
        // plain http, but treat absent-proxy as untrusted and fall back to
        // non-secure rather than silently dropping the cookie.
        $secure = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

        // Second factor: user has TOTP enrolled. Drop a short-lived pending
        // cookie and route them to the challenge page -- only a successful
        // /auth/2fa POST promotes it to a real session.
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
        // Session cookie: SameSite=Lax (not Strict). Strict would block the
        // cookie from being sent on the very first request after a top-level
        // navigation from an external origin -- which is exactly what happens
        // when a user clicks the magic-link in their email client. That put
        // users in an infinite auth loop. Lax is the industry-standard
        // choice for auth session cookies for this reason.
        setcookie(AuthService::COOKIE_NAME, $result['session_token'], [
            'expires'  => time() + $this->auth->sessionTtl(),
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        // CSRF cookie: SameSite=Strict is correct here -- it's only read by
        // same-origin form submissions, never needs to travel on external
        // navigation. Rotated on every successful auth to defeat any cookie
        // an attacker might have pre-planted.
        setcookie(CsrfMiddleware::COOKIE_NAME, bin2hex(random_bytes(32)), [
            'expires'  => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        header('Location: /app');
    }

    /** GET or POST /logout */
    public function logout(): void
    {
        $token = $_COOKIE[AuthService::COOKIE_NAME] ?? null;
        if ($token !== null) {
            $this->auth->logout($token);
        }
        setcookie(AuthService::COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path'    => '/',
        ]);
        header('Location: /login?notice=logged_out');
    }
}
