<?php
/**
 * @var array<string,mixed> $site
 * @var string  $snippet
 * @var ?string $revealedSecret
 * @var bool    $hasSecret
 * @var int     $secretVersion
 * @var bool    $previousActive
 * @var bool    $canManage  the owner and the super admin change a site, the others read
 * @var bool    $isOwner    only the owner deletes it
 */
require_once __DIR__ . '/../_settings.php';
$title = 'Settings';
$tab = 'site';
$sub = $site['name'] && $site['name'] !== $site['domain'] ? $site['name'] . ', ' . $site['domain'] : (string) $site['domain'];
$site_id = (string) $site['id'];
$head = '<a class="sn-btn sn-btn--ghost" href="/sites/new">Add a site</a>';
$to = '/sites/' . rawurlencode($site_id);
$notice = $_GET['notice'] ?? null;
$notices = ['notifications_saved' => ['Saved.'], 'bad_email' => ['That email does not look right. Nothing was saved.', true], 'not_a_member' => ['Leads are mailed only to people of this site. Invite this address first. Nothing was saved.', true], 'bad_chat_id' => ['A Telegram chat id is a number, like 1646539396. Nothing was saved.', true]];
ob_start(); ?>
<section class="sn-section">
  <h2 class="sn-section__title">The line for your pages</h2>
  <div class="sn-group"><?= code('snippet', $snippet) ?></div>
  <p class="st-note">Paste it just before &lt;/head&gt; on every page of <?= e($site['domain']) ?>.</p>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">About the site</h2>
  <div class="sn-group"><dl class="st-facts"><dt>Address</dt><dd><?= e($site['domain']) ?></dd><dt>Public id</dt><dd><?= e($site['guid']) ?></dd><dt>Inner id</dt><dd><?= e($site['id']) ?></dd><dt>Added</dt><dd><?= when($site['created_at'], true) ?></dd></dl></div>
</section>
<?php if ($canManage): ?>
<section class="sn-section" id="notifications">
  <h2 class="sn-section__title">When a lead comes</h2>
  <form method="post" action="<?= e($to) ?>/notifications" class="sn-group">
    <?= csrf_field() ?>
    <label class="sn-row st-line"><span class="sn-row__title">Write to me</span><span class="sn-switch"><input type="checkbox" role="switch" name="notify_enabled" value="1"<?= !empty($site['notify_enabled']) ? ' checked' : '' ?>></span></label>
    <label class="sn-row st-line"><span class="sn-row__title">Email</span><span class="sn-field"><input type="email" name="notify_email" value="<?= e($site['notify_email'] ?? '') ?>" placeholder="leads@example.com"></span></label>
    <label class="sn-row st-line"><span class="sn-row__title">Telegram chat id</span><span class="sn-field"><input name="notify_telegram_chat_id" inputmode="numeric" pattern="-?[0-9]{1,20}" title="A number, like 1646539396" value="<?= e($site['notify_telegram_chat_id'] ?? '') ?>" placeholder="1646539396"></span></label>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Save</button></div>
  </form>
  <p class="st-note">The email of somebody who has access to this site. Leave a field empty, and nothing is sent there.</p>
</section>
<section class="sn-section" id="api-secret">
  <h2 class="sn-section__title">Secret for your server<?php if ($hasSecret): ?> <small>version <?= (int) $secretVersion ?></small><?php endif; ?></h2>
  <div class="sn-group">
<?php if (!empty($revealedSecret)): ?>
    <?= code('secret', $revealedSecret) ?>
    <p class="st-once" role="status">Copy it now, it is shown this one time.<?= $previousActive ? ' The one before works for 24 hours more: put the new one into your server until then.' : '' ?></p>
<?php endif; ?>
    <?= line($hasSecret ? 'The secret is set' : 'There is no secret yet', $hasSecret ? 'It is not shown again. If it is lost, make a new one.' . ($previousActive && empty($revealedSecret) ? ' The one before still works.' : '') : 'You need one only when your own server sends orders or leads.',
        button($to . '/api-secret', $hasSecret ? 'Make a new one' : 'Make a secret', $hasSecret ? 'Make a new secret?' : '', 'The present one works for 24 hours more, then your server is refused until it has the new one.', 'Make a new one', true)) ?>
  </div>
  <p class="st-note">It signs what your server sends to /api/ingest/server. <a class="st-more-link" href="https://github.com/dklymentiev/statio/blob/main/docs/server-ingest.md">How to sign</a></p>
</section>
<?php else: ?>
<p class="st-note">Only the owner of the site can change it.</p>
<?php endif; ?>
<?php if ($isOwner): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Delete the site</h2>
  <div class="sn-group"><?= line('Delete ' . e($site['domain']), 'With everything measured on it. This cannot be undone.', button($to . '/delete', 'Delete', 'Delete ' . $site['domain'] . '?', 'All its visits, orders and leads are deleted with it. This cannot be undone.')) ?></div>
</section>
<?php endif;
$content = ob_get_clean();
require __DIR__ . '/../settings.php';
