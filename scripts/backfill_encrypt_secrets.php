<?php

declare(strict_types=1);

/**
 * One-shot backfill that walks every row holding a plaintext secret and
 * populates the corresponding encrypted column (and lookup-hash for sites)
 * using SecretBox / HMAC under the live APP_KEY.
 *
 * Run order in the deploy:
 *   1. apply migrations/011_encrypt_secrets_at_rest.sql
 *   2. restart app container with the new code (writes encrypted-only)
 *   3. RUN THIS SCRIPT
 *   4. apply migrations/012_drop_plaintext_secrets.sql (when ready)
 *
 * Idempotent: skips rows that already have the encrypted column populated,
 * so it is safe to re-run after partial failure or after rotating APP_KEY
 * (rotating APP_KEY invalidates the existing envelopes -- you would need to
 * decrypt-with-old-key + re-encrypt-with-new-key, which this script does not
 * do; see SECURITY.md for the rotation playbook).
 *
 * Reads APP_KEY from .env via Config, so runs identically to the app.
 */

require __DIR__ . '/../vendor/autoload.php';

use Statio\Domain\SecretBox;
use Statio\Storage\Database;
use Statio\Support\Config;

$config = Config::fromEnv(__DIR__ . '/../.env');
$pdo    = Database::connect($config);
$appKey = $config->appKey();
$box    = new SecretBox($appKey);

$dryRun = in_array('--dry-run', $argv, true);

echo "[backfill] start " . date('c') . ($dryRun ? " (DRY RUN)\n" : "\n");

/* -------- TOTP user_totp.secret_base32 -> secret_encrypted ----------- */

$rows = $pdo->query(
    "SELECT user_id, secret_base32
       FROM statio.user_totp
      WHERE secret_encrypted IS NULL
        AND secret_base32 IS NOT NULL
        AND secret_base32 <> ''"
)->fetchAll(PDO::FETCH_ASSOC);

echo "[totp] " . count($rows) . " row(s) to encrypt\n";

$update = $pdo->prepare(
    "UPDATE statio.user_totp
        SET secret_encrypted = :e,
            secret_base32    = ''
      WHERE user_id = :u
        AND secret_encrypted IS NULL"
);

foreach ($rows as $r) {
    $envelope = $box->encrypt((string) $r['secret_base32']);
    if ($dryRun) {
        echo "  [totp] user_id={$r['user_id']} -> envelope " . strlen($envelope) . " bytes\n";
        continue;
    }
    $update->execute(['e' => $envelope, 'u' => (int) $r['user_id']]);
    echo "  [totp] user_id={$r['user_id']} encrypted\n";
}

/* -------- sites.api_secret_hash -> api_secret_encrypted + lookup ----- */

$rows = $pdo->query(
    "SELECT id, api_secret_hash, api_secret_previous_hash, api_secret_previous_expires_at
       FROM statio.sites
      WHERE (api_secret_hash IS NOT NULL AND api_secret_hash <> ''
             AND api_secret_encrypted IS NULL)
         OR (api_secret_previous_hash IS NOT NULL AND api_secret_previous_hash <> ''
             AND api_secret_previous_encrypted IS NULL
             AND api_secret_previous_expires_at IS NOT NULL
             AND api_secret_previous_expires_at > NOW())"
)->fetchAll(PDO::FETCH_ASSOC);

echo "[sites] " . count($rows) . " row(s) needing encryption pass\n";

$update = $pdo->prepare(
    "UPDATE statio.sites
        SET api_secret_encrypted             = COALESCE(:cur_e,  api_secret_encrypted),
            api_secret_lookup_hash           = COALESCE(:cur_lh, api_secret_lookup_hash),
            api_secret_previous_encrypted    = COALESCE(:prv_e,  api_secret_previous_encrypted),
            api_secret_previous_lookup_hash  = COALESCE(:prv_lh, api_secret_previous_lookup_hash),
            api_secret_hash                  = CASE WHEN :clear_cur::int = 1 THEN '' ELSE api_secret_hash END,
            api_secret_previous_hash         = CASE WHEN :clear_prv::int = 1 THEN '' ELSE api_secret_previous_hash END
      WHERE id = :id"
);

foreach ($rows as $r) {
    $params = [
        'cur_e'     => null,
        'cur_lh'    => null,
        'prv_e'     => null,
        'prv_lh'    => null,
        'clear_cur' => 0,
        'clear_prv' => 0,
        'id'        => $r['id'],
    ];
    $msg = "  [site] id={$r['id']}";

    if (!empty($r['api_secret_hash'])) {
        $plain = (string) $r['api_secret_hash'];
        $params['cur_e']     = $box->encrypt($plain);
        $params['cur_lh']    = hash_hmac('sha256', $plain, $appKey);
        $params['clear_cur'] = 1;
        $msg .= " current[ok]";
    }

    if (!empty($r['api_secret_previous_hash'])
        && !empty($r['api_secret_previous_expires_at'])
        && strtotime((string) $r['api_secret_previous_expires_at']) > time()
    ) {
        $plain = (string) $r['api_secret_previous_hash'];
        $params['prv_e']     = $box->encrypt($plain);
        $params['prv_lh']    = hash_hmac('sha256', $plain, $appKey);
        $params['clear_prv'] = 1;
        $msg .= " previous[ok]";
    }

    if ($dryRun) {
        echo $msg . " (dry-run)\n";
        continue;
    }
    $update->execute($params);
    echo $msg . "\n";
}

echo "[backfill] done " . date('c') . "\n";
