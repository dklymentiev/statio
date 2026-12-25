<?php
/**
 * @var array<string,mixed> $boot see AppController::boot()
 * The settings give their own $content, $title and $script; a report is drawn by main.js.
 */
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= isset($title) ? htmlspecialchars($title) . ', ' : '' ?>Statio</title>
<link rel="icon" href="/favicon.svg">
<?php require __DIR__ . '/theme.php' ?>
<link rel="stylesheet" href="/dashboard/app/kit/base.css">
<link rel="stylesheet" href="/dashboard/app/kit/components.css">
<link rel="stylesheet" href="/dashboard/app/app.css">
</head>
<body>
<div class="st">
  <aside class="st-side">
    <div class="st-brand">Statio</div>
    <button class="st-site" id="site" aria-haspopup="true" aria-expanded="false"></button>
    <nav id="nav" aria-label="Reports"></nav>
    <nav id="nav2" class="st-low" aria-label="Account"></nav>
    <p class="st-credit">IP geolocation by <a href="https://db-ip.com" rel="noopener noreferrer" target="_blank">DB-IP</a></p>
  </aside>
  <main class="sn-page <?= isset($script) ? '' : 'sn-page--wide' ?>" id="page" tabindex="-1"><?= $content ?? '' ?></main>
  <nav class="sn-tabbar st-tabs" id="tabs" aria-label="Reports"></nav>
</div>
<div id="said" class="st-said" role="status"></div>
<div class="st-tip" id="tip" hidden></div>
<noscript>The admin needs JavaScript.</noscript>
<script type="application/json" id="boot"><?= json_encode($boot, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) ?></script>
<script type="module" src="/dashboard/app/<?= $script ?? 'main.js' ?>"></script>
</body>
</html>
