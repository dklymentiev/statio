<?php
/** @var array<string,mixed> $user */
/** @var array<int,array{id:string,domain:string,role:string}> $accessibleSites */
/** @var array<int,array<string,mixed>> $tokens */
/** @var string|null $justMinted */
/** @var string|null $notice */
require_once __DIR__ . '/_settings.php';
$title = (string) $user['email'];
$sub = 'User ' . (int) $user['id'] . ', plan ' . $user['plan_tier'] . ', since ' . substr((string) $user['created_at'], 0, 10) . ' by ' . $user['created_via'] . '.';
$back = ['/admin/users', 'Users'];
$one = '/admin/users/' . (int) $user['id'];
$notices = [
    'created' => ['The token is made.'], 'revoked' => ['The token does not work any more.'], 'bad_name' => ['Give the token a name of up to 128 letters.', true], 'bad_scopes' => ['Choose what the token may do.', true],
    'site_not_accessible' => ['This user does not see that site.', true], 'revoke_failed' => ['There is no such token, or it is off already.', true],
];
ob_start();
if ($justMinted !== null && $justMinted !== ''): ?>
<section class="sn-section">
  <h2 class="sn-section__title">The new token</h2>
  <div class="sn-group"><?= code('minted-token', $justMinted) ?><p class="st-once" role="status">Copy it now, it is shown this one time. Send it to the user by a safe way.</p></div>
</section>
<?php endif; ?>
<section class="sn-section">
  <h2 class="sn-section__title">Sites <small><?= count($accessibleSites) ?></small></h2>
  <div class="sn-group">
<?php foreach ($accessibleSites as $s) echo line(e($s['domain']), e($s['role']) . ', ' . e($s['id'])); ?>
<?php if ($accessibleSites === []): ?><p class="sn-empty st-empty">This user sees no sites.</p><?php endif; ?>
  </div>
</section>
<?php if ($accessibleSites !== []): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Make a token for this user</h2>
  <form method="post" action="<?= e($one) ?>/tokens" class="sn-group">
    <?= csrf_field() ?>
    <label class="sn-row st-line"><span class="sn-row__title">What it is for</span><span class="sn-field"><input name="name" required maxlength="128" placeholder="claude-desktop"></span></label>
    <label class="sn-row st-line"><span class="sn-row__title">Site</span><span class="sn-field"><select name="site_id"><option value="">All sites of the user</option><?php foreach ($accessibleSites as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['domain']) ?></option><?php endforeach; ?></select></span></label>
    <label class="sn-row st-line"><span class="sn-row__title">Works for</span><span class="sn-field"><select name="expires_in"><option value="30d">30 days</option><option value="90d">90 days</option><option value="1y" selected>1 year</option><option value="never">No end</option></select></span></label>
    <fieldset class="sn-row st-line"><legend class="st-said">What it may do</legend><span class="sn-row__title" aria-hidden="true">What it may do</span><span class="st-checks"><?php foreach (['read:stats' => 'Read figures', 'read:events' => 'Read events', 'read:keywords' => 'Read keywords', 'write:settings' => 'Change settings', 'write:invites' => 'Invite'] as $scope => $label): ?><label class="st-check"><input type="checkbox" name="scopes[]" value="<?= $scope ?>"<?= in_array($scope, ['read:stats', 'read:events'], true) ? ' checked' : '' ?>><?= $label ?></label><?php endforeach; ?></span></fieldset>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Make a token</button></div>
  </form>
  <p class="st-note">With it a program reads as this user, without signing in.</p>
</section>
<?php endif; ?>
<section class="sn-section">
  <h2 class="sn-section__title">Tokens <small><?= count($tokens) ?></small></h2>
  <div class="sn-group">
<?php foreach ($tokens as $t):
    $scopes = is_array($t['scopes'] ?? '') ? $t['scopes'] : explode(',', trim((string) ($t['scopes'] ?? ''), '{}'));
    $state = $t['revoked_at'] ? 'switched off' : ($t['expires_at'] && strtotime((string) $t['expires_at']) < time() ? 'expired' : 'works' . ($t['expires_at'] ? ' until ' . when($t['expires_at'], true) : ', no end'));
    echo line(e($t['name']), $state . ', stk_' . e($t['prefix']) . '_..., ' . ($t['site_id'] !== null ? 'site ' . e($t['site_id']) : 'all sites') . ', ' . e(implode(', ', array_map(static fn($s): string => trim((string) $s, '" '), $scopes))) . ', made ' . when($t['created_at'], true) . ', ' . ($t['last_used_at'] ? 'last used ' . when($t['last_used_at']) : 'never used'),
        $t['revoked_at'] ? '' : button($one . '/tokens/' . (int) $t['id'] . '/revoke', 'Switch off', 'Switch off ' . $t['name'] . '?', 'Whatever uses this token is refused at once. This cannot be undone.'));
endforeach; ?>
<?php if ($tokens === []): ?><p class="sn-empty st-empty">No tokens yet.</p><?php endif; ?>
  </div>
</section>
<?php
$content = ob_get_clean();
require __DIR__ . '/settings.php';
