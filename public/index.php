<?php

declare(strict_types=1);

// PHP errors go to the log, never into an answer: they carry server paths and turn a failure into a 200.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * Statio — front controller.
 *
 * Boots config + DB + services, wires router, dispatches. Fail-fast on
 * missing DB / bad config.
 */

require __DIR__ . '/../vendor/autoload.php';

// No address here takes a list; one sent on purpose would only break what reads it as text.
$_GET = array_filter($_GET, 'is_string');
$_COOKIE = array_filter($_COOKIE, 'is_string');
require __DIR__ . '/../core/Support/helpers.php';

use Statio\Domain\BotScorer;
use Statio\Domain\ClientIp;
use Statio\Domain\IpMasker;
use Statio\Domain\MetadataSanitizer;
use Statio\Domain\RefererExtractor;
use Statio\Domain\TokenGenerator;
use Statio\Domain\UtmParser;
use Statio\Server\Controllers\AuthController;
use Statio\Server\Controllers\CheckoutController;
use Statio\Server\Controllers\CollectController;
use Statio\Server\Controllers\IngestController;
use Statio\Server\Controllers\InviteController;
use Statio\Server\Controllers\LeadIngestController;
use Statio\Server\Controllers\SiteController;
use Statio\Server\Controllers\TeamController;
use Statio\Server\Middleware\AuthMiddleware;
use Statio\Server\Middleware\CsrfMiddleware;
use Statio\Server\RequestContext;
use Statio\Server\Router;
use Statio\Services\AuthService;
use Statio\Services\CheckoutService;
use Statio\Services\CollectService;
use Statio\Services\DashboardService;
use Statio\Services\IngestService;
use Statio\Services\InviteService;
use Statio\Services\LeadIngestService;
use Statio\Services\NotificationRouter;
use Statio\Services\SiteManagementService;
use Statio\Storage\AuditRepository;
use Statio\Storage\AuthSessionRepository;
use Statio\Storage\Database;
use Statio\Storage\BehaviorRepository;
use Statio\Storage\EventRepository;
use Statio\Storage\IngestCounters;
use Statio\Storage\IngestReplayCache;
use Statio\Storage\InviteRepository;
use Statio\Storage\LeadRepository;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\PageviewRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SessionRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\UserRepository;
use Statio\Storage\VisitorRepository;
use Statio\Support\Config;
use Statio\Support\Logger;
use Statio\Support\Mailer;

// ---- Bootstrap -----------------------------------------------------------
$envFile = __DIR__ . '/../.env';
$config  = Config::fromEnv(is_readable($envFile) ? $envFile : null);
$logger  = new Logger(__DIR__ . '/../logs/app.log');

try {
    $pdo = Database::connect($config);
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    $logger->error('boot.db_failed', ['error' => $e->getMessage()]);
    echo json_encode(['error' => 'database unavailable']);
    exit;
}

// ---- Repositories --------------------------------------------------------
$appKey      = $config->appKey();
$secretBox   = new \Statio\Domain\SecretBox($appKey);
$siteRepo    = new SiteRepository($pdo, $secretBox, $appKey);
$visitorRepo = new VisitorRepository($pdo);
$sessionRepo = new SessionRepository($pdo);
$pageviewRepo= new PageviewRepository($pdo);
$eventRepo   = new EventRepository($pdo);
$behaviorRepo = new BehaviorRepository($pdo);
$rateRepo    = new RateLimitRepository($pdo);
$userRepo    = new UserRepository($pdo);
$linkRepo    = new MagicLinkRepository($pdo);
$authRepo    = new AuthSessionRepository($pdo);
$inviteRepo  = new InviteRepository($pdo);
$auditRepo   = new AuditRepository($pdo);
$replayCache = new IngestReplayCache($pdo);
$ingestCtrs  = new IngestCounters($pdo);
$leadRepo    = new LeadRepository($pdo);
$totpRepo    = new \Statio\Storage\TotpRepository($pdo, $secretBox);
$tokenRepo   = new \Statio\Storage\TokenRepository($pdo, $appKey);

