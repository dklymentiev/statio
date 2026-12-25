<?php

declare(strict_types=1);

/**
 * Hourly cleanup of expired/old rows. Run by supervisord [program:cleanup]
 * on an hourly sleep loop; every iteration touches each of the tables
 * below once, swallows errors per-table so one failure doesn't stop the
 * others, and logs via the standard Logger.
 *
 * Tables cleaned:
 *   - magic_links          (expired, unused)
 *   - auth_sessions        (expired)
 *   - rate_limits          (minute-buckets older than 10 min)
 *   - login_attempts       (same)
 *   - ingest_replay_cache  (past expires_at)
 *   - ingest_counters      (older than 45 days)
 *   - site_invites         (expired + unaccepted, > 30 days after expiry)
 *   - auth_pending_2fa     (expired -- partial auth state, 5-min TTL)
 *   - audit_events         (older than 2 years -- documented retention)
 * And logs/*.log over 20 MB start anew; the one before stays as *.log.1.
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Storage\AuthSessionRepository;
use Statio\Storage\Database;
use Statio\Storage\IngestCounters;
use Statio\Storage\IngestReplayCache;
use Statio\Storage\InviteRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\TotpRepository;
use Statio\Support\Config;
use Statio\Support\Logger;

$config = Config::fromEnv(__DIR__ . '/../.env');
$logger = new Logger(__DIR__ . '/../logs/cleanup.log');
$pdo    = Database::connect($config);

$tasks = [
    'magic_links' => static function () use ($pdo): int {
        $s = $pdo->prepare('DELETE FROM statio.magic_links WHERE expires_at < NOW()');
        $s->execute();
        return $s->rowCount();
    },
    'auth_sessions' => static function () use ($pdo): int {
        // AuthSessionRepository doesn't expose a bulk purge; call directly.
        $s = $pdo->prepare('DELETE FROM statio.auth_sessions WHERE expires_at < NOW()');
        $s->execute();
        return $s->rowCount();
    },
    'rate_limits' => static function () use ($pdo): int {
        return (new RateLimitRepository($pdo))->cleanOlderThan(10);
    },
    'login_attempts' => static function () use ($pdo): int {
        $s = $pdo->prepare("DELETE FROM statio.login_attempts
                             WHERE minute_key < NOW() - INTERVAL '10 minutes'");
        $s->execute();
        return $s->rowCount();
    },
    'ingest_replay_cache' => static function () use ($pdo): int {
        return (new IngestReplayCache($pdo))->cleanExpired();
    },
    'ingest_counters' => static function () use ($pdo): int {
        return (new IngestCounters($pdo))->cleanOlderThan(45);
    },
    'site_invites' => static function () use ($pdo): int {
        return (new InviteRepository($pdo))->cleanExpired(30);
    },
    'auth_pending_2fa' => static function () use ($pdo, $config): int {
        // SecretBox is unused by cleanExpiredPending() but the constructor
        // requires it. Pass APP_KEY through; cleanup never decrypts anything.
        $box = new \Statio\Domain\SecretBox($config->appKey());
        return (new TotpRepository($pdo, $box))->cleanExpiredPending();
    },
    'audit_events' => static function () use ($pdo): int {
        $s = $pdo->prepare("DELETE FROM statio.audit_events
                             WHERE created_at < NOW() - INTERVAL '2 years'");
        $s->execute();
        return $s->rowCount();
    },
];

$tasks['logs'] = static function (): int {
    $big = array_filter(glob(__DIR__ . '/../logs/*.log') ?: [], static fn(string $f): bool => filesize($f) > 20 * 1024 * 1024);
    foreach ($big as $f) {
        // Copied and emptied, not renamed: nginx and php-fpm keep the file open.
        if (copy($f, $f . '.1')) file_put_contents($f, '');
    }
    return count($big);
};

foreach ($tasks as $name => $fn) {
    try {
        $n = $fn();
        $logger->info('cleanup.ok', ['table' => $name, 'rows' => $n]);
    } catch (\Throwable $e) {
        $logger->error('cleanup.fail', ['table' => $name, 'error' => $e->getMessage()]);
    }
}
