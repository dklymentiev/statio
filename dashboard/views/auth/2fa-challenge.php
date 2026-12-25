<?php
/** @var string|null $notice */

$title = 'Two-factor verification';
$content = '';

ob_start();
?>
<div class="l-auth-wrap">
    <div class="l-auth-card l-reveal">
        <h1>Two-factor code</h1>
        <p class="l-auth-sub">Enter the 6-digit code from your authenticator, or a recovery code.</p>

        <?php if ($notice === 'bad_code'): ?>
            <p class="l-auth-notice-error">Code did not match. Try the current one.</p>
        <?php elseif ($notice === 'rate_limited'): ?>
            <p class="l-auth-notice-error">Too many tries. Wait a minute and retry.</p>
        <?php endif; ?>

        <form method="post" action="/auth/2fa" novalidate>
            <?= csrf_field() ?>
            <label class="l-auth-label" for="auth-code">Code</label>
            <input id="auth-code" class="l-auth-input"
                   name="code" type="text" required autofocus
                   inputmode="numeric" autocomplete="one-time-code"
                   placeholder="000000 or XXXX-XXXX-XXXX-XXXX">

            <button type="submit" class="l-auth-submit">Verify</button>
        </form>

        <div class="l-auth-foot">
            Lost access? <a href="/logout">Cancel sign-in</a>
        </div>
    </div>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/../../../landing/views/layout-landing.php';
