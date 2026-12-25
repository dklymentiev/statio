<?php
/** @var array<int,array<string,mixed>> $list */
require_once __DIR__ . '/../_settings.php';
$title = 'Settings';
$tab = 'sites';
$sub = 'Every site you measure.';
$site_id = 'all';
$head = '<a class="sn-btn sn-btn--primary" href="/sites/new">Add a site</a>';
ob_start(); ?>
<div class="sn-group sn-section">
<?php foreach ($list as $s): ?>
  <a class="sn-row" href="/sites/<?= rawurlencode((string) $s['id']) ?>"><div class="sn-row__main"><div class="sn-row__title"><?= e($s['name'] ?: $s['domain']) ?></div><div class="sn-row__sub"><?= e($s['domain']) ?>, public id <?= e($s['guid']) ?></div></div><i class="sn-row__chev"></i></a>
<?php endforeach; ?>
<?php if ($list === []): ?><p class="sn-empty st-empty">You have no sites yet. Add the first one, and its figures will show up here.</p><?php endif; ?>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/../settings.php';
