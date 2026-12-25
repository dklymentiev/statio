<?php
// Draws the pages of the settings with made-up data, as the server would, for the walk: prints {address: html}.
// A remark of PHP inside a page is a failure, not a text to look at.
set_error_handler(static fn(int $no, string $text, string $file, int $line) => throw new ErrorException($text, 0, $no, $file, $line));
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../core/Support/helpers.php';
$GLOBALS['csrf_token'] = 'token';
$sites = [['id' => 'quiet', 'domain' => 'a-quiet-site-with-a-long-name.example'], ['id' => 'shop', 'domain' => 'shop.example']];
$GLOBALS['__statio_boot'] = static fn(?string $site = null): array => ['sites' => $sites, 'settings' => (object) ['site' => 'shop'], 'periods' => array_keys(Statio\Services\ReportService::PERIODS), 'csrf' => 'token', 'admin' => true, 'guest' => false] + ($site === null ? ['view' => 'settings'] : ['view' => 'settings', 'site' => $site]);
$draw = static function (string $view, array $with): string {
    extract($with);
    $_GET = $with['get'] ?? [];
    ob_start();
    require __DIR__ . '/../../dashboard/views/' . $view . '.php';
    return ob_get_clean();
};
$day = '2026-11-02 10:00:00+00';
$one = ['id' => 'shop', 'name' => 'The shop', 'domain' => 'shop.example', 'guid' => 'st_abcdefgh12345678', 'created_at' => $day, 'notify_enabled' => true, 'notify_email' => 'leads@example.com', 'notify_telegram_chat_id' => null];
$show = ['site' => $one, 'snippet' => '<script async src="https://statio.example/pixel.js?s=st_abcdefgh12345678"></script>', 'revealedSecret' => null, 'hasSecret' => true, 'secretVersion' => 2, 'previousActive' => false, 'canManage' => true, 'isOwner' => true];
$person = static fn(int $id, string $role, ?string $until = null): array => ['user_id' => $id, 'email' => ($id === 3 ? 'somebody-with-a-very-long-address-of-email@a-long-domain.example' : "person{$id}@example.com"), 'role' => $role, 'is_owner' => $role === 'owner', 'access_until' => $until, 'created_at' => $day, 'created_via' => 'signup'];
$team = ['site' => $one, 'members' => [$person(1, 'owner'), $person(2, 'admin'), $person(3, 'viewer'), $person(4, 'guest', '2099-01-31'), $person(5, 'guest', '2020-01-31')], 'pending' => [['id' => 9, 'email' => 'new@example.com', 'role' => 'viewer', 'access_until' => null, 'created_at' => $day, 'expires_at' => '2026-11-09 10:00:00+00', 'inviter_email' => 'person1@example.com']], 'canMutate' => true, 'canChangeRole' => true];
$user = ['id' => 7, 'email' => 'person7@example.com', 'plan_tier' => 'free', 'created_at' => $day, 'created_via' => 'invite', 'email_verified_at' => null];
$token = static fn(int $id, array $with = []): array => $with + ['id' => $id, 'name' => "token-{$id}", 'prefix' => 'abc123', 'created_at' => $day, 'last_used_at' => null, 'expires_at' => null, 'revoked_at' => null, 'site_id' => null, 'scopes' => '{read:stats,read:events}'];
$tokens = [$token(1), $token(2, ['revoked_at' => $day]), $token(3, ['expires_at' => '2020-01-01 00:00:00+00', 'last_used_at' => $day])];
$codes = ['AAAA-BBBB-CCCC-DDDD', 'EEEE-FFFF-GGGG-HHHH'];
$lock = ['user' => $user, 'enrolled' => false, 'recoveryLeft' => 0, 'pendingSecret' => null, 'pendingCodes' => null, 'justEnrolled' => null, 'notice' => null];
ob_start();
$boot = ($GLOBALS['__statio_boot'])();
require __DIR__ . '/../../dashboard/app/shell.php';
$app = ob_get_clean();
$appUrl = 'https://statio.example';
echo json_encode([
    ...(is_file(__DIR__ . '/../../landing/views/home.php') ? ['/' => $draw('../../landing/views/home', []), '/getting-started' => $draw('../../landing/views/getting-started', ['appUrl' => $appUrl])] : []),
    '/login' => $draw('auth/login', ['notice' => null, 'closed' => true]),
    '/login?sent' => $draw('auth/login', ['notice' => 'sent', 'closed' => true]),
    '/login?expired' => $draw('auth/login', ['notice' => 'expired', 'closed' => true]),
    '/auth/2fa' => $draw('auth/2fa-challenge', ['notice' => 'bad_code']),
    '/app' => $app,
    '/sites' => $draw('sites/index', ['list' => [$one, ['name' => null, 'id' => 'quiet', 'domain' => 'a-quiet-site-with-a-long-name.example', 'guid' => 'st_2'] + $one]]),
    '/sites/none' => $draw('sites/index', ['list' => []]),
    '/sites/new' => $draw('sites/new', ['error' => null]),
    '/sites/new?error=invalid_domain' => $draw('sites/new', ['error' => 'invalid_domain']),
    '/sites/shop' => $draw('sites/show', $show),
    '/sites/shop?notice=notifications_saved' => $draw('sites/show', $show + ['get' => ['notice' => 'notifications_saved']]),
    '/sites/shop/api-secret' => $draw('sites/show', ['revealedSecret' => 'a-secret-of-sixty-four-signs-0123456789012345678901234567890123', 'previousActive' => true] + $show),
    '/sites/quiet' => $draw('sites/show', ['site' => ['id' => 'quiet', 'name' => null, 'domain' => 'a-quiet-site-with-a-long-name.example'] + $one, 'canManage' => false, 'isOwner' => false] + $show),
    '/sites/shop/team' => $draw('team', $team),
    '/sites/quiet/team' => $draw('team', ['site' => ['id' => 'quiet', 'domain' => 'a-quiet-site-with-a-long-name.example'] + $one, 'canMutate' => false, 'canChangeRole' => false] + $team),
    '/account' => $draw('account', ['user' => $user, 'ownedSites' => 0, 'notice' => null]),
    '/account?owner' => $draw('account', ['user' => $user, 'ownedSites' => 2, 'notice' => 'owns_sites']),
    '/account/tokens' => $draw('account-tokens', ['rows' => $tokens, 'justMinted' => 'stk_abc123_0123456789012345678901234567890123456789', 'notice' => 'created']),
    '/account/2fa' => $draw('account-2fa', $lock),
    '/account/2fa?start' => $draw('account-2fa', ['pendingSecret' => 'JBSWY3DPEHPK3PXP', 'pendingCodes' => $codes, 'notice' => 'bad_code'] + $lock),
    '/account/2fa?on' => $draw('account-2fa', ['enrolled' => true, 'recoveryLeft' => 10, 'justEnrolled' => $codes, 'notice' => 'enrolled'] + $lock),
    '/admin/users' => $draw('admin-users', ['users' => [$user + ['owned_sites' => 1, 'member_sites' => 2, 'active_tokens' => 0], ['id' => 8, 'email' => 'somebody-with-a-very-long-address-of-email@a-long-domain.example', 'email_verified_at' => $day, 'owned_sites' => 3, 'member_sites' => 0, 'active_tokens' => 1] + $user], 'notice' => null]),
    '/admin/users/7' => $draw('admin-user', ['user' => $user, 'accessibleSites' => [['id' => 'shop', 'domain' => 'shop.example', 'role' => 'owner']], 'tokens' => $tokens, 'justMinted' => null, 'notice' => null]),
], JSON_THROW_ON_ERROR);
