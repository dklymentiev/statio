<?php
/**
 * Login page. Wears the landing chrome (nav + footer) and landing CSS so
 * the /login surface reads as a brand touchpoint, not a product panel.
 * After successful magic-link verification the user is redirected into
 * the dashboard, which still uses its own tokens.css palette.
 *
 * @var ?string $notice  One of the keys in $notices below (or null).
 * @var bool    $closed  Only people who are known may sign in.
 */
$title  = 'Sign in';
$active = '';

$notices = [
    'sent'       => ['ok',    "Check your email for the sign-in link. It's valid for 15 minutes."],
    'expired'    => ['error', 'That link was invalid or expired. Request a new one.'],
    'invalid'    => ['error', 'Please enter a valid email address.'],
    'error'      => ['error', 'Something went wrong. Try again in a minute.'],
    'logged_out' => ['ok',    'Signed out.'],
];
$noticeKind = null;
$noticeText = null;
if ($notice !== null && isset($notices[$notice])) {
    [$noticeKind, $noticeText] = $notices[$notice];
}

ob_start();
?>
<div class="l-auth-wrap">
    <div class="l-auth-card l-reveal">
        <h1>Sign in to Statio</h1>
        <p class="l-auth-sub">We'll email you a one-time link. No password needed.</p>

        <?php if ($noticeText !== null): ?>
            <div class="l-auth-notice l-auth-notice-<?= $noticeKind ?>">
                <?= htmlspecialchars($noticeText) ?>
            </div>
        <?php endif; ?>

        <form method="post" action="/login" novalidate>
            <?= csrf_field() ?>
            <label class="l-auth-label" for="auth-email">Email</label>
            <input id="auth-email" class="l-auth-input"
                   name="email" type="email" required autofocus
                   autocomplete="email" inputmode="email"
                   placeholder="you@example.com">

            <button type="submit" class="l-auth-submit">Send sign-in link</button>
        </form>

        <div class="l-auth-foot">
            <?= $closed ? 'New here? Sign-up is by invitation.' : 'New here? The same link makes your account.' ?>
        </div>
    </div>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/../../../landing/views/layout-landing.php';
