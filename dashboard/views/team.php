<?php
/**
 * @var array<string,mixed> $site
 * @var array<int,array<string,mixed>> $members
 * @var array<int,array<string,mixed>> $pending
 * @var bool $canMutate     owner, admin and super admin invite and remove
 * @var bool $canChangeRole owner and super admin change roles
 */
require_once __DIR__ . '/_settings.php';
$title = 'Settings';
$tab = 'team';
$sub = 'Who sees ' . $site['domain'] . '.';
$site_id = (string) $site['id'];
$to = '/sites/' . rawurlencode($site_id) . '/team';
$notice = $_GET['notice'] ?? null;
$notices = [
    'invited' => ['The invite is sent.'], 'resent' => ['A new invite is sent, the link before does not work any more.'], 'revoked' => ['The invite is taken back.'],
    'member_removed' => ['Removed from the team.'], 'role_changed' => ['The role is changed.'],
    'rate_limited' => ['The invite was not sent: too many of them today, or this person does not want any.', true], 'invalid' => ['Check the email, the role and the last day. Nothing was sent.', true],
    'invalid_role' => ['There is no such role. Nothing was changed.', true], 'cannot_remove_owner' => ['The owner of a site cannot be removed.', true],
];
$roles = ['viewer' => 'Viewer', 'admin' => 'Admin', 'guest' => 'Guest', 'owner' => 'Owner'];
$until = static fn(array $m): string => $m['access_until'] === null ? '' : ($m['access_until'] < gmdate('Y-m-d') ? ', ended ' : ' until ') . e($m['access_until']);
ob_start(); ?>
<section class="sn-section">
  <h2 class="sn-section__title">Team <small><?= count($members) ?></small></h2>
  <div class="sn-group">
<?php foreach ($members as $m):
    $role = $m['is_owner'] ? 'owner' : (string) ($m['role'] ?? 'viewer');
    $one = $to . '/members/' . (int) $m['user_id'];
    $right = $canChangeRole && in_array($role, ['viewer', 'admin'], true)
        ? '<form method="post" action="' . e($one) . '/role">' . csrf_field() . '<span class="sn-field"><select name="role" data-now aria-label="Role of ' . e($m['email']) . '"><option value="viewer"' . ($role === 'viewer' ? ' selected' : '') . '>Viewer</option><option value="admin"' . ($role === 'admin' ? ' selected' : '') . '>Admin</option></select></span></form>' : '';
    if ($canMutate && !$m['is_owner']) $right .= button($one . '/remove', 'Remove', 'Remove ' . $m['email'] . '?', 'They stop seeing this site at once. You can invite them again.');
    echo line(e($m['email']), strtolower($roles[$role] ?? $role) . $until($m) . ', since ' . when($m['created_at'], true), $right);
endforeach; ?>
  </div>
</section>
<?php if ($canMutate): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Invite</h2>
  <form method="post" action="<?= e($to) ?>/invites" class="sn-group">
    <?= csrf_field() ?>
    <label class="sn-row st-line"><span class="sn-row__title">Email</span><span class="sn-field"><input type="email" name="email" required placeholder="teammate@example.com"></span></label>
    <label class="sn-row st-line"><span class="sn-row__title">Role</span><span class="sn-field"><select name="role" data-guest><option value="viewer">Viewer, sees everything</option><option value="admin">Admin, also invites and removes</option><option value="guest">Guest, sees totals until a day</option></select></span></label>
    <label class="sn-row st-line" id="until" hidden><span class="sn-row__title">Last day</span><span class="sn-field"><input type="date" name="access_until" min="<?= gmdate('Y-m-d') ?>" disabled required></span></label>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Send the invite</button></div>
  </form>
  <p class="st-note">An invite works for 7 days. A guest sees visitors, pages, sources and countries of this site, but no leads, single visits, events or settings. To move the last day, invite the guest again.</p>
</section>
<?php if ($pending !== []): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Not accepted yet <small><?= count($pending) ?></small></h2>
  <div class="sn-group">
<?php foreach ($pending as $i): $one = $to . '/invites/' . (int) $i['id'];
    echo line(e($i['email']), strtolower($roles[$i['role']] ?? (string) $i['role']) . $until($i) . ', sent ' . when($i['created_at'], true) . ($i['inviter_email'] ?? null ? ' by ' . e($i['inviter_email']) : '') . ', works until ' . when($i['expires_at'], true),
        button($one . '/resend', 'Send again') . button($one . '/revoke', 'Take back', 'Take back the invite of ' . $i['email'] . '?', 'The link in it stops working.'));
endforeach; ?>
  </div>
</section>
<?php endif; endif;
$content = ob_get_clean();
require __DIR__ . '/settings.php';
