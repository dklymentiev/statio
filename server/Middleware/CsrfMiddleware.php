<?php

declare(strict_types=1);

namespace Statio\Server\Middleware;

/**
 * Synchronizer-token CSRF protection for state-changing routes.
 *
 * The token is stored in a HTTP-only cookie and must also be submitted with
 * every unsafe request as a hidden form field `_csrf`. A third-party site
 * can set neither, so forged cross-origin POSTs are rejected.
 *
 * Public collector endpoints (/api/collect, /api/event) are exempt: they
 * intentionally accept cross-origin POSTs and do not rely on a session
 * cookie for auth -- a missing CSRF token there is expected behavior.
 *
 * Usage (in public/index.php):
 *   $csrf = new CsrfMiddleware();
 *   $csrf->start();                    // ensure cookie is set
 *   if (!$csrf->check($method, $path)) {   // called before dispatch
 *       http_response_code(403); echo 'csrf'; exit;
 *   }
 *
 * Views read $csrf->token() and render it as <input type="hidden" name="_csrf">.
 */
final class CsrfMiddleware
{
    public const COOKIE_NAME = 'statio_csrf';
    public const FIELD_NAME  = '_csrf';

    private const EXEMPT_PATHS = [
        '/api/collect'        => true,
        '/api/event'          => true,
        '/api/behavior'       => true,
        '/api/checkout'       => true,   // browser-public; rate-limited via CheckoutService
        '/api/ingest/server'  => true,   // HMAC-authenticated; no CSRF token
        '/api/leads'          => true,   // HMAC-authenticated server-to-server lead ingest
        '/api/leads/inbox'    => true,   // Bearer-authenticated agnostic external lead inbox
        '/invite/block'       => true,   // the signature of the link is the proof; mail clients post here
        '/mcp'                => true,   // Bearer-authenticated MCP endpoint; CSRF is a cookie-session concept
    ];

    private string $token = '';

    /**
     * Ensure the cookie exists. Call before dispatching any route so that
     * GET-rendered forms can embed the token.
     */
    public function start(): void
    {
        $existing = $_COOKIE[self::COOKIE_NAME] ?? '';
        if ($existing !== '' && preg_match('/^[a-f0-9]{64}$/', $existing)) {
            $this->token = $existing;
            return;
        }
        $this->token = bin2hex(random_bytes(32));
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        setcookie(self::COOKIE_NAME, $this->token, [
            'expires'  => 0,                    // session cookie
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',             // block cross-site cookie shipment; only same-origin forms submit
        ]);
    }

    public function token(): string
    {
        return $this->token;
    }

    /**
     * Return true if the request is allowed to proceed. Only POST is checked;
     * GET/HEAD/OPTIONS are safe by definition.
     */
    public function check(string $method, string $path): bool
    {
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return true;
        }
        if (isset(self::EXEMPT_PATHS[$path])) {
            return true;
        }
        $submitted = (string) ($_POST[self::FIELD_NAME] ?? '');
        $cookie    = (string) ($_COOKIE[self::COOKIE_NAME] ?? '');
        if ($submitted === '' || $cookie === '') {
            return false;
        }
        return hash_equals($cookie, $submitted);
    }
}