// ---- Domain primitives ---------------------------------------------------
$tokens      = new TokenGenerator();
$botScorer   = new BotScorer(
    rateSuspicious: $config->int('RATE_SUSPICIOUS', 60),
    rateBlock:      $config->int('RATE_BLOCK', 120),
);

// ---- Services ------------------------------------------------------------
$mailer = new Mailer($config, $logger);

// APP_URL is required: it goes into outbound magic-link / invite emails
// (AuthService, InviteService) and into the public /getting-started snippet
// templates. A silent fallback would either bake `localhost` into emails or
// have a self-hosted getting-started page name somebody else's host.
$appUrl = $config->required('APP_URL');

$collectService = new CollectService(
    db:                $pdo,
    sites:             $siteRepo,
    visitors:          $visitorRepo,
    sessions:          $sessionRepo,
    pageviews:         $pageviewRepo,
    events:            $eventRepo,
    behavior:          $behaviorRepo,
    rateLimits:        $rateRepo,
    ingestCounters:    $ingestCtrs,
    audit:             $auditRepo,
    botScorer:         $botScorer,
    ipMasker:          new IpMasker(),
    utmParser:         new UtmParser(),
    refererExtractor:  new RefererExtractor(),
    metadataSanitizer: new MetadataSanitizer(),
    logger:            $logger,
    botThreshold:      $config->int('BOT_THRESHOLD', 70),
    privacyTruncateIp: $config->bool('PRIVACY_TRUNCATE_IP', true),
);

$authService  = new AuthService(
    $userRepo, $linkRepo, $authRepo, $tokens, $mailer, $logger, $appUrl,
    closedSignup: $config->bool('STATIO_CLOSED_SIGNUP', true),
    totp:         $totpRepo,
);
$siteMgmt     = new SiteManagementService($siteRepo, $tokens, $logger, $appUrl);
$dashboardSvc = new DashboardService($pdo, $siteRepo);
$inviteSvc    = new InviteService(
    $inviteRepo, $userRepo, $siteRepo, $authRepo, $auditRepo,
    $mailer, $tokens, new IpMasker(), $logger, $appUrl, $totpRepo, $appKey,
);
$ingestSvc    = new IngestService(
    $pdo, $siteRepo, $replayCache, $ingestCtrs, $auditRepo,
    new IpMasker(), $logger,
);
$checkoutSvc  = new CheckoutService(
    db:                $pdo,
    sites:             $siteRepo,
    rateLimits:        $rateRepo,
    counters:          $ingestCtrs,
    audit:             $auditRepo,
    ipMasker:          new IpMasker(),
    logger:            $logger,
    rateBlock:         $config->int('RATE_BLOCK', 120),
    privacyTruncateIp: $config->bool('PRIVACY_TRUNCATE_IP', true),
);
$notificationRouter = new NotificationRouter($leadRepo, $logger, $mailer, $config, $pdo);
$leadIngestSvc      = new LeadIngestService(
    $pdo, $siteRepo, $leadRepo, $rateRepo, $notificationRouter,
    new IpMasker(), $logger,
);
$externalLeadInboxSvc = new \Statio\Services\ExternalLeadInboxService(
    $pdo, $siteRepo, $leadRepo, $rateRepo, $notificationRouter,
    new IpMasker(), $logger,
);

// ---- Middleware / context ------------------------------------------------
$context = new RequestContext();
$authMw  = new AuthMiddleware($authService, $context, $config->get('STATIO_ADMIN_EMAIL'));
$authMw->handle();
$context->isGuestOnly = $context->isLoggedIn() && !$context->isSuperAdmin
    && $siteRepo->isGuestOnly($context->userId());

// CSRF: ensure cookie is set; we'll verify it per-request on unsafe methods
// just before dispatch. Token is exposed to views via $csrf->token().
$csrf = new CsrfMiddleware();
$csrf->start();
// Views read $GLOBALS["csrf_token"] via the csrf_field() helper.
$GLOBALS['csrf_token'] = $csrf->token();

// Super-admin sees all sites across all analytics views.
$dashboardSvc->asSuperAdmin($context->isSuperAdmin);

