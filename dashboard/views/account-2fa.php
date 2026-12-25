<?php
/** @var array<string,mixed> $user */
/** @var bool $enrolled */
/** @var int $recoveryLeft */
/** @var string|null $pendingSecret */
/** @var array|null $pendingCodes */
/** @var array|null $justEnrolled */
/** @var string|null $notice */
require_once __DIR__ . '/_settings.php';
$title = 'Code at sign-in';
$sub = 'After the link in the email you also enter a code from your phone.';
$back = ['/account', 'Account'];
$notices = [
    'enrolled' => ['It is on. Save the spare codes below.'], 'disabled' => ['It is off. The link in the email is enough again.'], 'already_enrolled' => ['It is on already.'],
    'bad_code' => ['That code did not fit. Take the one the app shows now, it changes every 30 seconds.', true], 'rate_limited' => ['Too many tries. Wait a minute and try again.', true], 'start_first' => ['Too much time has passed. Start again.', true],
];
ob_start();
if ($justEnrolled !== null): ?>
<section class="sn-section">
  <h2 class="sn-section__title">Spare codes</h2>
  <div class="sn-group"><?= code('codes', implode("\n", $justEnrolled)) ?><p class="st-once" role="status">Save them now, they are shown this one time. Each works once, and without the phone they are the only way in.</p></div>
</section>
<?php endif;
if ($enrolled): ?>
<section class="sn-section">
  <form method="post" action="/account/2fa/disable" class="sn-group"<?= ask('Sign in without the code?', 'Then whoever gets into your mail can sign in as you.', 'Switch off') ?>>
    <?= csrf_field() ?>
    <?= line('It is on', (int) $recoveryLeft . ' of 10 spare codes left. To switch it off, enter a code from the app or a spare one.') ?>
    <label class="sn-row st-line"><span class="sn-row__title">Code</span><span class="sn-field"><input name="code" autocomplete="one-time-code" maxlength="19" required placeholder="000000"></span></label>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--ghost">Switch off</button></div>
  </form>
</section>
<?php elseif ($pendingSecret !== null && $pendingCodes !== null): ?>
<section class="sn-section">
  <h2 class="sn-section__title">1. Add Statio to the app with codes</h2>
  <div class="sn-group"><?= code('totp', $pendingSecret) ?></div>
  <p class="st-note">Google Authenticator, 1Password, Authy or another one: choose to enter a key by hand and paste this. If the app is on this very device, <a class="st-more-link" href="<?= e(\Statio\Domain\Totp::otpauthUrl($pendingSecret, (string) $user['email'])) ?>">open it there</a>.</p>
</section>
<section class="sn-section">
  <h2 class="sn-section__title">2. Enter the code it shows</h2>
  <form method="post" action="/account/2fa/confirm" class="sn-group">
    <?= csrf_field() ?>
    <label class="sn-row st-line"><span class="sn-row__title">Six digits</span><span class="sn-field"><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required autofocus placeholder="000000"></span></label>
    <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Switch on</button></div>
  </form>
</section>
<?php else: ?>
<section class="sn-section"><div class="sn-group"><?= line('It is off', 'Now the link in the email is enough to sign in', button('/account/2fa/start', 'Switch on')) ?></div></section>
<?php endif;
$content = ob_get_clean();
require __DIR__ . '/settings.php';
