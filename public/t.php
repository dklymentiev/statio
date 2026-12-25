<?php

declare(strict_types=1);

// PHP errors go to the log, never into an answer: they carry server paths and turn a failure into a 200.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * Server-side tracking pixel: 1x1 transparent GIF.
 *
 * Tracks visitors that don't execute JavaScript (bots, RSS readers,
 * email clients, text browsers, privacy-hardened setups). Captures:
 *   - IP (truncated to /24 IPv4 or /48 IPv6)
 *   - User-Agent
 *   - Referrer
 *   - Requested URL (from the Referer header — the page that embedded the <img>)
 *
 * Does NOT capture: fingerprints, cookies, localStorage, screen size,
 * UTM params (those require JS). The JS pixel.js is the primary collector;
 * this is the no-JS fallback.
 *
 * Embed alongside pixel.js:
 *   <noscript><img src="https://your-statio-host/t.gif?s=GUID" alt="" width="1" height="1"></noscript>
 *
 * Nginx rewrites /t.gif to /t.php (see nginx.conf).
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../core/Support/helpers.php';

use Statio\Domain\BotScorer;
use Statio\Domain\ClientIp;
use Statio\Domain\IpMasker;
use Statio\Storage\Database;
use Statio\Storage\SiteRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Support\Config;
use Statio\Support\Logger;

// Always serve the GIF, regardless of processing outcome.
// 1x1 transparent GIF (43 bytes).
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

header('Content-Type: image/gif');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');

$envFile = __DIR__ . '/../.env';
$config  = Config::fromEnv(is_readable($envFile) ? $envFile : null);
$logger  = new Logger(__DIR__ . '/../logs/app.log');

try {
    $pdo = Database::connect($config);
} catch (\Throwable) {
    echo $gif;
    exit;
}

// Parse site GUID from query string
$siteGuid = (string) ($_GET['s'] ?? '');
if ($siteGuid === '') {
    echo $gif;
    exit;
}

$appKey   = $config->appKey();
$siteRepo = new SiteRepository($pdo, new \Statio\Domain\SecretBox($appKey), $appKey);
$siteId   = $siteRepo->findIdByGuid($siteGuid);
if ($siteId === null) {
    echo $gif;
    exit;
}

// Extract data from HTTP headers (all we have — no JS payload).
// ClientIp honors proxy headers only when REMOTE_ADDR is in the trusted-
// proxy list -- otherwise we'd accept any spoofed X-Forwarded-For and
// forge identity in visitors / sessions / pageviews via the noscript path.
$ip = ClientIp::resolve();

$ua       = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$referrer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
$ipMasker = new IpMasker();
$ipTrunc  = $ipMasker->truncate($ip);

// Parse the page URL from the Referer header (the page that embedded this <img>)
$pageUrl  = $referrer;
$pagePath = '/';
if ($referrer !== '') {
    $parsed = parse_url($referrer);
    $pagePath = \Statio\Services\CollectService::path($parsed['path'] ?? null) ?? '/';
}

// Referrer of the PAGE (not of this GIF request) is not available server-side
// for <img> loads. We skip it — JS pixel handles referrer tracking.

// Bot scoring: server-side only (no client hints available)
$botScorer = new BotScorer(
    rateSuspicious: $config->int('RATE_SUSPICIOUS', 60),
    rateBlock:      $config->int('RATE_BLOCK', 120),
);

$rateRepo = new RateLimitRepository($pdo);
$rateCount = $rateRepo->increment($ipTrunc);
if ($rateCount >= $config->int('RATE_BLOCK', 120)) {
    echo $gif;
    exit;
}

$botScore = $botScorer->scoreServerOnly($ua, $rateCount);
$isBot    = $botScore >= $config->int('BOT_THRESHOLD', 70);

// Generate ephemeral tokens (no localStorage — this is a stateless hit).
// Prefix "ns-" + 28 chars of SHA256 = 31 chars (fits varchar(64) with room).
$visitorToken = 'ns-' . substr(hash('sha256', $ipTrunc . '|' . $ua . '|' . $siteId), 0, 28);
$sessionToken = 'ns-' . substr(hash('sha256', $ipTrunc . '|' . $ua . '|' . $siteId . '|' . date('Y-m-d-H')), 0, 28);

// Upsert visitor
$stmt = $pdo->prepare("
    INSERT INTO statio.visitors (site_id, visitor_token, first_seen_at, last_seen_at, total_sessions, total_pageviews)
    VALUES (:sid, :tok, NOW(), NOW(), 1, 1)
    ON CONFLICT (site_id, visitor_token) DO UPDATE
      SET last_seen_at = NOW(), total_pageviews = statio.visitors.total_pageviews + 1
    RETURNING id
");
$stmt->execute(['sid' => $siteId, 'tok' => $visitorToken]);
$visitorId = (int) $stmt->fetchColumn();

// Upsert session (1-hour window for noscript — no localStorage TTL)
$stmt = $pdo->prepare("
    INSERT INTO statio.sessions (session_token, visitor_id, site_id, started_at, last_activity_at,
        landing_page, ip_truncated, user_agent, bot_score, is_bot)
    VALUES (:tok, :vid, :sid, NOW(), NOW(), :lp, :ip, :ua, :bs, :ib)
    ON CONFLICT DO NOTHING
    RETURNING id
");
$stmt->execute([
    'tok' => $sessionToken,
    'vid' => $visitorId,
    'sid' => $siteId,
    'lp'  => $pagePath,
    'ip'  => $ipTrunc,
    'ua'  => mb_substr($ua, 0, 512),
    'bs'  => $botScore,
    'ib'  => $isBot ? 'true' : 'false',
]);
$sessionId = $stmt->fetchColumn();

if (!$sessionId) {
    // Session already exists for this hour — look up
    $lookup = $pdo->prepare("SELECT id FROM statio.sessions WHERE session_token = :t AND site_id = :s");
    $lookup->execute(['t' => $sessionToken, 's' => $siteId]);
    $sessionId = (int) $lookup->fetchColumn();
    // Update last_activity
    $pdo->prepare("UPDATE statio.sessions SET last_activity_at = NOW() WHERE id = :id")->execute(['id' => $sessionId]);
}

// Insert pageview
if ($sessionId) {
    $pv = $pdo->prepare("
        INSERT INTO statio.pageviews (session_id, site_id, url, url_path, timestamp)
        VALUES (:ses, :sid, :url, :path, NOW())
    ");
    $pv->execute([
        'ses'  => $sessionId,
        'sid'  => $siteId,
        'url'  => mb_substr($pageUrl, 0, 2048),
        'path' => mb_substr($pagePath, 0, 512),
    ]);
}

$logger->info('collect.noscript', [
    'site' => $siteId,
    'ip'   => $ipTrunc,
    'bot'  => $isBot,
    'score'=> $botScore,
    'path' => $pagePath,
]);

echo $gif;
