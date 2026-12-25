<?php
/** @var ?string $error */
require_once __DIR__ . '/../_settings.php';
$title = 'Add a site';
$sub = 'You get a line to paste into its pages. The figures come as soon as somebody opens one of them.';
$back = ['/sites', 'All sites'];
$site_id = 'all';
$notice = $error;
$notices = ['invalid_domain' => ['That does not look like an address of a site. Write it like example.com.', true], 'server' => ['Something went wrong. Try again.', true]];
ob_start(); ?>
<form method="post" action="/sites" class="sn-group sn-section">
  <?= csrf_field() ?>
  <label class="sn-row st-line"><span class="sn-row__title">Address</span><span class="sn-field"><input name="domain" required autofocus autocapitalize="off" spellcheck="false" placeholder="example.com"></span></label>
  <label class="sn-row st-line"><span class="sn-row__title">Name, if you like</span><span class="sn-field"><input name="name" placeholder="My blog"></span></label>
  <div class="sn-row st-send"><button class="sn-btn sn-btn--primary">Add the site</button></div>
</form>
<?php
$content = ob_get_clean();
require __DIR__ . '/../settings.php';
