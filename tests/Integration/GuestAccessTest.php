<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Storage\AuthSessionRepository;
use Statio\Storage\Database;
use Statio\Storage\InviteRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\TokenRepository;
use Statio\Support\Config;
use Statio\Support\GuestAccess;

/**
 * Real HTTP requests against public/index.php as a guest, a viewer and the owner.
 * Needs a migrated throwaway Postgres (DB_* variables) and STATIO_TEST_DB=1. Rows
 * are committed, because the web server reads them from its own connection, and
 * deleted after each test.
 */
#[CoversClass(GuestAccess::class)]
#[CoversClass(SiteRepository::class)]
final class GuestAccessTest extends TestCase
{
    private const PORT = 8199;

    /** @var resource|null */
    private static $server = null;

    private PDO $db;
    private SiteRepository $sites;
    /** @var array<string,int> */
    private array $users = [];
    private int $session = 0;
    private int $lead = 0;

    public static function setUpBeforeClass(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') return;
        $public = dirname(__DIR__, 2) . '/public';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $public, $public . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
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
        $key = str_repeat('a', 64);
        $this->sites = new SiteRepository($this->db, new SecretBox($key), $key);
        $this->cleanUp();

        foreach (['owner' => 'signup', 'viewer' => 'invite', 'guest' => 'invite'] as $who => $via) {
            $this->users[$who] = (int) $this->one(
                "INSERT INTO statio.users (email, created_via) VALUES ('ga-{$who}@example.com', '{$via}') RETURNING id"
            );
        }
        foreach (['shared', 'private'] as $site) {
            $this->sites->create("ga-{$site}", "ga-{$site}-guid", "ga-{$site}.example", null, $this->users['owner']);
        }
        $this->sites->addMemberIfMissing('ga-shared', $this->users['viewer'], 'viewer');
        $this->inviteGuest(gmdate('Y-m-d'));

        foreach (['shared', 'private'] as $site) {
            $v = $this->one("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ga-{$site}', 'v') RETURNING id");
            $s = $this->one("INSERT INTO statio.sessions (session_token, visitor_id, site_id, is_bot, ip_country, ip_city, utm_source)
                             VALUES ('ga-{$site}', {$v}, 'ga-{$site}', false, 'US', 'Secretcity', 'src-{$site}') RETURNING id");
            $this->db->exec("INSERT INTO statio.pageviews (session_id, site_id, url, url_path, timestamp)
                             VALUES ({$s}, 'ga-{$site}', '/path-{$site}', '/path-{$site}', NOW() - INTERVAL '1 minute')");
            $this->db->exec("INSERT INTO statio.events (session_id, site_id, event_type) VALUES ({$s}, 'ga-{$site}', 'cta_click')");
            $lead = (int) $this->one("INSERT INTO statio.leads (site_id, session_id, request_id, source, name, email)
                                      VALUES ('ga-{$site}', {$s}, gen_random_uuid(), 'form', 'Lead Person', 'lead@example.com') RETURNING id");
            if ($site === 'shared') [$this->session, $this->lead] = [(int) $s, $lead];
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $this->db->exec("DELETE FROM statio.sites WHERE id LIKE 'ga-%'");
        $this->db->exec("DELETE FROM statio.users WHERE email LIKE 'ga-%@example.com'");
    }

    private function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    private function inviteGuest(string $until): void
    {
        $repo = new InviteRepository($this->db);
        $invite = $repo->create('ga-shared', 'ga-guest@example.com', 'guest', $this->users['owner'], bin2hex(random_bytes(16)), 3600, $until);
        $row = $repo->accept($invite['id'], $this->users['guest']);
        $this->sites->addMemberIfMissing('ga-shared', $this->users['guest'], (string) $row['role'], $row['access_until']);
    }

    private function endAccess(): void
    {
        $this->db->exec("UPDATE statio.site_members SET access_until = CURRENT_DATE - 1 WHERE user_id = {$this->users['guest']}");
    }

    /** @return array{0:int, 1:string} status and body */
    private function get(string $path, string $who, string $method = 'GET', ?string $bearer = null, string $body = ''): array
    {
        $headers = ['Content-Type: ' . ($bearer !== null ? 'application/json' : 'application/x-www-form-urlencoded')];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        } else {
            $token = bin2hex(random_bytes(16));
            (new AuthSessionRepository($this->db))->create($token, $this->users[$who], 600, null, null);
            $headers[] = 'Cookie: ' . \Statio\Services\AuthService::COOKIE_NAME . '=' . $token
                . '; ' . \Statio\Server\Middleware\CsrfMiddleware::COOKIE_NAME . '=' . str_repeat('c', 64);
            if ($method === 'POST') $body = '_csrf=' . str_repeat('c', 64) . '&' . $body;
        }
        $html = file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
        ]]));
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0], $m);
        return [(int) $m[1], (string) $html];
    }

    private function url(string $path): string
    {
        return strtr($path, ['{session}' => (string) $this->session, '{lead}' => (string) $this->lead]);
    }


    /** Every other page behind the login. @return array<string,array{string}> */
    public static function closedPages(): array
    {
        $paths = [
            '/dashboard/leads', '/dashboard/leads/export.csv', '/dashboard/leads/{lead}',
            '/dashboard/sessions', '/dashboard/session/{session}', '/dashboard/visitors',
            '/dashboard/events', '/dashboard/conversions', '/dashboard/funnel', '/dashboard/attribution',
            '/dashboard/behavior', '/dashboard/bots',
            '/sites', '/sites/new', '/sites/ga-shared', '/sites/ga-shared/team',
            '/account/tokens', '/admin/users',
        ];
        return array_combine($paths, array_map(static fn($p) => [$p], $paths));
    }


    public function testGuestSeesTheNumbers(): void
    {
        $this->db->exec("UPDATE statio.sessions SET visit_label = 'person', channel = 'referral', origin = 'src-shared' WHERE id = {$this->session}");
        self::assertStringContainsString('src-shared', $this->get('/app/data/sources?period=7d&site=ga-shared', 'guest')[1]);
        self::assertStringContainsString('path-shared', $this->get('/app/data/pages?period=7d&site=ga-shared', 'guest')[1]);
    }

    #[DataProvider('closedPages')]
    public function testEverythingElseIsClosedToAGuest(string $path): void
    {
        [$status, $body] = $this->get($this->url($path), 'guest');
        self::assertSame(404, $status);
        self::assertSame('{"error":"not found"}', $body);
    }

    /** Every report of the admin, by its name in the controller: a new one is closed until somebody opens it on purpose. */
    public function testAGuestReadsOnlyTheTotalsInTheNewAdmin(): void
    {
        $this->db->exec("INSERT INTO statio.events (session_id, site_id, event_type, event_value, metadata) VALUES ({$this->session}, 'ga-shared', 'purchase', 77, '{\"env\":\"live\"}')");
        $this->db->exec("UPDATE statio.sessions SET visit_label = 'person' WHERE id = {$this->session}");
        self::assertStringContainsString('"id":"ga-shared","domain":"ga-shared.example","guest":true', $this->get('/app', 'guest')[1]);
        self::assertStringNotContainsString('ga-private', $this->get('/app', 'guest')[1]);
        $reports = (new \ReflectionClassConstant(\Statio\Server\Controllers\AppController::class, 'REPORTS'))->getValue();
        $open = [];
        foreach ([...$reports, 'sites', 'leads'] as $report) {
            [$status, $body] = $this->get("/app/data/{$report}?period=7d&site=ga-shared&id={$this->session}&page=/&steps=" . rawurlencode('["page"]'), 'guest');
            if ($status !== 404) $open[] = $report;
            if ($report !== 'sites') self::assertSame(404, $this->get("/app/data/{$report}?period=7d&site=ga-private&id=1", 'guest')[0], $report);
            foreach (['Secretcity', 'cta_click', 'purchase', '77', 'Lead Person', 'ga-private'] as $hidden) self::assertStringNotContainsString($hidden, $body, "{$report}: {$hidden}");
        }
        self::assertEqualsCanonicalizing(['sites', 'overview', 'pages', 'pageDays', 'sources', 'countries'], $open);
        // A visit made by an order from a server: its channel would tell the guest how many orders there were.
        $this->db->exec("UPDATE statio.sessions SET channel = 'unknown', origin = 'Unknown' WHERE id = {$this->session}");
        $from = fn(string $who): array => json_decode($this->get('/app/data/sources?period=7d&site=ga-shared', $who)[1], true)['data'];
        self::assertSame(['unknown'], array_column($from('owner')['channels'], 'channel'));
        self::assertSame([[], [], []], [$from('guest')['channels'], $from('guest')['domains'], $from('guest')['campaigns']]);
        $read = fn(string $who): array => json_decode($this->get('/app/data/overview?period=7d&site=ga-shared', $who)[1], true)['data'];
        self::assertSame([1, 0, null], [$read('guest')['totals']['people'][0], $read('guest')['totals']['order'][0], $read('guest')['main']]);
        self::assertSame([1, 'order'], [$read('owner')['totals']['order'][0], $read('owner')['main']], 'the owner sees the order');
        self::assertSame(404, $this->get('/app/leads.csv?period=7d&site=ga-shared', 'guest')[0]);
        // All sites of one who is only a guest: the same few reports, the same without results.
        $all = fn(string $report): array => $this->get("/app/data/{$report}?period=7d&site=all&id={$this->session}", 'guest');
        self::assertSame([200, 404, 404, 404], [$all('overview')[0], $all('visitList')[0], $all('visitCard')[0], $all('events')[0]]);
        self::assertSame($read('guest'), json_decode($all('overview')[1], true)['data']);

        // With a site of their own the addresses are open, the data of the other site is still closed.
        $this->db->exec("UPDATE statio.sites SET owner_id = {$this->users['guest']} WHERE id = 'ga-private'");
        foreach (['visitList', 'events', 'traffic', 'flow', 'leads', 'leadCard'] as $report) {
            self::assertSame([404, 200], [$this->get("/app/data/{$report}?period=7d&site=ga-shared&id={$this->lead}", 'guest')[0], $report === 'leadCard' ? 200 : $this->get("/app/data/{$report}?period=7d&site=ga-private", 'guest')[0]], $report);
        }
        self::assertSame(0, json_decode($all('overview')[1], true)['data']['totals']['people'][0], 'all sites are now those of their own');
        self::assertStringNotContainsString('ga-shared', $this->get('/app/leads.csv?period=7d&site=all', 'guest')[1]);
        self::assertSame(404, $this->get('/app/leads.csv?period=7d&site=ga-shared', 'guest')[0]);
        self::assertSame(0, array_column(json_decode($this->get('/app/data/sites?period=7d', 'guest')[1], true)['data'], null, 'id')['ga-shared']['order'][0]);
    }

    public function testGuestCannotChangeAnything(): void
    {
        $posts = [
            '/sites' => 'domain=mine.example',
            '/sites/ga-shared/delete' => '',
            '/sites/ga-shared/api-secret' => '',
            '/sites/ga-shared/notifications' => 'notify_email=x@example.com',
            '/sites/ga-shared/team/invites' => 'email=x@example.com&role=viewer',
            '/sites/ga-shared/team/members/' . $this->users['guest'] . '/role' => 'role=admin',
            '/account/tokens' => 'name=t',
        ];
        foreach ($posts as $path => $body) {
            self::assertSame(404, $this->get($path, 'guest', 'POST', null, $body)[0], $path);
        }
        self::assertSame('guest', $this->sites->userRoleForSite($this->users['guest'], 'ga-shared'));
    }

    /** The address lock is off for someone with a site of their own; the data lock must hold. */
    public function testGuestWithAnOwnSiteStillGetsNoLeadsOrSessions(): void
    {
        $this->db->exec("UPDATE statio.sites SET owner_id = {$this->users['guest']} WHERE id = 'ga-private'");
        self::assertFalse($this->sites->isGuestOnly($this->users['guest']));

        foreach (['/dashboard/leads/{lead}', '/dashboard/session/{session}', '/sites/ga-shared', '/sites/ga-shared/team'] as $path) {
            self::assertSame(404, $this->get($this->url($path), 'guest')[0], $path);
        }
        foreach (['/sites'] as $path) {
            [$status, $html] = $this->get($path . '?range=24h', 'guest');
            self::assertSame(200, $status, $path);
            // The picker of the frame may name the shared site; the page itself may not.
            $html = preg_replace('~<script type="application/json" id="boot">.*?</script>~s', '', $html);
            self::assertStringNotContainsString('ga-shared', $html, $path);
        }
    }

    public function testApiAndMcpAreClosedToAGuestToken(): void
    {
        $tokens = new TokenRepository($this->db, Config::fromEnv(null)->appKey());
        [$plain, $prefix, $hash] = $tokens->mintToken();
        $tokens->create($this->users['guest'], 't', $prefix, $hash);
        // Control: the same calls work for a viewer, so a refusal below is about the guest.
        [$viewer, $prefix, $hash] = $tokens->mintToken();
        $tokens->create($this->users['viewer'], 't', $prefix, $hash);
        self::assertSame(200, $this->get('/api/v1/sites/ga-shared/stats', '', 'GET', $viewer)[0]);

        self::assertStringNotContainsString('ga-shared', $this->get('/api/v1/sites', '', 'GET', $plain)[1]);
        foreach (['stats', 'events'] as $what) {
            [$status, $body] = $this->get("/api/v1/sites/ga-shared/{$what}", '', 'GET', $plain);
            self::assertContains($status, [403, 404], $what);
            self::assertStringNotContainsString('pageviews', $body);
        }
        $call = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_stats', 'arguments' => ['site_id' => 'ga-shared']]]);
        $body = $this->get('/mcp', '', 'POST', $plain, (string) $call)[1];
        self::assertStringContainsString('"error"', $body);
        self::assertStringNotContainsString('pageviews', $body);
    }

    public function testAccessEndsAfterTheLastDay(): void
    {
        self::assertStringContainsString('ga-shared.example', $this->get('/app', 'guest')[1], 'the last day itself is open');

        $this->endAccess();
        foreach (GuestAccess::PAGES as $path) {
            self::assertStringNotContainsString('-shared', $this->get($path . '?range=24h&site=ga-shared', 'guest')[1], $path);
        }
        self::assertMatchesRegularExpression('~"sites":\[\].*"guest":true~', $this->get('/app', 'guest')[1], 'the page says that the access has ended');
        self::assertSame(404, $this->get('/sites/new', 'guest')[0]);
    }

    public function testRemovedGuestSeesNothing(): void
    {
        $this->sites->removeMember('ga-shared', $this->users['guest']);
        self::assertMatchesRegularExpression('~"sites":\[\].*"guest":true~', $this->get('/app', 'guest')[1], 'the page says that the access has ended');
    }

    public function testInviteLinkLetsANewGuestInUntilTheDate(): void
    {
        $token = bin2hex(random_bytes(16));
        (new InviteRepository($this->db))->create('ga-shared', 'ga-fresh@example.com', 'guest', $this->users['owner'], $token, 3600, '2099-01-31');
        self::assertSame(302, $this->get('/invite/accept/' . $token, 'owner', 'GET', 'no-cookies')[0]);

        $user = (int) $this->one("SELECT id FROM statio.users WHERE email = 'ga-fresh@example.com'");
        self::assertTrue($this->sites->isGuestOnly($user));
        self::assertSame(['ga-shared'], $this->sites->guestSiteIds($user));
        self::assertSame('2099-01-31', $this->one("SELECT access_until FROM statio.site_members WHERE user_id = {$user}"));
    }

    public function testNewInviteMovesTheEndDate(): void
    {
        $this->endAccess();
        $this->inviteGuest(gmdate('Y-m-d', time() + 86400 * 30));
        self::assertSame(['ga-shared'], $this->sites->guestSiteIds($this->users['guest']));
    }

    public function testGuestInviteNeverTouchesAnotherRole(): void
    {
        $viewer = $this->users['viewer'];
        self::assertFalse($this->sites->addMemberIfMissing('ga-shared', $viewer, 'guest', gmdate('Y-m-d')));
        self::assertSame('viewer', $this->sites->userRoleForSite($viewer, 'ga-shared'));
        self::assertFalse($this->sites->updateMemberRole('ga-shared', $this->users['guest'], 'admin'));
    }

    public function testInviteFormNeedsAnEndDateForAGuest(): void
    {
        foreach (['', '2020-01-01', '2030-02-31', 'soon'] as $date) {
            $this->get('/sites/ga-shared/team/invites', 'owner', 'POST', null, 'email=ga-new@example.com&role=guest&access_until=' . $date);
        }
        self::assertSame(0, (int) $this->one("SELECT COUNT(*) FROM statio.site_invites WHERE email = 'ga-new@example.com'"));
        $this->get('/sites/ga-shared/team/invites', 'owner', 'POST', null, 'email=ga-new@example.com&role=guest&access_until=2099-01-31');
        self::assertSame('2099-01-31', $this->one("SELECT access_until FROM statio.site_invites WHERE email = 'ga-new@example.com'"));
        self::assertStringContainsString('guest until 2099-01-31', $this->get('/sites/ga-shared/team', 'owner')[1]);
    }

    public function testOwnerAndViewerKeepEverythingTheyHad(): void
    {
        $this->db->exec("UPDATE statio.sessions SET visit_label = 'person' WHERE id = {$this->session}");
        foreach (['owner', 'viewer'] as $who) {
            foreach (["/app/data/visitCard?site=ga-shared&period=7d&id={$this->session}", "/app/data/leadCard?site=ga-shared&period=7d&id={$this->lead}", '/app/leads.csv?period=7d&site=ga-shared', '/sites/ga-shared', '/sites/ga-shared/team'] as $path) {
                self::assertSame(200, $this->get($path, $who)[0], "{$who} {$path}");
            }
            self::assertStringContainsString('Secretcity', $this->get('/app/data/visitList?site=ga-shared&period=7d', $who)[1]);
            self::assertStringContainsString('cta_click', $this->get('/app/data/events?site=ga-shared&period=7d', $who)[1]);
        }
    }
}
