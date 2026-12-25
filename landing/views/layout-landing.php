<?php
/**
 * Layout of the pages before the login: the landing, getting started, the login and the second factor.
 * Themes, colours and the font are the ones of the admin (dashboard/app/theme.php); landing.css has only the shapes.
 */
$title    = $title    ?? 'Statio, privacy-first analytics';
$content  = $content  ?? '';
$active   = $active   ?? 'home';
$public   = $public   ?? false;     // may search engines show it: the login and the second factor stay out

$nav = is_file(__DIR__ . '/home.php') ? [
    'home'  => ['label' => 'Home',            'href' => '/'],
    'start' => ['label' => 'Getting started', 'href' => '/getting-started'],
] : [];
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if (!$public): ?><meta name="robots" content="noindex, nofollow, noarchive, nosnippet"><?php endif ?>
    <title><?= htmlspecialchars($title) ?></title>
    <meta name="description" content="Web analytics that tells people from bots. No fingerprints, no cookies, no cross-site tracking.">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="alternate icon" type="image/png" href="/favicon-32.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <?php require __DIR__ . '/../../dashboard/app/theme.php' ?>
    <?php // Cache-bust on deploy: filemtime ensures edge / browser reload after updates.
          $cssVer = @filemtime(__DIR__ . '/../css/landing.css') ?: time(); ?>
    <link rel="stylesheet" href="/landing/css/landing.css?v=<?= $cssVer ?>">
<?php if ($nav): ?>
    <link rel="stylesheet" href="/landing/css/home.css?v=<?= filemtime(__DIR__ . '/../css/home.css') ?>">
<?php endif ?>
</head>
<body>

<nav class="l-nav">
    <a href="/" class="l-logo">
        <svg class="l-logo-mark" viewBox="0 0 60 60" fill="none" aria-hidden="true">
            <path class="lm-seg-0" d="M 30,8 A 22,22 0 0 1 52,30" stroke-width="8" fill="none"/>
            <path class="lm-seg-1" d="M 52,30 A 22,22 0 0 1 44,48" stroke-width="8" fill="none"/>
            <path class="lm-seg-2" d="M 42,49 A 22,22 0 0 1 18,49" stroke-width="8" fill="none"/>
            <path class="lm-seg-3" d="M 16,48 A 22,22 0 0 1 8,30 A 22,22 0 0 1 28.5,8" stroke-width="8" fill="none"/>
        </svg>
        Statio
    </a>
    <div class="l-nav-links">
        <?php foreach ($nav as $key => $n): ?>
            <a href="<?= $n['href'] ?>" style="<?= $active === $key ? 'color: var(--l-text);' : '' ?>"><?= $n['label'] ?></a>
        <?php endforeach; ?>
        <a href="https://github.com/dklymentiev/statio">GitHub</a>
    </div>
    <div class="l-nav-cta">
        <select class="l-theme" id="theme" aria-label="Theme">
            <option value="light">Light</option>
            <option value="dark">Dark</option>
            <option value="blue">White and blue</option>
        </select>
        <a href="/login" class="l-btn-primary">Log in</a>
    </div>
</nav>

<?= $content ?>

<footer class="l-footer">
    <span>AGPL-3.0. Built by <a href="https://klymentiev.com">Dmytro Klymentiev</a>.</span>
    <span class="l-footer-links"><a href="https://github.com/dklymentiev/statio">Source</a></span>
</footer>

<script>
// The choice is kept where the admin keeps it, so it holds after the login too.
(function(){
    var root = document.documentElement, pick = document.getElementById('theme');
    pick.value = root.dataset.theme;
    pick.addEventListener('change', function(){
        root.dataset.theme = pick.value;
        try { localStorage.setItem('statio-theme', pick.value); } catch(_) {}
    });
})();

// Scroll-reveal for .l-reveal elements. Minimal IntersectionObserver --
// each element fades+rises once when it enters the viewport, then the
// observer releases it. Respects prefers-reduced-motion via the CSS
// media query (no JS gate needed).
(function(){
    if (!('IntersectionObserver' in window)) {
        // Pre-2016 browser: just show everything, skip the effect.
        var all = document.querySelectorAll('.l-reveal');
        for (var i = 0; i < all.length; i++) all[i].classList.add('visible');
        return;
    }
    var o = new IntersectionObserver(function(entries){
        entries.forEach(function(e){
            if (e.isIntersecting) {
                e.target.classList.add('visible');
                o.unobserve(e.target);
            }
        });
    }, { threshold: 0.1 });
    document.querySelectorAll('.l-reveal').forEach(function(el){ o.observe(el); });
})();
</script>

</body>
</html>