// Expose context to layout views (for super-admin nav, etc.).
$GLOBALS['__statio_request_context'] = $context;

// ---- Controllers ---------------------------------------------------------
$collectCtrl = new CollectController($collectService);
$authCtrl    = new AuthController($authService, $context, $rateRepo, new IpMasker());
$siteCtrl    = new SiteController($siteMgmt, $context, $authMw, $siteRepo, $tokens);
$teamCtrl    = new TeamController($inviteSvc, $inviteRepo, $siteRepo, $auditRepo, $context, new IpMasker());
$inviteCtrl  = new InviteController($inviteSvc, $rateRepo, new IpMasker(), $context);
$ingestCtrl  = new IngestController($ingestSvc);
$checkoutCtrl = new CheckoutController($checkoutSvc);
$leadIngestCtrl = new LeadIngestController($leadIngestSvc);
$externalLeadInboxCtrl = new \Statio\Server\Controllers\ExternalLeadInboxController($externalLeadInboxSvc);
$bearerMw    = new \Statio\Server\Middleware\BearerAuthMiddleware($tokenRepo, $userRepo, $context);
$siteApiCtrl = new \Statio\Server\Controllers\Api\SiteApiController($dashboardSvc, $siteRepo, $context, $pdo);
$mcpCtrl     = new \Statio\Server\Controllers\Api\McpController($dashboardSvc, $siteRepo, $context, $logger);
$adminCtrl   = new \Statio\Server\Controllers\AdminController(
    $pdo, $userRepo, $siteRepo, $tokenRepo, $auditRepo, $authMw, $context,
);

// ---- Routes --------------------------------------------------------------
$router = new Router();

// Public collector API
$router->post('/api/collect',  fn() => $collectCtrl->collect());
$router->post('/api/event',    fn() => $collectCtrl->event());
$router->post('/api/behavior', fn() => $collectCtrl->behavior());
$router->post('/api/checkout', fn() => $checkoutCtrl->handle());
$router->post('/api/ingest/server', fn() => $ingestCtrl->handle());
$router->post('/api/leads',         fn() => $leadIngestCtrl->handle());
$router->post('/api/leads/inbox',   fn() => $externalLeadInboxCtrl->handle());

// Health
$router->get('/healthz', function () use ($pdo): void {
    header('Content-Type: application/json');
    try {
        $pdo->query('SELECT 1');
        echo json_encode(['status' => 'ok', 'ts' => date('c')]);
    } catch (\Throwable) {
        http_response_code(503);
        echo json_encode(['status' => 'error', 'error' => 'db']);
    }
});

// Auth
$router->get ('/login',                fn() => $authCtrl->showLogin());
$router->post('/login',                fn() => $authCtrl->requestLink());
$router->get ('/auth/verify/{token}',  fn(string $t) => $authCtrl->verify($t));
$router->get ('/logout',               fn() => $authCtrl->logout());
$router->post('/logout',               fn() => $authCtrl->logout());

// Sites
$router->get ('/sites',                fn() => $siteCtrl->index());
$router->get ('/sites/new',            fn() => $siteCtrl->newForm());
$router->post('/sites',                fn() => $siteCtrl->create());
$router->get ('/sites/{id}',           fn(string $id) => $siteCtrl->show($id));
$router->post('/sites/{id}/delete',    fn(string $id) => $siteCtrl->delete($id));
$router->post('/sites/{id}/api-secret', fn(string $id) => $siteCtrl->rotateSecret($id));
$router->post('/sites/{id}/notifications', fn(string $id) => $siteCtrl->updateNotifications($id));

// Team management (per-site membership + invites).
$router->get ('/sites/{id}/team', function (string $id) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->index($id);
});
$router->post('/sites/{id}/team/invites', function (string $id) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->sendInvite($id);
});
$router->post('/sites/{id}/team/invites/{inviteId}/revoke', function (string $id, string $inviteId) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->revokeInvite($id, $inviteId);
});
$router->post('/sites/{id}/team/invites/{inviteId}/resend', function (string $id, string $inviteId) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->resendInvite($id, $inviteId);
});
$router->post('/sites/{id}/team/members/{userId}/remove', function (string $id, string $userId) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->removeMember($id, $userId);
});
$router->post('/sites/{id}/team/members/{userId}/role', function (string $id, string $userId) use ($authMw, $teamCtrl): void {
    $authMw->requireAuth();
    $teamCtrl->changeRole($id, $userId);
});

