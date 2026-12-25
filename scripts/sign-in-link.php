<?php

declare(strict_types=1);

/**
 * Prints a link that signs a person in: for the first sign-in, and for a server without mail.
 * Links are never written to the logs, so whoever can run this has the server anyway.
 *
 *   docker compose exec app php scripts/sign-in-link.php you@example.com
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Domain\TokenGenerator;
use Statio\Storage\Database;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\UserRepository;
use Statio\Support\Config;

$email = strtolower(trim($argv[1] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php scripts/sign-in-link.php you@example.com\n");
    exit(1);
}

$env    = __DIR__ . '/../.env';
$config = Config::fromEnv(is_readable($env) ? $env : null);
$appUrl = $config->required('APP_URL');
$pdo    = Database::connect($config);

// With STATIO_CLOSED_SIGNUP a link opens only for somebody who is known already.
$users = new UserRepository($pdo);
if ($users->findByEmail($email) === null) {
    $users->createByEmail($email);
}
$token = (new TokenGenerator())->generate();
(new MagicLinkRepository($pdo))->create($token, $email, 900);

echo rtrim($appUrl, '/') . '/auth/verify/' . $token . "\n";
fwrite(STDERR, "Works once, for 15 minutes.\n");
