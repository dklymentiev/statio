<?php

declare(strict_types=1);

/**
 * Ensure monthly partitions exist for the next 12 months on all
 * range-partitioned tables. Safe to run repeatedly (CREATE IF NOT EXISTS).
 *
 * Designed to run:
 *   - Once at container boot (before PHP-FPM accepts traffic)
 *   - Monthly via supervisord cron or external scheduler
 *   - Manually: docker compose exec app php scripts/ensure-partitions.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Support\Config;
use Statio\Storage\Database;

$envFile = __DIR__ . '/../.env';
$config  = Config::fromEnv(is_readable($envFile) ? $envFile : null);

try {
    $pdo = Database::connect($config);
} catch (\Throwable $e) {
    fprintf(STDERR, "[ensure-partitions] DB connect failed: %s\n", $e->getMessage());
    exit(1);
}

$tables = ['pageviews', 'events', 'behavior'];

$now   = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$month = new DateTimeImmutable($now->format('Y-m-01'), new DateTimeZone('UTC'));

$created = 0;
for ($i = 0; $i < 12; $i++) {
    $start = $month->modify("+{$i} months");
    $end   = $start->modify('+1 month');
    $suffix = $start->format('Y_m');

    foreach ($tables as $table) {
        $partName = "statio.{$table}_{$suffix}";
        $sql = sprintf(
            "CREATE TABLE IF NOT EXISTS %s PARTITION OF statio.%s FOR VALUES FROM ('%s') TO ('%s')",
            $partName,
            $table,
            $start->format('Y-m-d'),
            $end->format('Y-m-d'),
        );
        try {
            $pdo->exec($sql);
            $created++;
        } catch (\PDOException $e) {
            // Partition already exists or overlaps — safe to ignore
            if (str_contains($e->getMessage(), 'already exists') || str_contains($e->getMessage(), 'overlap')) {
                continue;
            }
            fprintf(STDERR, "[ensure-partitions] %s: %s\n", $partName, $e->getMessage());
        }
    }
}

printf("[ensure-partitions] checked %d table-months (%s → %s)\n",
    $created,
    $month->format('Y-m'),
    $month->modify('+11 months')->format('Y-m'),
);
