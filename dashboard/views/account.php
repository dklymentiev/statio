<?php
/** @var array<string,mixed> $user */
/** @var int $ownedSites */
/** @var string|null $notice */
require_once __DIR__ . '/_settings.php';
$title = 'Settings';
$tab = 'account';
$sub = (string) $user['email'];
$own = $ownedSites . ($ownedSites === 1 ? ' site' : ' sites');
$notices = ['owns_sites' => ["You still own {$own}. Delete them first, then the account.", true]];
$guest = (bool) ($GLOBALS['__statio_request_context'] ?? null)?->isGuestOnly;
$zones = [];
foreach (DateTimeZone::listIdentifiers() as $name) {
    $parts = explode('/', $name);
    $zones[count($parts) > 1 ? $parts[0] : 'World'][$name] = str_replace('_', ' ', (string) end($parts)) . ', UTC' . ($name === 'UTC' ? '' : (new DateTimeImmutable('now', new DateTimeZone($name)))->format('P'));
}
ob_start(); ?>
<section class="sn-section">
  <h2 class="sn-section__title">You</h2>
  <div class="sn-group"><dl class="st-facts"><dt>Email</dt><dd><?= e($user['email']) ?></dd><dt>Plan</dt><dd><?= e($user['plan_tier'] ?? 'free') ?></dd><dt>Joined</dt><dd><?= when($user['created_at'], true) ?></dd></dl></div>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">Time</h2>
  <div class="sn-group"><label class="sn-row st-line"><span class="sn-row__title">Time zone</span><span class="sn-field"><select id="zone"><option value="">As in this browser</option><?php foreach ($zones as $part => $list): asort($list); ?><optgroup label="<?= e($part) ?>"><?php foreach ($list as $name => $text): ?><option value="<?= e($name) ?>"><?= e($name === 'UTC' ? 'UTC' : $text) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></span></label></div>
  <p class="st-note">When a day begins in the reports, and the time of visits and leads. For all your sites, on every device.</p>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">Access</h2>
  <div class="sn-group">
    <a class="sn-row" href="/account/2fa"><div class="sn-row__main"><div class="sn-row__title">Code at sign-in</div><div class="sn-row__sub sn-row__sub--wrap">A second lock: somebody who gets into your mail still cannot sign in</div></div><i class="sn-row__chev"></i></a>
<?php if (!$guest): ?>
    <a class="sn-row" href="/account/tokens"><div class="sn-row__main"><div class="sn-row__title">API tokens</div><div class="sn-row__sub sn-row__sub--wrap">For your own scripts and AI assistants that read the figures</div></div><i class="sn-row__chev"></i></a>
<?php endif; ?>
    <?= line('Sign out', 'On this device', button('/logout', 'Sign out')) ?>
  </div>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">Delete the account</h2>
  <div class="sn-group"><?= line('Delete my account', $ownedSites > 0 ? "You own {$own}. Delete them first." : 'You leave every site and are signed out everywhere. This cannot be undone.',
      $ownedSites > 0 ? '' : button('/account/delete', 'Delete', 'Delete your account?', 'You leave every site, are signed out everywhere, and your email is wiped from the records. This cannot be undone.')) ?></div>
</section>
<?php
$content = ob_get_clean();
require __DIR__ . '/settings.php';
