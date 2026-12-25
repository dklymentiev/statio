<?php

declare(strict_types=1);

/**
 * Network, device, source, channel and label of visits, new and past. Runs every few minutes next to geo-resolve.php.
 *
 *   php scripts/visit-enrich.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Domain\Network;
use Statio\Services\VisitEnricher;
use Statio\Storage\Database;
use Statio\Support\Config;
use Statio\Support\Logger;

$env      = __DIR__ . '/../.env';
$config   = Config::fromEnv(is_readable($env) ? $env : null);
$logger   = new Logger();
$path     = $config->get('ASN_DB_PATH') ?: 'data/geo/dbip-asn-lite.mmdb';
$network  = new Network(str_starts_with($path, '/') ? $path : dirname(__DIR__) . '/' . $path);
$enricher = new VisitEnricher(Database::connect($config));
$started  = microtime(true);

$done = ['devices' => $enricher->devices()];
if ($network->isAvailable()) {
    $done['networks'] = $enricher->networks($network->lookup(...));
} else {
    // Normal on a fresh install: the visits wait until the file is there.
    $logger->warn('enrich.network_file_missing', ['path' => $path, 'hint' => 'run scripts/geo-update-db.sh']);
}
$done['sources'] = $enricher->sources();
$done['channels'] = $enricher->channels();
$done['repeats'] = $enricher->repeats();
$done['labels'] = $enricher->labels();
if (array_sum($done) > 0) {
    $logger->info('enrich.done', $done + ['duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
}
