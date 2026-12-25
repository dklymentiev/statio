<?php

declare(strict_types=1);

/**
 * Run all SQL migrations in statio/migrations/ (lexically ordered).
 * Records applied migrations in statio.schema_migrations.
 *
 * Usage: docker compose exec app php scripts/migrate.php
 *
 * Convention: migration files must NOT open their own transaction (no BEGIN;
 * or COMMIT; at the top level). The runner wraps every migration in a single
 * transaction so that the schema_migrations INSERT is atomic with the DDL.
 * A migration that commits early breaks this guarantee.
 *
 * The parse-time guard below enforces this for all new migrations. Two
 * historical files (014, 015) predate the rule and are grandfathered; they
 * are tolerated via the inTransaction() checks on commit/rollback.
 */

/**
 * Migrations that predate the BEGIN/COMMIT convention. They carry their own
 * transaction and are already applied on every deployed node, so they cannot
 * be modified. The runner handles them via inTransaction() guards rather than
 * the parse-time guard.
 */
const GRANDFATHERED_MIGRATIONS = [
    '014_outbound_click_host.sql',
    '015_behavior_session_idx.sql',
];

require __DIR__ . '/../vendor/autoload.php';

use Statio\Storage\Database;
use Statio\Support\Config;

$envFile = __DIR__ . '/../.env';
$config  = Config::fromEnv(is_readable($envFile) ? $envFile : null);
$pdo     = Database::connect($config);

$pdo->exec('CREATE SCHEMA IF NOT EXISTS statio');
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS statio.schema_migrations (
        name TEXT PRIMARY KEY,
        applied_at TIMESTAMPTZ DEFAULT NOW()
     )'
);

$files = glob(__DIR__ . '/../migrations/*.sql') ?: [];
sort($files);

foreach ($files as $file) {
    $name = basename($file);
    $stmt = $pdo->prepare('SELECT 1 FROM statio.schema_migrations WHERE name = :n');
    $stmt->execute(['n' => $name]);
    if ($stmt->fetchColumn()) {
        echo "[=] {$name} (already applied)\n";
        continue;
    }

    echo "[*] applying {$name}\n";
    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "cannot read {$file}\n");
        exit(1);
    }

    // Parse-time guard: reject any migration that opens its own transaction.
    // Grandfathered files (014, 015) predate this rule and are exempt; the
    // inTransaction() guards below handle them at runtime instead.
    if (!in_array($name, GRANDFATHERED_MIGRATIONS, true) && preg_match('/^BEGIN\b/im', $sql)) {
        fwrite(STDERR, "[!] {$name}: migration opens its own transaction. " .
            "Remove BEGIN/COMMIT and let the runner manage it.\n");
        exit(1);
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);
        $pdo->prepare('INSERT INTO statio.schema_migrations (name) VALUES (:n)')
            ->execute(['n' => $name]);
        // A grandfathered migration that carries its own COMMIT will have
        // ended the runner's transaction already. Skip our commit in that case
        // so we do not throw "There is no active transaction".
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
        echo "[+] {$name}\n";
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[!] {$name} failed: {$e->getMessage()}\n");
        exit(1);
    }
}

echo "migrations complete\n";