// Public invite accept / unsubscribe endpoints. No auth required; the
// token IS the credential.
$router->get ('/invite/accept/{token}',          fn(string $t) => $inviteCtrl->accept($t));
$router->post('/invite/accept/{token}/confirm',  fn(string $t) => $inviteCtrl->confirmSwitch($t));
$router->get ('/invite/block',                   fn() => $inviteCtrl->block(false));
$router->post('/invite/block',                   fn() => $inviteCtrl->block(true));

// Account
$router->get('/account', function () use ($authMw, $context, $userRepo): void {
    $authMw->requireAuth();
    $user       = $context->user;
    $ownedSites = $userRepo->ownedSitesCount($context->userId());
    $notice     = $_GET['notice'] ?? null;
    require __DIR__ . '/../dashboard/views/account.php';
});

// ---- PUBLIC JSON API v1 (Bearer token) ---------------------------------
$router->get('/api/v1/sites', function () use ($bearerMw, $siteApiCtrl): void {
    $bearerMw->require();
    $siteApiCtrl->listSites();
});
$router->get('/api/v1/sites/{id}/stats', function (string $id) use ($bearerMw, $siteApiCtrl): void {
    $bearerMw->require();
    $siteApiCtrl->stats($id);
});
$router->get('/api/v1/sites/{id}/events', function (string $id) use ($bearerMw, $siteApiCtrl): void {
    $bearerMw->require();
    $siteApiCtrl->events($id);
});

// MCP (Model Context Protocol) — stateless Streamable HTTP endpoint.
// Same bearer-token auth as /api/v1/*, JSON-RPC 2.0 payload, read-only tools.
$router->post('/mcp', function () use ($bearerMw, $mcpCtrl): void {
    $bearerMw->require();
    $mcpCtrl->handle();
});

// ---- PERSONAL ACCESS TOKENS (cookie-auth'd UI) --------------------------
$router->get('/account/tokens', function () use ($authMw, $context, $tokenRepo): void {
    $authMw->requireAuth();
    $rows       = $tokenRepo->listForUser($context->userId());
    $justMinted = null;
    if (isset($_COOKIE['statio_token_once'])) {
        $justMinted = $_COOKIE['statio_token_once'];
        setcookie('statio_token_once', '', ['expires' => time() - 3600, 'path' => '/account/tokens']);
    }
    $notice = $_GET['notice'] ?? null;
    require __DIR__ . '/../dashboard/views/account-tokens.php';
});

