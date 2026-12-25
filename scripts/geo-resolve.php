<?php

declare(strict_types=1);

/**
 * Fill sessions.ip_country / ip_region / ip_city from the local geo database.
 *
 * Resolution deliberately does NOT happen while the visitor is being recorded.
 * The ingest path stays free of the 125 MB database and of every failure mode
 * that comes with a file on disk: a missing, half-downloaded or corrupt MMDB
 * can cost a country flag here, and it can never cost a pageview. The same
 * decision is what lets one piece of code serve both jobs below.
 *
 * Modes:
 *   (default)   Incremental. Takes GEOIP_BATCH unresolved sessions, newest
 *               first, and resolves them. Meant for cron; the newest-first
 *               order means a visit gets its city within one cron interval
 *               while the backlog drains behind it.
 *   --all       Backfill. Resolves every distinct network in the backlog once
 *               and applies the result in a single UPDATE. Many visits share a network,
 *               so this is seconds, not hours -- do not reach
 *               for --batch to "make it safer", the join is the cheap part.
 *   --status    Coverage per site plus the age of the database file. Read-only.
 *
 * A row is claimed by stamping geo_resolved_at, which is why that column exists
 * separately from the three value columns: an address the database does not
 * know must leave the queue, or every run re-reads the same unresolvable rows
 * and the backlog never drains.
 *
 * Usage:
 *   docker compose exec app php scripts/geo-resolve.php
 *   docker compose exec app php scripts/geo-resolve.php --all
 *   docker compose exec app php scripts/geo-resolve.php --status
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Domain\GeoResolver;
use Statio\Storage\Database;
use Statio\Support\Config;
use Statio\Support\Logger;

$envFile = __DIR__ . '/../.env';
$config  = Config::fromEnv(is_readable($envFile) ? $envFile : null);
$logger  = new Logger();

$mode = 'incremental';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--all')    { $mode = 'all'; }
    if ($arg === '--status') { $mode = 'status'; }
}

// A relative GEOIP_DB_PATH is resolved against the app root, not the working
// directory: supervisord and cron both start this script from somewhere else,
// and a path that silently means two different things is worse than no default.
$appRoot   = dirname(__DIR__);
$configured = $config->get('GEOIP_DB_PATH') ?: 'data/geo/dbip-city-lite.mmdb';
$dbPath    = str_starts_with($configured, '/') ? $configured : $appRoot . '/' . $configured;
$batch  = max(1, $config->int('GEOIP_BATCH', 100));
$geo    = new GeoResolver($dbPath);

try {
    $pdo = Database::connect($config);
} catch (\Throwable $e) {
    $logger->error('geo.db_connect_failed', ['error' => $e->getMessage()]);
    exit(1);
}

if ($mode === 'status') {
    exit(printStatus($pdo, $geo, $dbPath));
}

if (!$config->bool('GEOIP_ENABLED', true)) {
    $logger->info('geo.disabled', ['reason' => 'GEOIP_ENABLED is false']);
    exit(0);
}

// A missing database is a normal state, not a failure: a fresh install has not
// downloaded one yet. Say so once and leave, exit 0, so cron does not mail.
if (!$geo->isAvailable()) {
    $logger->warn('geo.database_unavailable', [
        'path'   => $dbPath,
        'reason' => $geo->failure(),
        'hint'   => 'run scripts/geo-update-db.sh to fetch it',
    ]);
    exit(0);
}

// Two runs at once would hand the same rows to both. Single-host, single file.
$lockPath = dirname($dbPath) . '/.geo-resolve.lock';
@mkdir(dirname($lockPath), 0775, true);
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $logger->info('geo.already_running', ['lock' => $lockPath]);
    exit(0);
}

$started = microtime(true);

try {
    $stats = $mode === 'all'
        ? backfillAll($pdo, $geo)
        : resolveBatch($pdo, $geo, $batch);
} catch (\Throwable $e) {
    $logger->error('geo.run_failed', ['mode' => $mode, 'error' => $e->getMessage()]);
    flock($lock, LOCK_UN);
    exit(1);
}

$stats['mode']        = $mode;
$stats['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
$stats['db_age_days'] = $geo->ageInDays();

$logger->info('geo.run_complete', $stats);

// DB-IP publishes monthly. Past 40 days the refresh has stopped working and
// the data is quietly drifting, which is exactly the failure that hides.
if (($stats['db_age_days'] ?? 0) > 40) {
    $logger->warn('geo.database_stale', [
        'age_days' => $stats['db_age_days'],
        'path'     => $dbPath,
    ]);
}

flock($lock, LOCK_UN);
exit(0);

// ---------------------------------------------------------------------------

/**
 * Incremental pass: newest unresolved sessions first.
 *
 * @return array{claimed:int, resolved:int, unresolved:int}
 */
