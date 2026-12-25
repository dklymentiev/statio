<?php
/**
 * The page of a setting inside the frame of the admin.
 *
 * @var string      $title
 * @var string      $content
 * @var string|null $tab      which part of the settings is open: site, sites, team, account, users
 * @var string|null $sub      a line under the title
 * @var array|null  $back     [address, name] of the page this one was opened from; it has no parts then
 * @var string|null $site_id  the site it is about, 'all' for all of them
 * @var array       $notices  what the form before has to say: key => [text, is it a refusal]
 */
$boot = ($GLOBALS['__statio_boot'])($site_id ?? null);
$here = $boot['site'] ?? $boot['settings']->site ?? null;
if (!in_array($here, array_column($own = array_filter($boot['sites'], static fn(array $s): bool => empty($s['guest'])), 'id'), true)) {
    $here = count($own) === 1 && $here === null ? reset($own)['id'] : null;
}
$parts = $boot['guest'] ? [] : ($here === null ? ['sites' => ['Sites', '/sites']] : ['site' => ['Site', '/sites/' . rawurlencode($here)], 'team' => ['Team', '/sites/' . rawurlencode($here) . '/team']]);
$parts['account'] = ['Account', '/account'];
if ($boot['admin']) $parts['users'] = ['Users', '/admin/users'];
$said = ($notices ?? [])[$notice ?? ''] ?? null;
$body = $content;

ob_start();
if (!empty($back)) echo '<a class="st-back" href="' . e($back[0]) . '">' . e($back[1]) . '</a>';
echo '<header class="st-head"><h1>' . e($title) . '</h1>' . ($head ?? '') . '<p class="st-sub is-long">' . e($sub ?? '') . '</p></header>';
if (empty($back) && count($parts) > 1) {
    echo '<nav class="sn-seg st-parts" aria-label="Settings">';
    foreach ($parts as $key => [$label, $href]) echo '<a href="' . e($href) . '"' . ($key === $tab ? ' class="is-on" aria-current="page"' : '') . '>' . $label . '</a>';
    echo '</nav>';
}
if ($said !== null) echo '<p class="st-notice' . (empty($said[1]) ? '' : ' is-bad') . '" role="' . (empty($said[1]) ? 'status' : 'alert') . '">' . e($said[0]) . '</p>';
echo $body;
$content = ob_get_clean();
$script = 'settings.js';
require __DIR__ . '/../app/shell.php';
