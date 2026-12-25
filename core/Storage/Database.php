<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;
use Statio\Support\Config;

/**
 * PDO factory. Fail-fast on missing config. Sets search_path to statio.
 */
final class Database
{
    public static function connect(Config $config): PDO
    {
        $host = $config->required('DB_HOST');
        $port = $config->int('DB_PORT', 5432);
        $name = $config->required('DB_NAME');
        $user = $config->required('DB_USER');
        $pass = $config->required('DB_PASS');

        // jit: compiling a report's query took Postgres longer than running it.
        $dsn = "pgsql:host={$host};port={$port};dbname={$name};options='--search_path=statio,public --jit=off'";

        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        return $pdo;
    }
}
