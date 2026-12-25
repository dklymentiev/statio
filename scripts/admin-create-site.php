<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../core/Support/helpers.php';

use Statio\Domain\SecretBox;
use Statio\Domain\TokenGenerator;
use Statio\Services\SiteManagementService;
use Statio\Storage\Database;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;
use Statio\Support\Logger;

$domain = $argv[1] ?? '';
$name   = $argv[2] ?? null;
$owner  = (int) ($argv[3] ?? 0);
$out    = $argv[4] ?? '';

if ($domain === '' || $owner === 0 || $out === '') {
    fwrite(STDERR, "Usage: php admin-create-site.php <domain> <name> <user_id> <out_path>\n");
    exit(1);
}

$config    = Config::fromEnv(__DIR__ . '/../.env');
$logger    = new Logger(__DIR__ . '/../logs/admin-cli.log');
$pdo       = Database::connect($config);
$appKey    = $config->appKey();
$secretBox = new SecretBox($appKey);
$siteRepo  = new SiteRepository($pdo, $secretBox, $appKey);
$tokens    = new TokenGenerator();
$appUrl    = $config->required('APP_URL');

$svc = new SiteManagementService($siteRepo, $tokens, $logger, $appUrl);
$site = $svc->create($owner, $domain, $name);

$apiSecret = $tokens->generate(32);
$siteRepo->setApiSecret($site['id'], $apiSecret);

$leadsEndpoint = rtrim($appUrl, '/') . '/api/leads';
$payload = "STATIO_SITE_GUID=" . $site['guid'] . "\n"
         . "STATIO_API_SECRET=" . $apiSecret . "\n"
         . "STATIO_LEADS_ENDPOINT=" . $leadsEndpoint . "\n";
file_put_contents($out, $payload);
chmod($out, 0600);

fwrite(STDOUT, "site_id=" . $site['id'] . "\n");
fwrite(STDOUT, "domain=" . $site['domain'] . "\n");
fwrite(STDOUT, "wrote vars to " . $out . "\n");
