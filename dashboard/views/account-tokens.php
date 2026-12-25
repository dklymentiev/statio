<?php
/** @var array $rows */
/** @var string|null $justMinted */
/** @var string|null $notice */
require_once __DIR__ . '/_settings.php';
$title = 'API tokens';
$sub = 'With a token a script or an AI assistant reads the same figures as you do.';
$back = ['/account', 'Account'];
$notices = ['created' => ['The token is made.'], 'revoked' => ['The token does not work any more.'], 'bad_name' => ['Give the token a short name, like laptop or claude-desktop.', true]];
ob_start();
if ($justMinted !== null): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Your new token</h2>
  <div class="sn-group"><?= code('minted-token', $justMinted) ?><p class="st-once" role="status">Copy it now, it is shown this one time. Send it in the header Authorization: Bearer to /api/v1.</p></div>
</section>
<?php endif; ?>
<section class="sn-section">
  <h2 class="sn-section__title">Make a token</h2>
  <form method="post" action="/account/tokens" class="sn-group">
    <?= csrf_field() ?>
    <label class="sn-row st-line"><span class="sn-row__title">What it is for</span><span class="sn-field"><input name="name" required maxlength="128" placeholder="claude-desktop"></span></label>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Make a token</button></div>
  </form>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">Your tokens <small><?= count($rows) ?></small></h2>
  <div class="sn-group">
<?php foreach ($rows as $r):
    $state = $r['revoked_at'] ? 'switched off' : ($r['expires_at'] && strtotime((string) $r['expires_at']) < time() ? 'expired' : 'works');
    echo line(e($r['name']), $state . ', stk_' . e($r['prefix']) . '_..., made ' . when($r['created_at'], true) . ', ' . ($r['last_used_at'] ? 'last used ' . when($r['last_used_at']) : 'never used'),
        $r['revoked_at'] ? '' : button('/account/tokens/' . (int) $r['id'] . '/revoke', 'Switch off', 'Switch off ' . $r['name'] . '?', 'Whatever uses this token is refused at once. This cannot be undone.'));
endforeach; ?>
<?php if ($rows === []): ?><p class="sn-empty st-empty">No tokens yet.</p><?php endif; ?>
  </div>
</section>
<?php
$content = ob_get_clean();
require __DIR__ . '/settings.php';