$router->post('/account/tokens', function () use ($authMw, $context, $tokenRepo, $auditRepo): void {
    $authMw->requireAuth();
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '' || strlen($name) > 128) {
        header('Location: /account/tokens?notice=bad_name');
        return;
    }
    [$plain, $prefix, $hash] = $tokenRepo->mintToken();
    $tokenId = $tokenRepo->create($context->userId(), $name, $prefix, $hash);
    $secure = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie('statio_token_once', $plain, [
        'expires'  => time() + 120,
        'path'     => '/account/tokens',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $ip = (new IpMasker())->maskIp(ClientIp::resolve());
    $auditRepo->log($context->userId(), 'token.created', 'pat', (string) $tokenId, ['name' => $name, 'prefix' => $prefix], $ip);
    header('Location: /account/tokens?notice=created');
});

$router->post('/account/tokens/{id}/revoke', function (string $id) use ($authMw, $context, $tokenRepo, $auditRepo): void {
    $authMw->requireAuth();
    $ok = $tokenRepo->revoke($context->userId(), (int) $id);
    if ($ok) {
        $ip = (new IpMasker())->maskIp(ClientIp::resolve());
        $auditRepo->log($context->userId(), 'token.revoked', 'pat', $id, [], $ip);
    }
    header('Location: /account/tokens?notice=revoked');
});

// ---- SUPER-ADMIN: user management --------------------------------------
// All /admin/* routes are gated by AuthMiddleware::requireSuperAdmin() inside
// each controller method. Cookie-only — bearer tokens never grant super-admin
// access (see BearerAuthMiddleware).
$router->get('/admin/users',                            fn() => $adminCtrl->indexUsers());
$router->get('/admin/users/{id}',                       fn(string $id) => $adminCtrl->showUser($id));
$router->post('/admin/users/{id}/tokens',               fn(string $id) => $adminCtrl->issueToken($id));
$router->post('/admin/users/{id}/tokens/{tid}/revoke',  fn(string $id, string $tid) => $adminCtrl->revokeToken($id, $tid));

// ---- 2FA ENROLLMENT ----------------------------------------------------
// Pending enrollment state (secret + recovery codes) travels in a signed
// short-lived cookie so we don't need to bolt a PHP session onto an
// otherwise cookie-based app. HMAC with APP_KEY to block tampering.
$enrollSign = static function (array $payload) use ($appKey): string {
    $body = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $mac  = hash_hmac('sha256', $body, $appKey);
    return $body . '.' . $mac;
};
$enrollVerify = static function (?string $cookie) use ($appKey): ?array {
    if ($cookie === null || !str_contains($cookie, '.')) {
        return null;
    }
    [$body, $mac] = explode('.', $cookie, 2);
    $expected = hash_hmac('sha256', $body, $appKey);
    if (!hash_equals($expected, $mac)) {
        return null;
    }
    $data = json_decode(base64_decode($body) ?: '', true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time()) {
        return null;
    }
    return $data;
};

// GET /account/2fa  -- status / enroll / recovery code management
$router->get('/account/2fa', function () use ($authMw, $context, $totpRepo, $enrollVerify): void {
    $authMw->requireAuth();
    $userId        = $context->userId();
    $enrolled      = $totpRepo->findByUser($userId) !== null;
    $recoveryLeft  = $totpRepo->unusedRecoveryCodeCount($userId);
    $pending       = $enrollVerify($_COOKIE['statio_totp_pending'] ?? null);
    $pendingSecret = $pending['secret'] ?? null;
    $pendingCodes  = $pending['codes'] ?? null;
    $justEnrolled  = null;
    if (isset($_COOKIE['statio_totp_shown'])) {
        $shown = $enrollVerify($_COOKIE['statio_totp_shown']);
        $justEnrolled = $shown['codes'] ?? null;
        setcookie('statio_totp_shown', '', ['expires' => time() - 3600, 'path' => '/']);
    }
    $notice = $_GET['notice'] ?? null;
    $user   = $context->user;
    require __DIR__ . '/../dashboard/views/account-2fa.php';
});

// POST /account/2fa/start  -- fresh secret + recovery codes, stash in cookie
$router->post('/account/2fa/start', function () use ($authMw, $context, $totpRepo, $enrollSign): void {
    $authMw->requireAuth();
    if ($totpRepo->findByUser($context->userId()) !== null) {
        header('Location: /account/2fa?notice=already_enrolled');
        return;
    }
    $payload = [
        'secret' => \Statio\Domain\Totp::generateSecret(),
        'codes'  => \Statio\Domain\Totp::generateRecoveryCodes(10),
        'uid'    => $context->userId(),
        'exp'    => time() + 900,
    ];
    $secure = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie('statio_totp_pending', $enrollSign($payload), [
        'expires'  => time() + 900,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    header('Location: /account/2fa');
});

// POST /account/2fa/confirm  -- verify first code, commit enrollment
$router->post('/account/2fa/confirm', function () use ($authMw, $context, $totpRepo, $auditRepo, $enrollVerify, $enrollSign): void {
    $authMw->requireAuth();
    $userId = $context->userId();
    $pending = $enrollVerify($_COOKIE['statio_totp_pending'] ?? null);
    $code    = trim((string) ($_POST['code'] ?? ''));
    if ($pending === null || ($pending['uid'] ?? 0) !== $userId) {
        header('Location: /account/2fa?notice=start_first');
        return;
    }
    if (\Statio\Domain\Totp::verify($pending['secret'], $code, 0) === null) {
        header('Location: /account/2fa?notice=bad_code');
        return;
    }
    $totpRepo->enroll($userId, $pending['secret']);
    $totpRepo->replaceRecoveryCodes($userId, $pending['codes']);
    $secure = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie('statio_totp_pending', '', ['expires' => time() - 3600, 'path' => '/']);
    // one-shot cookie to display recovery codes on the next render
    setcookie('statio_totp_shown', $enrollSign([
        'codes' => $pending['codes'],
        'uid'   => $userId,
        'exp'   => time() + 60,
    ]), [
        'expires'  => time() + 60,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $ip = (new IpMasker())->maskIp(ClientIp::resolve());
    $auditRepo->log($userId, 'account.2fa_enabled', 'user', (string) $userId, [], $ip);
    header('Location: /account/2fa?notice=enrolled');
});

// POST /account/2fa/disable  -- drop enrollment + recovery codes
$router->post('/account/2fa/disable', function () use ($authMw, $context, $totpRepo, $auditRepo, $authService, $rateRepo): void {
    $authMw->requireAuth();
    $userId = $context->userId();
    // An open browser is not enough to take the second lock off.
    if ($rateRepo->incrementLogin('u:' . $userId) > 5) {
        header('Location: /account/2fa?notice=rate_limited');
        return;
    }
    if (!$authService->codeFits($userId, trim((string) ($_POST['code'] ?? '')))) {
        header('Location: /account/2fa?notice=bad_code');
        return;
    }
    $totpRepo->disable($userId);
    $ip = (new IpMasker())->maskIp(ClientIp::resolve());
    $auditRepo->log($userId, 'account.2fa_disabled', 'user', (string) $userId, [], $ip);
    header('Location: /account/2fa?notice=disabled');
});

// ---- 2FA CHALLENGE (after magic-link verify) ---------------------------
$router->get('/auth/2fa', function (): void {
    $pending = $_COOKIE[AuthService::PENDING_COOKIE] ?? null;
    $notice  = $_GET['notice'] ?? null;
    if ($pending === null) {
        header('Location: /login');
        return;
    }
    require __DIR__ . '/../dashboard/views/auth/2fa-challenge.php';
});

$router->post('/auth/2fa', function () use ($authService, $totpRepo, $rateRepo): void {
    $pending = $_COOKIE[AuthService::PENDING_COOKIE] ?? null;
    if ($pending === null) {
        header('Location: /login');
        return;
    }
    $row = $totpRepo->findPending($pending);
    if ($row === null) {
        setcookie(AuthService::PENDING_COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
        header('Location: /login?notice=expired');
        return;
    }
    $userId = (int) $row['user_id'];

    // IP-level rate limit mirrors /login -- 10/min per /24.
    // Use ClientIp::resolve() so we bucket on the originating client behind
    // Cloudflare / reverse proxy, not the proxy's own address.
    $ip      = ClientIp::resolve();
    $ipBucket = (new IpMasker())->maskIp($ip);
    if ($ipBucket !== null && $rateRepo->incrementLogin($ipBucket) > 10) {
        header('Location: /auth/2fa?notice=rate_limited');
        return;
    }
    // Per-user rate limit -- defends against an attacker rotating IPs against
    // a single victim's pending cookie. 6-digit TOTP space is 1M; 5 wrong
    // attempts per minute is plenty for a real human fat-fingering the code.
    if ($rateRepo->incrementLogin('u:' . $userId) > 5) {
        header('Location: /auth/2fa?notice=rate_limited');
        return;
    }

    if (!$authService->codeFits($userId, trim((string) ($_POST['code'] ?? '')))) {
        header('Location: /auth/2fa?notice=bad_code');
        return;
    }

    $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
    $result = $authService->completeTwoFactor($pending, $ua, $ip);
    if ($result === null) {
        header('Location: /login?notice=expired');
        return;
    }

    $secure = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie(AuthService::COOKIE_NAME, $result['session_token'], [
        'expires'  => time() + $authService->sessionTtl(),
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
    setcookie(AuthService::PENDING_COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
    header('Location: /app');
});

// GDPR Art. 17: account erasure. CSRF checked at dispatch.
$router->post('/account/delete', function () use ($authMw, $context, $userRepo, $auditRepo): void {
    $authMw->requireAuth();
    $userId = $context->userId();
    if ($userRepo->ownedSitesCount($userId) > 0) {
        header('Location: /account?notice=owns_sites');
        return;
    }
    $ip = (new IpMasker())->maskIp(ClientIp::resolve());
    $auditRepo->log($userId, 'account.deleted', 'user', (string) $userId, [], $ip);
    $userRepo->anonymize($userId);
    setcookie(AuthService::COOKIE_NAME, '', [
        'expires' => time() - 3600,
        'path'    => '/',
    ]);
    header('Location: /?deleted=1');
});

// The admin.
$appCtrl = new \Statio\Server\Controllers\AppController($pdo, $authMw, $context, $siteRepo, $userRepo);
$GLOBALS['__statio_boot'] = static fn(?string $site = null): array => $appCtrl->boot($site, true);
$router->get('/app',                fn() => $appCtrl->shell());
$router->get('/app/data/{report}',  fn(string $report) => $appCtrl->data($report));
$router->get('/app/leads.csv',      fn() => $appCtrl->leadsCsv());
$router->post('/app/settings',      fn() => $appCtrl->saveSettings());

// Where the admin was before 0.19.0.
$oldCtrl = new \Statio\Server\Controllers\OldAddressController($pdo, $authMw, $context, $siteRepo);
$router->get('/dashboard',              fn() => $oldCtrl->view());
$router->get('/dashboard/leads/export.csv', fn() => $oldCtrl->view('export.csv'));
$router->get('/dashboard/leads/{id}',   fn(string $id) => $oldCtrl->one('leads', $id));
$router->get('/dashboard/session/{id}', fn(string $id) => $oldCtrl->one('session', $id));
$router->get('/dashboard/{view}',       fn(string $view) => $oldCtrl->view($view));

// Landing (public)
// The pages that present a public service are there only where it is run as one.
$home = __DIR__ . '/../landing/views/home.php';
if (is_file($home)) {
    $router->get('/', function () use ($home): void { require $home; });
    $router->get('/getting-started', function () use ($appUrl): void { require __DIR__ . '/../landing/views/getting-started.php'; });
} else {
    $router->get('/', function (): void { header('Location: /app'); });
}

// ---- Dispatch ------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

// CORS policy:
//   /api/collect and /api/event MUST accept cross-origin requests (pixel is
//   embedded on customer sites). Wildcard is acceptable ONLY there -- these
//   endpoints require a valid site_guid in the body, so a rogue Origin
//   cannot extract data, only push events for sites it already has the GUID
//   for. No credentials are attached (pixel uses `credentials: "omit"`).
//
//   All other routes (dashboard, auth, sites) must be same-origin. No CORS
//   headers are emitted there, and an OPTIONS preflight for those paths
//   returns 204 without any Allow-Origin header, which browsers treat as
//   "not allowed" -> the actual request is blocked.
$isCollector = ($path === '/api/collect' || $path === '/api/event' || $path === '/api/behavior' || $path === '/api/checkout');

if ($method === 'OPTIONS') {
    if ($isCollector) {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 86400');
    }
    http_response_code(204);
    exit;
}
if ($isCollector) {
    header('Access-Control-Allow-Origin: *');
}

// CSRF check for unsafe methods on non-exempt paths.
if (!$csrf->check($method, $path)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'csrf token invalid or missing']);
    exit;
}

$closedToGuest = $context->isGuestOnly && \Statio\Support\GuestAccess::blocks($path);
if ($closedToGuest || !$router->dispatch($method, $path)) {
    // Generic 404. We deliberately do NOT echo the path back -- that echoed
    // the raw request URL in the response body, which is a minor log-poisoning
    // vector (an attacker can craft a URL that renders odd strings in error
    // dashboards) and a mild enumeration aid. Real path is still in nginx
    // access logs where it belongs.
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'not found']);
}