function resolveBatch(PDO $pdo, GeoResolver $geo, int $batch): array
{
    $select = $pdo->prepare(
        'SELECT id, host(ip_truncated) AS net
           FROM statio.sessions
          WHERE geo_resolved_at IS NULL
          ORDER BY started_at DESC
          LIMIT :batch'
    );
    $select->bindValue(':batch', $batch, PDO::PARAM_INT);
    $select->execute();
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);

    if ($rows === []) {
        return ['claimed' => 0, 'resolved' => 0, 'unresolved' => 0];
    }

    $update = $pdo->prepare(
        'UPDATE statio.sessions
            SET ip_country = :country, ip_region = :region, ip_city = :city,
                geo_resolved_at = now()
          WHERE id = :id'
    );

    $resolved = 0;
    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $hit = $geo->lookup($row['net']);
            if ($hit['country'] !== null) {
                $resolved++;
            }
            $update->execute([
                ':country' => $hit['country'],
                ':region'  => $hit['region'],
                ':city'    => $hit['city'],
                ':id'      => $row['id'],
            ]);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return [
        'claimed'    => count($rows),
        'resolved'   => $resolved,
        'unresolved' => count($rows) - $resolved,
    ];
}

/**
 * Backfill: resolve each distinct network once, then one join.
 *
 * Many visits share a network, so per-row lookups would do the same work over and over. The temp table lives for the connection only.
 *
 * @return array{networks:int, networks_resolved:int, rows_updated:int}
 */
function backfillAll(PDO $pdo, GeoResolver $geo): array
{
    $nets = $pdo->query(
        'SELECT DISTINCT host(ip_truncated) AS net
           FROM statio.sessions
          WHERE geo_resolved_at IS NULL
            AND ip_truncated IS NOT NULL'
    )->fetchAll(PDO::FETCH_COLUMN);

    $pdo->exec('CREATE TEMP TABLE geo_map (net inet PRIMARY KEY, cc text, region text, city text)');

    $resolvedNets = 0;
    if ($nets !== []) {
        $insert = $pdo->prepare('INSERT INTO geo_map (net, cc, region, city) VALUES (?, ?, ?, ?)');
        $pdo->beginTransaction();
        try {
            foreach ($nets as $net) {
                $hit = $geo->lookup($net);
                if ($hit['country'] !== null) {
                    $resolvedNets++;
                }
                $insert->execute([$net, $hit['country'], $hit['region'], $hit['city']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    $pdo->exec('ANALYZE geo_map');

    // Rows with no ip_truncated at all get stamped too, otherwise they sit in
    // the queue forever with nothing to look up.
    $updated = $pdo->exec(
        'UPDATE statio.sessions s
            SET ip_country = g.cc, ip_region = g.region, ip_city = g.city,
                geo_resolved_at = now()
           FROM geo_map g
          WHERE s.ip_truncated = g.net
            AND s.geo_resolved_at IS NULL'
    );

    $orphans = $pdo->exec(
        'UPDATE statio.sessions
            SET geo_resolved_at = now()
          WHERE geo_resolved_at IS NULL
            AND ip_truncated IS NULL'
    );

    $pdo->exec('DROP TABLE IF EXISTS geo_map');

    return [
        'networks'          => count($nets),
        'networks_resolved' => $resolvedNets,
        'rows_updated'      => (int) $updated + (int) $orphans,
    ];
}

/** Coverage per site and the age of the file. Answers "is this actually working". */
function printStatus(PDO $pdo, GeoResolver $geo, string $dbPath): int
{
    $age = $geo->ageInDays();
    printf("database : %s\n", $dbPath);
    printf("state    : %s\n", $geo->isAvailable() ? 'ok' : ('UNAVAILABLE -- ' . $geo->failure()));
    printf("age      : %s\n", $age === null ? 'n/a' : "{$age} days" . ($age > 40 ? '  STALE' : ''));

    $totals = $pdo->query(
        'SELECT count(*) AS total,
                count(geo_resolved_at) AS looked_at,
                count(ip_country) AS with_country,
                count(ip_city) AS with_city
           FROM statio.sessions'
    )->fetch(PDO::FETCH_ASSOC);

    printf(
        "\nsessions : %d total, %d looked at, %d with country, %d with city\n",
        $totals['total'],
        $totals['looked_at'],
        $totals['with_country'],
        $totals['with_city'],
    );

    $perSite = $pdo->query(
        'SELECT si.domain,
                count(*) AS total,
                count(s.ip_country) AS with_country,
                count(*) FILTER (WHERE s.geo_resolved_at IS NULL) AS pending
           FROM statio.sessions s
           JOIN statio.sites si ON si.id = s.site_id
          GROUP BY si.domain
          ORDER BY count(*) DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    printf("\n%-34s %8s %8s %8s %7s\n", 'site', 'total', 'country', 'pending', 'cover');
    foreach ($perSite as $r) {
        $cover = $r['total'] > 0 ? (100 * $r['with_country'] / $r['total']) : 0;
        printf(
            "%-34s %8d %8d %8d %6.1f%%\n",
            $r['domain'],
            $r['total'],
            $r['with_country'],
            $r['pending'],
            $cover,
        );
    }

    return 0;
}
