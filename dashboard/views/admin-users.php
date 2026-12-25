<?php
/** @var array<int,array<string,mixed>> $users */
/** @var string|null $notice */
require_once __DIR__ . '/_settings.php';
$title = 'Settings';
$tab = 'users';
$sub = 'Everybody with an account on this Statio.';
$notices = ['deleted' => ['The user is deleted.']];
$many = static fn(int $n, string $what): string => $n . ' ' . $what . ($n === 1 ? '' : 's');
ob_start(); ?>
<section class="sn-section">
  <h2 class="sn-section__title">Users <small><?= count($users) ?></small></h2>
  <div class="sn-group">
<?php foreach ($users as $u): ?>
    <a class="sn-row" href="/admin/users/<?= (int) $u['id'] ?>"><div class="sn-row__main"><div class="sn-row__title"><?= e($u['email']) ?></div><div class="sn-row__sub sn-row__sub--wrap">owns <?= $many((int) $u['owned_sites'], 'site') ?>, member of <?= (int) $u['member_sites'] ?>, <?= $many((int) $u['active_tokens'], 'token') ?>, plan <?= e($u['plan_tier']) ?><?= $u['email_verified_at'] ? '' : ', email not confirmed' ?>, since <?= when($u['created_at'], true) ?> by <?= e($u['created_via']) ?></div></div><span class="sn-row__meta"><?= (int) $u['id'] ?></span><i class="sn-row__chev"></i></a>
<?php endforeach; ?>
  </div>
</section>
<?php
$content = ob_get_clean();
require __DIR__ . '/settings.php';
