<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Domain\Totp;
use Statio\Server\Middleware\CsrfMiddleware;
use Statio\Services\AuthService;
use Statio\Storage\Database;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\TokenRepository;
use Statio\Support\Config;

/**
 * Who gets in and what they may see and change: signing in and out, the second factor, roles
 * on a site, tokens, the administrator, deleting an account. Over real HTTP; needs a freshly migrated
 * Postgres and STATIO_TEST_DB=1.
 */
#[CoversNothing]
final class DashboardAccessTest extends TestCase
{
    private const PORT = 8194;
    private const PEOPLE = ['owner', 'admin', 'viewer', 'stranger', 'root'];

    /** @var resource|null */
    private static $server = null;
    private static int $network = 0;

    private PDO $db;
    /** @var array<string,int> */
    private array $id = [];
    /** @var array<string,array<string,string>> cookies of each person */
    private array $jar = [];
    /** @var array<string,string> */
    private array $paths = [];
    private int $visit;
    private int $lead;
    private string $ip;

    public static function setUpBeforeClass(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') return;
        $public = dirname(__DIR__, 2) . '/public';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $public, $public . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['STATIO_ADMIN_EMAIL' => 'da-root@example.com'] + getenv(),
        ) ?: null;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::PORT); $i++) usleep(100_000);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) proc_terminate(self::$server);
    }

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->cleanUp();
        $this->ip = '198.52.' . (++self::$network) . '.7';   // sign-in is limited per network
        foreach (self::PEOPLE as $who) {
            $this->id[$who] = (int) $this->one("INSERT INTO statio.users (email) VALUES ('da-{$who}@example.com') RETURNING id");
            $this->signIn($who);
        }
        $key = str_repeat('a', 64);
        $sites = new SiteRepository($this->db, new SecretBox($key), $key);
        $sites->create('da-site', 'da-site-guid', 'da-site.example', null, $this->id['owner']);
        $sites->create('da-second', 'da-second-guid', 'da-second.example', null, $this->id['owner']);
        $sites->create('da-else', 'da-else-guid', 'da-else.example', null, $this->id['stranger']);
        $this->db->exec("INSERT INTO statio.site_members (site_id, user_id, role) VALUES ('da-site', {$this->id['admin']}, 'admin'), ('da-site', {$this->id['viewer']}, 'viewer')");
        $visitor = $this->one("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('da-site', 'da-v') RETURNING id");
        $this->visit = (int) $this->one("INSERT INTO statio.sessions (site_id, visitor_id, session_token, source, utm_source, user_agent) VALUES ('da-site', {$visitor}, 'da-s', 'da-mark-source', 'da-mark-source', 'da-mark-agent') RETURNING id");
        $this->db->exec("INSERT INTO statio.pageviews (site_id, session_id, url, url_path) VALUES ('da-site', {$this->visit}, 'https://da-site.example/da-mark-page', '/da-mark-page')");
        $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type) VALUES ('da-site', {$this->visit}, 'da_mark_event')");
        $this->lead = (int) $this->one("INSERT INTO statio.leads (site_id, session_id, request_id, email, name, phone, source, metadata) VALUES ('da-site', {$this->visit}, gen_random_uuid(), 'lead@example.com', '=da-mark-lead()', '+1 312 555 0100', 'form', '{}') RETURNING id");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->cleanUp();
    }

    private function cleanUp(): void
    {
        foreach (['pageviews', 'events', 'behavior', 'leads'] as $table) {
            $this->db->exec("DELETE FROM statio.{$table} WHERE site_id LIKE 'da-%'");
        }
        $this->db->exec("DELETE FROM statio.sites WHERE id LIKE 'da-%' OR domain = 'da-new.example'");
        $this->db->exec("DELETE FROM statio.users WHERE email LIKE 'da-%@example.com' OR email LIKE 'deleted-%@deleted.local'");
        $this->db->exec("DELETE FROM statio.magic_links WHERE email LIKE 'da-%@example.com'");
    }

    private function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    /** @return array{0:int, 1:string, 2:string} status, where it sends, body */
    private function call(string $method, string $path, ?string $who = null, array $form = [], ?string $bearer = null, bool $csrf = true): array
    {
        $cookies = $who !== null ? ($this->jar[$who] ?? []) : [];
        if ($csrf) $form['_csrf'] = $cookies[CsrfMiddleware::COOKIE_NAME] = str_repeat('c', 64);
        $headers = ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: Mozilla/5.0 (Macintosh) Safari/605', "X-Forwarded-For: {$this->ip}", "CF-Connecting-IP: {$this->ip}",
            'Cookie: ' . implode('; ', array_map(fn(string $k, string $v): string => "{$k}={$v}", array_keys($cookies), $cookies))];
        if ($bearer !== null) $headers[] = "Authorization: Bearer {$bearer}";
        $body = (string) file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, stream_context_create(['http' => [
            'method' => $method, 'content' => $method === 'GET' ? '' : http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'header' => $headers,
        ]]));
        $to = '';
        foreach ($http_response_header as $line) {
            if (preg_match('/^Location:\s*(\S+)/i', $line, $m)) $to = $m[1];
            if ($who !== null && preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) {
                // As in a browser, a cookie is cleared only on the path it was set for.
                $on = preg_match('/;\s*path=([^;]*)/i', $line, $p) ? trim($p[1]) : '/';
                if ($m[2] !== '' && $m[2] !== 'deleted') [$this->jar[$who][$m[1]], $this->paths[$who . $m[1]]] = [$m[2], $on];
                elseif (($this->paths[$who . $m[1]] ?? $on) === $on) unset($this->jar[$who][$m[1]]);
            }
        }
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0], $m);
        return [(int) $m[1], $to, $body];
    }

    private function link(string $who, int $seconds = 600): string
    {
        $token = bin2hex(random_bytes(32));
        (new MagicLinkRepository($this->db))->create($token, "da-{$who}@example.com", $seconds);
        return '/auth/verify/' . $token;
    }

    private function signIn(string $who): string
    {
        return $this->call('GET', $this->link($who), $who)[1];
    }

    private static function code(string $secret, int $step = 0): string
    {
        return (new \ReflectionMethod(Totp::class, 'computeCode'))->invoke(null, $secret, intdiv(time(), 30) + $step);
    }

    // ---- What is shown, and to whom ----------------------------------------------------------

    /** @return iterable<string, array{0:string, 1:string}> page, what only a member may read there */
    public static function pages(): iterable
    {
        foreach ([
            '/app' => 'da-site.example', '/app/leads.csv?period=7d&site=all' => 'da-mark-lead', '/sites' => 'da-site.example',
        ] as $page => $mark) {
            yield $page => [$page, $mark];
        }
    }

    #[DataProvider('pages')]
    public function testPagesAreForMembersOnly(string $page, string $mark): void
    {
        $address = $page;
        self::assertSame([302, '/login'], array_slice($this->call('GET', $address), 0, 2));
        foreach (['owner', 'admin', 'viewer'] as $who) {
            [$status, , $body] = $this->call('GET', $address, $who);
            self::assertSame(200, $status, $who);
            self::assertStringNotContainsString('Warning', $body);
            self::assertStringContainsString($mark, $body, $who);
        }
        [$status, , $body] = $this->call('GET', $address, 'stranger');
        self::assertSame(200, $status);
        foreach (['da-mark', 'da_mark', 'da-site.example'] as $theirs) {
            self::assertStringNotContainsString($theirs, $body);
        }
    }

    public function testDirectAddressesAreForMembersOnly(): void
    {
        foreach (['/sites/da-site'] as $address) {
            self::assertSame(302, $this->call('GET', $address)[0]);
            self::assertSame(200, $this->call('GET', $address, 'viewer')[0], $address);
            self::assertSame(404, $this->call('GET', $address, 'stranger')[0], $address);
        }
        self::assertSame([200, 200, 200, 404], array_map(fn(string $who): int => $this->call('GET', '/sites/da-site/team', $who)[0], ['owner', 'admin', 'viewer', 'stranger']));
    }

    /** They are in bookmarks and in the mails about leads. */
    public function testOldAddressesOpenTheSameInTheNewAdmin(): void
    {
        $to = fn(string $address, ?string $who = 'viewer'): string|int => $this->call('GET', $address, $who)[1] ?: $this->call('GET', $address, $who)[0];
        self::assertSame(['/app', '/app#da-site', '/app#all/pages', '/app#da-site/sources'], array_map($to, ['/dashboard', '/dashboard?site=da-site&range=7d', '/dashboard/pages', '/dashboard/sources?site=da-site']));
        foreach (['attribution' => 'sources', 'events' => 'results', 'conversions' => 'results', 'funnel' => 'results', 'sessions' => 'visits', 'visitors' => 'traffic', 'audience' => 'traffic', 'bots' => 'traffic', 'behavior' => 'traffic', 'leads' => 'leads', 'leads/export.csv' => 'leads'] as $old => $new) {
            self::assertSame("/app#da-site/{$new}", $to("/dashboard/{$old}?site=da-site"), $old);
        }
        self::assertSame(["/app#da-site/visits/{$this->visit}", "/app#da-site/leads/{$this->lead}"], array_map($to, ["/dashboard/session/{$this->visit}", "/dashboard/leads/{$this->lead}"]));
        foreach (["/dashboard/session/{$this->visit}", "/dashboard/leads/{$this->lead}", '/dashboard/leads/0', '/dashboard/nothing'] as $address) {
            self::assertSame(404, $to($address, 'stranger'), $address);
            self::assertSame('/login', $to($address, null), $address);
        }
        self::assertSame('/app', $to('/dashboard?site=da-site', 'stranger'), 'the name of a site that is not theirs is dropped');
        self::assertSame('/app', $to('/dashboard?site[]=da-site'));
    }

    public function testALeadCannotPutAFormulaIntoTheSpreadsheet(): void
    {
        $csv = $this->call('GET', '/app/leads.csv?period=7d&site=da-site', 'owner')[2];
        $row = array_map(fn(string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)))[1];
        self::assertSame(["'=da-mark-lead()", 'lead@example.com', '+1 312 555 0100'], array_slice($row, 2, 3));
    }

    // ---- What may be changed, and by whom ----------------------------------------------------

    public function testWhatIsShownOnceIsNotShownAgain(): void
    {
        $version = fn(): int => (int) $this->one("SELECT coalesce(api_secret_version, 0) FROM statio.sites WHERE id = 'da-site'");
        $was = $version();
        [$code, $to, $body] = $this->call('POST', '/sites/da-site/api-secret', 'owner');
        // A redirect, so loading the page again repeats the page and not the form.
        self::assertSame([302, '/sites/da-site#api-secret', ''], [$code, $to, $body]);
        $secret = $this->jar['owner']['statio_secret_once'];
        self::assertSame(43, strlen($secret));
        self::assertStringContainsString($secret, $this->call('GET', '/sites/da-site', 'owner')[2]);
        self::assertStringNotContainsString($secret, $this->call('GET', '/sites/da-site', 'owner')[2]);
        self::assertSame($was + 1, $version());

        $this->call('POST', '/account/tokens', 'owner', ['name' => 'da-once']);
        $token = $this->jar['owner']['statio_token_once'];
        self::assertStringContainsString($token, $this->call('GET', '/account/tokens', 'owner')[2]);
        self::assertStringNotContainsString($token, $this->call('GET', '/account/tokens', 'owner')[2]);
    }

    public function testOnlyTheOwnerChangesASite(): void
    {
        $secret = fn(): string => (string) $this->one("SELECT coalesce(api_secret_version::text, '-') || coalesce(notify_email, '-') FROM statio.sites WHERE id = 'da-site'");
        $before = $secret();
        foreach (['admin', 'viewer', 'stranger'] as $who) {
            self::assertSame(404, $this->call('POST', '/sites/da-site/api-secret', $who)[0], $who);
            self::assertSame(404, $this->call('POST', '/sites/da-site/notifications', $who, ['notify_email' => 'x@example.com'])[0], $who);
            $this->call('POST', '/sites/da-site/delete', $who);
        }
        self::assertSame($before, $secret());
        self::assertSame(302, $this->call('POST', '/sites/da-site/api-secret', 'owner')[0]);
        self::assertStringContainsString('notice=bad_email', $this->call('POST', '/sites/da-site/notifications', 'owner', ['notify_email' => 'nonsense'])[1]);
        self::assertStringContainsString('notice=notifications_saved', $this->call('POST', '/sites/da-site/notifications', 'owner', ['notify_email' => 'da-viewer@example.com'])[1]);
        self::assertNotSame($before, $secret());
        $this->call('POST', '/sites/da-site/delete', 'owner');
        self::assertSame(0, (int) $this->one("SELECT count(*) FROM statio.sites WHERE id = 'da-site'"));
    }

    public function testTheSettingsOfferOnlyWhatOneMayDo(): void
    {
        $offers = function (string $page, string $who): array {
            preg_match_all('~<form[^>]+action="/sites/da-site/([^"]+)"~', $this->call('GET', $page, $who)[2], $m);
            return array_values(array_unique(array_map(static fn(string $a): string => preg_replace('~/\d+~', '', $a), $m[1])));
        };
        self::assertSame(['notifications', 'api-secret', 'delete'], $offers('/sites/da-site', 'owner'));
        self::assertSame([[], []], [$offers('/sites/da-site', 'admin'), $offers('/sites/da-site', 'viewer')]);
        self::assertEqualsCanonicalizing(['team/members/role', 'team/members/remove', 'team/invites'], $offers('/sites/da-site/team', 'owner'));
        self::assertEqualsCanonicalizing(['team/members/remove', 'team/invites'], $offers('/sites/da-site/team', 'admin'));
        self::assertSame([], $offers('/sites/da-site/team', 'viewer'));
        self::assertStringContainsString('"site":"da-site"', $this->call('GET', '/sites/da-site', 'viewer')[2], 'the frame stands on the same site');
        self::assertSame(403, $this->call('GET', '/admin/users', 'owner')[0]);
        self::assertStringNotContainsString('/admin/users', $this->call('GET', '/account', 'owner')[2]);
    }

    public function testCreatingASite(): void
    {
        self::assertStringContainsString('error=invalid_domain', $this->call('POST', '/sites', 'viewer', ['domain' => 'not a domain'])[1]);
        self::assertStringStartsWith('/sites/', $this->call('POST', '/sites', 'viewer', ['domain' => 'da-new.example'])[1]);
        self::assertSame($this->id['viewer'], (int) $this->one("SELECT owner_id FROM statio.sites WHERE domain = 'da-new.example'"));
    }

    public function testTeamIsManagedByOwnerAndAdmin(): void
    {
        $role = fn(string $who): string|false => $this->one("SELECT role FROM statio.site_members WHERE site_id = 'da-site' AND user_id = {$this->id[$who]}");
        foreach (['viewer', 'stranger'] as $who) {
            foreach (["members/{$this->id['admin']}/remove", "members/{$this->id['admin']}/role", 'invites'] as $action) {
                self::assertSame(404, $this->call('POST', "/sites/da-site/team/{$action}", $who, ['role' => 'viewer', 'email' => 'da-x@example.com'])[0], "{$who} {$action}");
            }
        }
        self::assertSame('admin', $role('admin'));
        $this->call('POST', "/sites/da-site/team/members/{$this->id['viewer']}/role", 'owner', ['role' => 'owner']);
        self::assertSame('viewer', $role('viewer'), 'nobody is made an owner this way');
        $this->call('POST', "/sites/da-site/team/members/{$this->id['viewer']}/role", 'owner', ['role' => 'admin']);
        self::assertSame('admin', $role('viewer'));
        $this->call('POST', "/sites/da-site/team/members/{$this->id['owner']}/remove", 'admin');
        self::assertSame($this->id['owner'], (int) $this->one("SELECT owner_id FROM statio.sites WHERE id = 'da-site'"));
        $this->call('POST', "/sites/da-site/team/members/{$this->id['viewer']}/remove", 'owner');
        self::assertFalse($role('viewer'));
        self::assertSame(404, $this->call('GET', '/sites/da-site', 'viewer')[0], 'a removed member is out at once');
    }

    public function testAFormFromAnotherSiteIsRefused(): void
    {
        self::assertSame(403, $this->call('POST', '/sites/da-site/delete', 'owner', csrf: false)[0]);
        self::assertSame(1, (int) $this->one("SELECT count(*) FROM statio.sites WHERE id = 'da-site'"));
    }

    // ---- Signing in and out ------------------------------------------------------------------

    public function testASignInLinkWorksOnceAndNotForever(): void
    {
        $link = $this->link('viewer');
        self::assertSame('/app', $this->call('GET', $link)[1]);
        self::assertSame('/login?notice=expired', $this->call('GET', $link)[1]);
        self::assertSame('/login?notice=expired', $this->call('GET', $this->link('viewer', -5))[1]);
        self::assertSame('/login?notice=expired', $this->call('GET', '/auth/verify/' . str_repeat('z', 43))[1]);
        self::assertSame(0, (int) $this->one("SELECT count(*) FROM statio.auth_sessions WHERE length(token) <> 64"), 'only hashes are stored');
    }

    public function testNoMoreThanFiveLinksAnHour(): void
    {
        $this->db->exec("INSERT INTO statio.users (email) VALUES ('da-many@example.com')");
        for ($i = 0; $i < 7; $i++) {
            self::assertSame('/login?notice=sent', $this->call('POST', '/login', null, ['email' => 'da-many@example.com'])[1]);
        }
        self::assertSame(5, (int) $this->one("SELECT count(*) FROM statio.magic_links WHERE email = 'da-many@example.com'"));
        self::assertSame('/login?notice=invalid', $this->call('POST', '/login', null, ['email' => 'nonsense'])[1]);
    }

    public function testSigningOutEndsTheSessionOnTheServer(): void
    {
        $cookies = $this->jar['viewer'];
        $this->call('GET', '/logout', 'viewer');
        $this->jar['viewer'] = $cookies;
        self::assertSame('/login', $this->call('GET', '/app', 'viewer')[1]);
    }

    public function testSecondFactor(): void
    {
        self::assertSame('/account/2fa', $this->call('POST', '/account/2fa/start', 'viewer')[1]);
        $pending = json_decode(base64_decode(explode('.', urldecode($this->jar['viewer']['statio_totp_pending']))[0]), true);
        self::assertStringContainsString('notice=bad_code', $this->call('POST', '/account/2fa/confirm', 'viewer', ['code' => '000'])[1]);
        self::assertStringContainsString('notice=enrolled', $this->call('POST', '/account/2fa/confirm', 'viewer', ['code' => self::code($pending['secret'])])[1]);

        $this->jar['viewer'] = [];
        self::assertSame('/auth/2fa', $this->signIn('viewer'));
        self::assertSame('/login', $this->call('GET', '/app', 'viewer')[1], 'the link alone is not enough');
        self::assertStringContainsString('notice=bad_code', $this->call('POST', '/auth/2fa', 'viewer', ['code' => '000000'])[1]);
        $code = self::code($pending['secret'], 1);
        self::assertSame('/app', $this->call('POST', '/auth/2fa', 'viewer', ['code' => $code])[1]);
        self::assertSame(200, $this->call('GET', '/app', 'viewer')[0]);

        $this->signIn('viewer');
        self::assertStringContainsString('notice=bad_code', $this->call('POST', '/auth/2fa', 'viewer', ['code' => $code])[1], 'a code is not accepted twice');
        // Recovery codes are often typed in small letters.
        self::assertSame('/app', $this->call('POST', '/auth/2fa', 'viewer', ['code' => strtolower($pending['codes'][0])])[1]);
        $this->signIn('viewer');
        self::assertStringContainsString('notice=bad_code', $this->call('POST', '/auth/2fa', 'viewer', ['code' => $pending['codes'][0]])[1], 'and works once');

        // An invite link is no way around the code.
        $token = bin2hex(random_bytes(32));
        (new \Statio\Storage\InviteRepository($this->db))->create('da-second', 'da-viewer@example.com', 'viewer', $this->id['owner'], $token, 3600);
        $this->jar['viewer'] = [];
        self::assertSame('/auth/2fa', $this->call('GET', '/invite/accept/' . $token, 'viewer')[1]);
        self::assertSame('/login', $this->call('GET', '/app', 'viewer')[1]);
        $this->db->exec('DELETE FROM statio.login_attempts');
        self::assertSame('/app', $this->call('POST', '/auth/2fa', 'viewer', ['code' => $pending['codes'][1]])[1]);
        self::assertStringContainsString('da-second.example', $this->call('GET', '/app', 'viewer')[2]);

        // Nor does an open browser switch it off.
        $on = fn(): bool => str_contains($this->call('GET', '/account/2fa', 'viewer')[2], 'It is on');
        foreach ([[], ['code' => '000000'], ['code' => $pending['codes'][0]]] as $wrong) {
            self::assertStringContainsString('notice=bad_code', $this->call('POST', '/account/2fa/disable', 'viewer', $wrong)[1]);
        }
        self::assertTrue($on());
        self::assertStringContainsString('notice=disabled', $this->call('POST', '/account/2fa/disable', 'viewer', ['code' => $pending['codes'][2]])[1]);
        self::assertFalse($on());
        for ($i = 0; $i < 3; $i++) $to = $this->call('POST', '/account/2fa/disable', 'viewer', ['code' => '000000'])[1];
        self::assertStringContainsString('notice=rate_limited', $to);
        $this->jar['viewer'] = [];
        self::assertSame('/app', $this->signIn('viewer'));
    }

    /** Anybody could cut two people off from each other. */
    public function testOnlyTheLinkFromTheMailBlocksTheSender(): void
    {
        $blocked = fn(): int => (int) $this->one("SELECT count(*) FROM statio.invite_blocks WHERE email_lower = 'da-stranger@example.com'");
        $link = "/invite/block?inviter={$this->id['owner']}&email=da-stranger%40example.com";
        foreach (['', '&sig=', '&sig[]=a', '&sig=' . hash_hmac('sha256', "invite-block|{$this->id['admin']}|da-stranger@example.com", str_repeat('a', 64))] as $sig) {
            self::assertSame(404, $this->call('GET', $link . $sig)[0]);
        }
        self::assertSame(0, $blocked());
        $link .= '&sig=' . hash_hmac('sha256', "invite-block|{$this->id['owner']}|da-stranger@example.com", str_repeat('a', 64));
        self::assertStringContainsString('<button', $this->call('GET', $link)[2]);
        self::assertSame(0, $blocked(), 'a program that checks mail opens every link');
        self::assertSame(200, $this->call('POST', $link)[0], 'the button, or the unsubscribe of a mail client');
        self::assertSame(1, $blocked());
    }

    public function testAStrangerCannotUseUpTheLinksOfSomebody(): void
    {
        $links = fn(): int => (int) $this->one("SELECT count(*) FROM statio.magic_links WHERE email = 'da-owner@example.com'");
        $before = $links();
        for ($i = 0; $i < 7; $i++) $this->call('POST', '/login', 'stranger', ['email' => 'da-owner@example.com']);
        self::assertSame($before + 5, $links());
        $this->ip = '198.52.' . (++self::$network) . '.7';
        $this->call('POST', '/login', 'owner', ['email' => 'da-owner@example.com']);
        self::assertSame($before + 6, $links());
    }

    public function testNobodyNewGetsInUnlessTheServerIsOpened(): void
    {
        $this->call('POST', '/login', 'stranger', ['email' => 'da-new@example.com']);
        self::assertSame(0, (int) $this->one("SELECT count(*) FROM statio.magic_links WHERE email = 'da-new@example.com'"));
    }

    /** A lead is a text of a stranger: with a free address the server would mail anybody anything. */
    public function testLeadsAreMailedOnlyToPeopleOfTheSite(): void
    {
        $save = fn(string $email): string => $this->call('POST', '/sites/da-site/notifications', 'owner', ['notify_email' => $email, 'notify_enabled' => '1'])[1];
        $now = fn(): string => (string) $this->one("SELECT notify_email FROM statio.sites WHERE id = 'da-site'");
        self::assertStringContainsString('notifications_saved', $save('DA-viewer@example.com'));
        self::assertStringContainsString('not_a_member', $save('da-stranger@example.com'));
        self::assertSame('DA-viewer@example.com', $now());
        $this->db->exec("UPDATE statio.sites SET notify_email = 'old@example.com' WHERE id = 'da-site'");
        self::assertStringContainsString('notifications_saved', $save('old@example.com'), 'one set before stays');
    }

    public function testWhoIsTakenOffTheSiteLeavesNoWayBack(): void
    {
        $open = fn(): int => (int) $this->one("SELECT count(*) FROM statio.site_invites WHERE site_id = 'da-site' AND revoked_at IS NULL");
        $invites = new \Statio\Storage\InviteRepository($this->db);
        $invites->create('da-site', 'da-second@example.com', 'admin', $this->id['admin'], bin2hex(random_bytes(32)), 3600);
        $invites->create('da-site', 'da-third@example.com', 'viewer', $this->id['owner'], bin2hex(random_bytes(32)), 3600);
        self::assertSame(2, $open());
        $this->call('POST', "/sites/da-site/team/members/{$this->id['admin']}/remove", 'owner');
        self::assertSame(1, $open(), 'those of others stay');
    }

    public function testNothingKeepsTheEmailOfWhoLeft(): void
    {
        $mail = 'da-stranger@example.com';
        $this->link('stranger');
        (new \Statio\Storage\InviteRepository($this->db))->create('da-site', $mail, 'viewer', $this->id['owner'], bin2hex(random_bytes(32)), 3600);
        $this->db->exec("INSERT INTO statio.audit_events (action, metadata) VALUES ('invite.sent', '{\"email\": \"{$mail}\", \"role\": \"viewer\"}')");
        (new \Statio\Storage\UserRepository($this->db))->anonymize($this->id['stranger']);
        foreach (["users WHERE email = '{$mail}'", "magic_links WHERE email = '{$mail}'", "site_invites WHERE email_lower = '{$mail}'", "audit_events WHERE metadata::text LIKE '%{$mail}%'"] as $where) {
            self::assertSame(0, (int) $this->one('SELECT count(*) FROM statio.' . $where), $where);
        }
    }

    public function testTheAddressOfWhoSignsInIsShortened(): void
    {
        self::assertSame('1', (string) $this->one("SELECT count(DISTINCT ip) FROM statio.auth_sessions WHERE user_id = {$this->id['owner']} AND host(ip) = '" . preg_replace('/\d+$/', '0', $this->ip) . "'"));
    }

    public function testAListInTheAddressBreaksNothing(): void
    {
        self::assertSame(200, $this->call('GET', '/login?notice[]=sent')[0]);
    }

    // ---- Tokens, the administrator, leaving --------------------------------------------------

    public function testTokensReadOnlyWhatTheyAreFor(): void
    {
        $tokens = new TokenRepository($this->db, str_repeat('a', 64));
        $mint = function (string $who, ?string $site, array $scopes, ?string $until = null) use ($tokens): string {
            [$plain, $prefix, $hash] = $tokens->mintToken();
            $tokens->create($this->id[$who], 'da', $prefix, $hash, $until, $site, $scopes);
            return $plain;
        };
        $status = fn(string $path, ?string $token): int => $this->call('GET', $path, bearer: $token)[0];
        $owner = $mint('owner', null, ['read:stats', 'read:events']);
        $limited = $mint('owner', 'da-site', ['read:stats']);
        self::assertSame([200, 200, 401, 401], [$status('/api/v1/sites/da-site/stats', $owner), $status('/api/v1/sites/da-second/events', $owner), $status('/api/v1/sites', null), $status('/api/v1/sites', 'stk_' . str_repeat('0', 8) . '_' . str_repeat('0', 32))]);
        self::assertSame([200, 404, 403], [$status('/api/v1/sites/da-site/stats', $limited), $status('/api/v1/sites/da-second/stats', $limited), $status('/api/v1/sites/da-site/events', $limited)]);
        self::assertSame(['da-site'], array_column(json_decode($this->call('GET', '/api/v1/sites', bearer: $limited)[2], true)['sites'], 'id'));
        self::assertSame(404, $status('/api/v1/sites/da-site/stats', $mint('stranger', null, ['read:stats'])));
        self::assertSame(401, $status('/api/v1/sites', $mint('owner', null, ['read:stats'], date('c', time() - 60))));
        self::assertSame(400, $status('/api/v1/sites/da-site/stats?range=century', $owner));
        self::assertSame('/login', $this->call('GET', '/app', bearer: $owner)[1], 'a token does not open the dashboard');
    }

    public function testATokenIsShownOnceAndStopsWhenRevoked(): void
    {
        self::assertStringContainsString('notice=bad_name', $this->call('POST', '/account/tokens', 'owner', ['name' => ''])[1]);
        self::assertSame('/account/tokens?notice=created', $this->call('POST', '/account/tokens', 'owner', ['name' => 'da'])[1]);
        preg_match('/stk_[a-f0-9]{8}_[a-f0-9]{32}/', $this->call('GET', '/account/tokens', 'owner')[2], $m);
        self::assertSame(200, $this->call('GET', '/api/v1/sites', bearer: $m[0])[0]);
        $id = $this->one("SELECT id FROM statio.personal_access_tokens WHERE user_id = {$this->id['owner']}");
        $this->call('POST', "/account/tokens/{$id}/revoke", 'stranger');
        self::assertSame(200, $this->call('GET', '/api/v1/sites', bearer: $m[0])[0], 'only its owner can revoke it');
        $this->call('POST', "/account/tokens/{$id}/revoke", 'owner');
        self::assertSame(401, $this->call('GET', '/api/v1/sites', bearer: $m[0])[0]);
    }

    public function testAdministration(): void
    {
        $user = "/admin/users/{$this->id['viewer']}";
        foreach (['/admin/users', $user] as $page) {
            self::assertSame([302, 403, 200], [$this->call('GET', $page)[0], $this->call('GET', $page, 'owner')[0], $this->call('GET', $page, 'root')[0]]);
        }
        $form = ['name' => 'da', 'scopes' => ['read:stats'], 'site_id' => 'da-site'];
        self::assertSame(403, $this->call('POST', "{$user}/tokens", 'owner', $form)[0]);
        self::assertStringContainsString('site_not_accessible', $this->call('POST', "{$user}/tokens", 'root', ['site_id' => 'da-else'] + $form)[1]);
        self::assertSame("{$user}?notice=created", $this->call('POST', "{$user}/tokens", 'root', $form)[1], 'the token is not in the address');
        self::assertSame(1, preg_match('/stk_[a-f0-9]{8}_[a-f0-9]{32}/', $this->call('GET', $user, 'root')[2], $m));
        self::assertSame(200, $this->call('GET', '/api/v1/sites/da-site/stats', bearer: $m[0])[0]);
        self::assertStringContainsString('da-else.example', $this->call('GET', '/app', 'root')[2], 'the administrator sees every site');
    }

    public function testDeletingAnAccount(): void
    {
        self::assertSame('/account?notice=owns_sites', $this->call('POST', '/account/delete', 'owner')[1]);
        [$plain, $prefix, $hash] = ($tokens = new TokenRepository($this->db, str_repeat('a', 64)))->mintToken();
        $tokens->create($this->id['viewer'], 'da', $prefix, $hash);
        $cookies = $this->jar['viewer'];
        self::assertSame('/?deleted=1', $this->call('POST', '/account/delete', 'viewer')[1]);
        $this->jar['viewer'] = $cookies;
        self::assertSame('/login', $this->call('GET', '/app', 'viewer')[1]);
        self::assertSame(401, $this->call('GET', '/api/v1/sites', bearer: $plain)[0], 'its tokens stop too');
        self::assertStringStartsWith('deleted-', $this->one("SELECT email FROM statio.users WHERE id = {$this->id['viewer']}"));
        self::assertSame(0, (int) $this->one("SELECT count(*) FROM statio.site_members WHERE user_id = {$this->id['viewer']}"));
    }

    public function testTheAdminGivesReportsOfOwnSitesOnly(): void
    {
        $data = '/app/data/overview?period=7d&tz=America/Chicago&site=';
        self::assertSame(302, $this->call('GET', '/app')[0]);
        self::assertSame(401, $this->call('GET', $data . 'da-site')[0], 'a script gets an answer it can read, not the sign-in page');
        [$status, , $body] = $this->call('GET', '/app', 'viewer');
        self::assertSame(200, $status);
        self::assertStringContainsString('da-site.example', $body);
        self::assertStringNotContainsString('da-else.example', $body);
        foreach (['overview', 'sources', 'pages', 'pageDays', 'siteFlow', 'countries', 'inARow', 'visitList', 'tags', 'outcomes', 'events', 'eventList', 'outbound', 'stepChoices', 'visitCounts', 'traffic', 'automation', 'longest', 'sites'] as $report) {
            [$status, , $body] = $this->call('GET', "/app/data/{$report}?period=7d&tz=America/Chicago&site=da-site", 'viewer');
            self::assertSame(200, $status, $report);
            self::assertSame(['meta', 'data'], array_keys(json_decode($body, true)), $report);
        }
        self::assertSame(['da-site'], array_column(json_decode($body, true)['data'], 'id'), 'all sites means all of one\'s own');
        // All sites are read together as well, and nobody else's are among them.
        $read = fn(string $report, string $site, string $who = 'viewer'): array => json_decode($this->call('GET', "/app/data/{$report}?period=7d&site={$site}", $who)[2], true)['data'];
        foreach (['overview', 'visitCounts', 'traffic', 'eventList', 'outcomes'] as $report) self::assertEquals($read($report, 'da-site'), $read($report, 'all'), $report);
        self::assertSame(0, $read('overview', 'all', 'stranger')['totals']['people'][0], 'another owner reads only their own');
        self::assertSame(200, $this->call('GET', '/app/data/flow?period=7d&site=da-site&page=%2F', 'viewer')[0]);
        self::assertSame(404, $this->call('GET', '/app/data/flow?period=7d&site=da-else&page=%2F', 'viewer')[0]);
        self::assertSame(404, $this->call('GET', $data . 'da-else', 'viewer')[0]);
        self::assertSame(404, $this->call('GET', $data . 'da-site', 'stranger')[0]);
        $steps = fn(string $json, string $site = 'da-site'): int => $this->call('GET', "/app/data/ownSteps?period=7d&site={$site}&steps=" . rawurlencode($json), 'viewer')[0];
        self::assertSame([200, 400, 400, 404], [$steps('["page","event:purchase"]'), $steps('["visit"]'), $steps(''), $steps('["page"]', 'da-else')]);
        self::assertSame(404, $this->call('GET', '/app/data/visitCard?period=7d&site=da-site', 'viewer')[0], 'only the listed reports can be called');
        self::assertSame(400, $this->call('GET', '/app/data/overview?period=1000d&site=da-site', 'viewer')[0]);
        self::assertSame(400, $this->call('GET', '/app/data/visitList?period=7d&site=da-site&label=anyone', 'viewer')[0]);
        self::assertSame(200, $this->call('GET', '/app/data/visitList?period=7d&site=da-site&label=automation&limit=1000000&offset=-5', 'viewer')[0]);
        self::assertSame(404, $this->call('GET', '/app/data/visitCard?period=7d&site=da-site&id=0', 'viewer')[0]);
        self::assertSame(400, $this->call('GET', '/app/data/overview?period=7d&tz=Mars/Base&site=da-site', 'viewer')[0]);
    }

    public function testLeadsAreForTheirOwnSiteOnly(): void
    {
        $get = fn(string $path, string $who = 'viewer'): array => $this->call('GET', $path, $who);
        foreach (['da-site', 'all'] as $site) {
            $leads = json_decode($get("/app/data/leads?period=7d&site={$site}")[2], true)['data'];
            self::assertSame([$this->lead], array_column($leads, 'id'), $site);
            self::assertSame([$this->visit, 'form', false], [$leads[0]['visit'], $leads[0]['source'], $leads[0]['suspect']]);
        }
        self::assertSame('[]', json_encode(json_decode($get('/app/data/leads?period=7d&site=all', 'stranger')[2], true)['data']), 'all sites means all of one\'s own');
        self::assertSame([404, 404, 400], [$get('/app/data/leads?period=7d&site=da-else')[0], $get('/app/data/leads?period=7d&site=da-site', 'stranger')[0], $get('/app/data/leads?period=1000d&site=da-site')[0]]);
        $card = fn(string $site, string $who = 'viewer'): array => $get("/app/data/leadCard?period=7d&site={$site}&id={$this->lead}", $who);
        self::assertSame('lead@example.com', json_decode($card('da-site')[2], true)['data']['email']);
        self::assertSame([404, 404], [$card('da-else')[0], $card('da-site', 'stranger')[0]]);
        $file = fn(string $more, string $who = 'viewer'): array => $get('/app/leads.csv?period=7d&site=da-site' . $more, $who);
        $row = str_getcsv(explode("\n", trim($file('')[2]))[1], escape: '');
        self::assertSame(["'=da-mark-lead()", 'lead@example.com', '+1 312 555 0100'], array_slice($row, 2, 3), 'a formula is not run by a spreadsheet');
        foreach (['&visit=no' => 1, '&visit=yes' => 2, '&source=other' => 1, '&source=form&clean=1' => 2] as $more => $lines) {
            self::assertCount($lines, explode("\n", trim($file($more)[2])), $more);
        }
        self::assertSame(404, $file('', 'stranger')[0]);
    }

    public function testTheAdminIsRememberedInTheAccount(): void
    {
        $saved = fn(string $who): array => json_decode((string) $this->one("SELECT settings FROM statio.users WHERE id = {$this->id[$who]}"), true);
        $save = fn(string $json, bool $csrf = true): int => $this->call('POST', '/app/settings', 'viewer', ['settings' => $json], null, $csrf)[0];
        self::assertSame(200, $save('{"cards":{"overview:Countries":false},"period":"7d"}'));
        self::assertSame(200, $save('{"period":"90d"}'));
        self::assertEquals(['cards' => ['overview:Countries' => false], 'period' => '90d'], $saved('viewer'), 'one setting leaves the others');
        self::assertSame([], $saved('owner'));
        self::assertSame(400, $save('{"role":"owner"}'));
        foreach (['"Mars/Base"', '5', '["UTC"]', 'null'] as $wrong) self::assertSame(400, $save('{"zone":' . $wrong . '}'), $wrong);
        self::assertSame([200, 200], [$save('{"zone":"Europe/Kyiv"}'), $save('{"zone":""}')]);
        self::assertSame('', $saved('viewer')['zone']);
        self::assertSame(400, $save('not json'));
        self::assertSame(400, $save('{"cards":"' . str_repeat('x', 20001) . '"}'));
        self::assertSame(403, $save('{"period":"7d"}', false));
        self::assertStringContainsString('"period":"90d"', $this->call('GET', '/app', 'viewer')[2]);
    }
}
