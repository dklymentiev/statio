<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Storage\Database;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;

/**
 * Everything that writes data into Statio, over real HTTP: the pixel's three endpoints,
 * signed server events and signed leads. Pins what they do today, so that widening the collection
 * cannot change it unnoticed. Needs a freshly migrated Postgres and STATIO_TEST_DB=1.
 */
#[CoversNothing]
final class IngestEndpointsTest extends TestCase
{
    private const PORT = 8197;
    private const SECRET = 'ie-secret-one';
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

    /** @var resource|null */
    private static $server = null;
    /** @var resource|null the pixel for pages without a script is a file of its own */
    private static $gif = null;
    private static int $client = 0;

    private PDO $db;
    private SiteRepository $sites;
    private string $ip;
    /** @var list<string> */
    private array $headers = [];

    public static function setUpBeforeClass(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') return;
        $public = dirname(__DIR__, 2) . '/public';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $public, $public . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        ) ?: null;
        self::$gif = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . (self::PORT + 300), $public . '/t.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes) ?: null;
        foreach ([self::PORT, self::PORT + 300] as $port) for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100_000);
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$server, self::$gif] as $server) if ($server !== null) proc_terminate($server);
    }

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->cleanUp();
        // Each test is a different network, so that they do not share the per-minute limit.
        $this->ip = '198.51.' . (++self::$client) . '.77';
        $key = str_repeat('a', 64);
        $owner = (int) $this->one("INSERT INTO statio.users (email) VALUES ('ie@example.com') RETURNING id");
        $this->sites = new SiteRepository($this->db, new SecretBox($key), $key);
        foreach (['ie-one' => self::SECRET, 'ie-two' => 'ie-secret-two'] as $id => $secret) {
            $this->sites->create($id, $id . '-guid', $id . '.example', null, $owner);
            $this->sites->setApiSecret($id, $secret);
        }
        $this->db->exec("UPDATE statio.sites SET notify_enabled = false WHERE id LIKE 'ie-%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->cleanUp();
    }

    private function cleanUp(): void
    {
        // The partitioned tables do not follow a deleted site.
        foreach (['pageviews', 'events', 'behavior', 'sites'] as $table) {
            $column = $table === 'sites' ? 'id' : 'site_id';
            $this->db->exec("DELETE FROM statio.{$table} WHERE {$column} LIKE 'ie-%'");
        }
        $this->db->exec("DELETE FROM statio.users WHERE email = 'ie@example.com'");
        $this->db->exec("DELETE FROM statio.rate_limits WHERE ip_bucket << '198.51.0.0/16'");
    }

    private function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    private function rows(string $table): int
    {
        return (int) $this->one("SELECT count(*) FROM statio.{$table} WHERE site_id LIKE 'ie-%'");
    }

    /** @return array{0:int, 1:array<string,mixed>} status, decoded body */
    private function post(string $path, string $body, array $headers = [], string $method = 'POST'): array
    {
        $raw = file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, stream_context_create(['http' => [
            'method' => $method, 'content' => $body, 'ignore_errors' => true, 'timeout' => 20,
            'header' => [...$headers, 'Content-Type: text/plain;charset=UTF-8', 'CF-Connecting-IP: ' . $this->ip, 'User-Agent: ' . self::CHROME],
        ]]));
        $this->headers = $http_response_header;
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0], $m);
        return [(int) $m[1], json_decode((string) $raw, true) ?? []];
    }

    private function pageview(array $with = []): array
    {
        return $this->post('/api/collect', json_encode($with + [
            'kind' => 'pageview', 'site_guid' => 'ie-one-guid', 'visitor_token' => 'v1', 'session_token' => 's1',
            'url' => 'https://ie-one.example/a', 'path' => '/a', 'title' => 'A', 'screen_width' => 1920, 'screen_height' => 1080,
        ], JSON_THROW_ON_ERROR));
    }

    private function event(array $with = []): array
    {
        return $this->post('/api/event', json_encode($with + [
            'site_guid' => 'ie-one-guid', 'session_token' => 's1', 'event_type' => 'add_to_cart',
        ], JSON_THROW_ON_ERROR));
    }

    private function checkout(string $type, string $order, float $value): array
    {
        return $this->post('/api/checkout', json_encode(['site_guid' => 'ie-one-guid', 'event_type' => $type, 'order_id' => $order, 'value' => $value, 'currency' => 'USD', 'items' => 1], JSON_THROW_ON_ERROR));
    }

    private function gif(string $page): void
    {
        self::assertStringStartsWith('GIF89a', (string) file_get_contents('http://127.0.0.1:' . (self::PORT + 300) . '/t.gif?s=ie-one-guid', false, stream_context_create(['http' => [
            'timeout' => 20, 'header' => ['Referer: ' . $page, 'CF-Connecting-IP: ' . $this->ip, 'User-Agent: ' . self::CHROME],
        ]])));
    }

    private function signed(string $path, array $payload, string $secret = self::SECRET): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        return $this->post($path, $body, ['X-Statio-Signature: sha256=' . hash_hmac('sha256', $body, $secret)]);
    }

    private function purchase(array $with = [], string $secret = self::SECRET): array
    {
        return $this->signed('/api/ingest/server', $with + [
            'site_guid' => 'ie-one-guid', 'event_type' => 'purchase', 'timestamp' => gmdate('c'), 'metadata' => ['revenue' => 49.5],
        ], $secret);
    }

    private function lead(array $with = [], string $secret = self::SECRET): array
    {
        return $this->signed('/api/leads', $with + [
            'site_guid' => 'ie-one-guid', 'request_id' => '11111111-2222-4333-8444-555555555555', 'consent' => true,
            'email' => 'lead@example.org', 'name' => 'Lead', 'source' => 'contact_form', 'session_token' => 's1',
        ], $secret);
    }

    // ---- /api/collect ----------------------------------------------------

    public function testVisitIsStoredWithItsSourceAndAShortenedAddress(): void
    {
        [$status, $body] = $this->pageview(['url' => 'https://ie-one.example/a?utm_source=news&utm_medium=email&utm_campaign=may', 'query' => '?utm_source=news', 'referrer' => 'https://www.mail.example/x']);
        self::assertSame(200, $status);
        self::assertTrue($body['ok']);
        self::assertSame('news/email/may/f', $this->one("SELECT concat_ws('/', utm_source, utm_medium, utm_campaign, is_bot) FROM statio.sessions WHERE id = " . $body['session_id']));
        self::assertStringContainsString('mail.example', (string) $this->one('SELECT referrer_domain FROM statio.sessions WHERE id = ' . $body['session_id']));
        self::assertSame(self::CHROME, $this->one('SELECT user_agent FROM statio.sessions WHERE id = ' . $body['session_id']));
        self::assertSame(preg_replace('/\.77$/', '.0', $this->ip), $this->one('SELECT host(ip_truncated) FROM statio.sessions WHERE id = ' . $body['session_id']));
        self::assertSame('/a|A', $this->one("SELECT url_path || '|' || title FROM statio.pageviews WHERE id = " . $body['pageview_id']));
        self::assertContains('Access-Control-Allow-Origin: *', $this->headers);
    }

    public function testNextPageJoinsTheVisitAndFirstSourceStays(): void
    {
        $first = $this->pageview()[1];
        // The visit began direct; an ad clicked during it fills the empty source, a later one does not replace it.
        $this->pageview(['url' => 'https://ie-one.example/b?utm_source=first&gclid=c1']);
        $last = $this->pageview(['url' => 'https://ie-one.example/c?utm_source=second&gclid=c2'])[1];
        self::assertSame([$first['visitor_id'], $first['session_id']], [$last['visitor_id'], $last['session_id']]);
        self::assertSame('first/c1|https://ie-one.example/a', $this->one("SELECT utm_source || '/' || click_id || '|' || landing_page FROM statio.sessions WHERE id = " . $first['session_id']));
        self::assertSame(3, (int) $this->one('SELECT total_pageviews FROM statio.visitors WHERE id = ' . $first['visitor_id']));
        self::assertSame($first['visitor_id'], $this->pageview(['session_token' => 's2'])[1]['visitor_id'], 'a new visit of the same person');
    }

    public function testLanguageZoneAndScreenSizeAreKept(): void
    {
        $id = $this->pageview(['language' => 'en-us', 'timezone' => 'America/Chicago'])[1]['session_id'];
        self::assertSame('en-US|America/Chicago|wide', $this->one("SELECT concat_ws('|', language, timezone, screen_class) FROM statio.sessions WHERE id = {$id}"));
    }

    public function testSameTokensOnAnotherSiteAreAnotherPerson(): void
    {
        $one = $this->pageview()[1];
        $two = $this->pageview(['site_guid' => 'ie-two-guid'])[1];
        self::assertNotSame($one['visitor_id'], $two['visitor_id']);
        self::assertNotSame($one['session_id'], $two['session_id']);
    }

    public function testBrowserSignsRaiseTheBotScore(): void
    {
        $id = $this->pageview(['bot_signals' => ['webdriver' => true, 'headless_ua' => true, 'no_languages' => true, 'no_plugins' => true]])[1]['session_id'];
        self::assertGreaterThanOrEqual(40, (int) $this->one("SELECT bot_score FROM statio.sessions WHERE id = {$id}"));
        self::assertTrue((bool) $this->one("SELECT bot_signals::text LIKE '%webdriver%' FROM statio.sessions WHERE id = {$id}"));
    }

    /** @return iterable<string, array{0:string, 1:int}> */
    public static function badVisits(): iterable
    {
        yield 'empty body' => ['', 400];
        yield 'not json' => ['hello', 400];
        yield 'unknown site' => ['{"site_guid":"nope","visitor_token":"v","session_token":"s"}', 400];
        yield 'no visitor' => ['{"site_guid":"ie-one-guid","session_token":"s"}', 400];
        yield 'no session' => ['{"site_guid":"ie-one-guid","visitor_token":"v"}', 400];
        yield 'too large' => [str_repeat('x', 65537), 413];
    }

    #[DataProvider('badVisits')]
    public function testBadVisitIsRefusedAndLeavesNothing(string $body, int $expected): void
    {
        self::assertSame($expected, $this->post('/api/collect', $body)[0]);
        self::assertSame(0, $this->rows('visitors') + $this->rows('sessions'));
    }

    /** @return iterable<string, array{0:array<string,mixed>}> */
    public static function oddVisits(): iterable
    {
        yield 'long title' => [['title' => str_repeat('t', 3000)]];
        yield 'long address' => [['url' => 'https://ie-one.example/' . str_repeat('u', 5000), 'path' => '/' . str_repeat('u', 5000)]];
        yield 'long campaign' => [['url' => 'https://ie-one.example/?utm_source=s&utm_campaign=' . str_repeat('c', 1000)]];
        yield 'long source and medium' => [['url' => 'https://ie-one.example/?utm_source=' . str_repeat('s', 200) . '&utm_medium=' . str_repeat('m', 200)]];
        yield 'rubbish about the browser' => [['language' => str_repeat('x', 300), 'timezone' => ['a'], 'screen_width' => 'wide']];
        yield 'long click id' => [['url' => 'https://ie-one.example/?gclid=' . str_repeat('g', 1000)]];
        yield 'long referrer' => [['referrer' => 'https://ref.example/' . str_repeat('r', 5000)]];
        yield 'letters of any language' => [['title' => 'Виски 威士忌', 'url' => 'https://ie-one.example/?utm_campaign=' . rawurlencode('Осень')]];
    }

    /** @param array<string,mixed> $with */
    #[DataProvider('oddVisits')]
    public function testUnusualVisitIsNotLost(array $with): void
    {
        [$status, $body] = $this->pageview($with);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(1, $this->rows('pageviews'));
    }

    public function testPhpErrorsAreNotShownToVisitors(): void
    {
        // An array where text belongs makes PHP complain.
        $answer = (string) file_get_contents('http://127.0.0.1:' . self::PORT . '/api/collect', false, stream_context_create(['http' => [
            'method' => 'POST', 'content' => '{"site_guid":["x"]}', 'header' => 'Content-Type: text/plain', 'ignore_errors' => true, 'timeout' => 20,
        ]]));
        self::assertSame(['ok' => false, 'error' => 'unknown site'], json_decode($answer, true), $answer);
    }

    // ---- /api/event, /api/behavior ---------------------------------------

    public function testEventBelongsToItsVisitAndIsCleanedOfPersonalData(): void
    {
        $session = $this->pageview()[1]['session_id'];
        [$status, $body] = $this->event(['metadata' => ['value' => 42.98, 'category' => 'mugs', 'action' => 'click', 'label' => 'hero', 'email' => 'a@b.c', 'item' => 'Blue mug']]);
        self::assertSame(200, $status);
        self::assertSame("{$session}/add_to_cart/mugs/click/hero/42.98", $this->one("SELECT concat_ws('/', session_id, event_type, event_category, event_action, event_label, event_value) FROM statio.events WHERE id = " . $body['event_id']));
        $meta = (string) $this->one('SELECT metadata FROM statio.events WHERE id = ' . $body['event_id']);
        self::assertStringContainsString('Blue mug', $meta);
        self::assertStringNotContainsString('a@b.c', $meta);
    }

    /** The pixel itself puts `address` into every email_click, which the cleaning removes. */
    public function testEmailClickIsNotLost(): void
    {
        $this->pageview();
        [, $body] = $this->event(['event_type' => 'email_click', 'metadata' => ['address' => 'hi@ie-one.example', 'label' => 'footer']]);
        self::assertTrue($body['ok'] ?? null);
        self::assertSame('email_click/footer', $this->one("SELECT event_type || '/' || event_label FROM statio.events WHERE site_id = 'ie-one'"));
    }

    public function testEventWithoutItsVisitIsRefused(): void
    {
        $this->pageview();
        self::assertSame(400, $this->event(['session_token' => 'other'])[0]);
        self::assertSame(400, $this->event(['site_guid' => 'ie-two-guid'])[0], 'a visit of another site');
        self::assertSame(400, $this->event(['event_type' => ''])[0]);
        self::assertSame(0, $this->rows('events'));
    }

    public function testDailyCapStopsEventsAndIsAudited(): void
    {
        $this->pageview();
        $audited = (int) $this->one("SELECT count(*) FROM statio.audit_events WHERE action = 'pixel.cap_exceeded' AND target_id = 'ie-one'");
        $this->db->exec("UPDATE statio.sites SET daily_event_cap = 1 WHERE id = 'ie-one'");
        self::assertSame(200, $this->event()[0]);
        self::assertSame(429, $this->event()[0]);
        self::assertSame(1, $this->rows('events'));
        self::assertSame($audited + 1, (int) $this->one("SELECT count(*) FROM statio.audit_events WHERE action = 'pixel.cap_exceeded' AND target_id = 'ie-one'"));
    }

    public function testBusyNetworkIsStoppedOnEveryEndpoint(): void
    {
        $this->pageview();
        $this->gif('https://ie-one.example/no-script');
        self::assertSame(2, $this->rows('pageviews'));
        // This minute and the next one, in case the clock turns over during the test.
        $this->db->exec("INSERT INTO statio.rate_limits (ip_bucket, minute_key, requests)
            SELECT set_masklen('{$this->ip}'::inet, 32) - 77, date_trunc('minute', now()) + n * interval '1 minute', 500 FROM generate_series(0, 1) n
            ON CONFLICT (ip_bucket, minute_key) DO UPDATE SET requests = 500");
        self::assertSame(429, $this->pageview()[0]);
        self::assertSame(429, $this->event()[0]);
        self::assertSame(429, $this->post('/api/behavior', '{"site_guid":"ie-one-guid","session_token":"s1"}')[0]);
        $this->gif('https://ie-one.example/no-script');
        self::assertSame(2, $this->rows('pageviews'));
    }

    /** Anybody may send events and started checkouts; a flood of them must not stop the money. */
    public function testAFloodOfTheOpenEndpointsStopsNoOrder(): void
    {
        $this->pageview();
        $this->db->exec("UPDATE statio.sites SET daily_event_cap = 1 WHERE id = 'ie-one'");
        self::assertSame([200, 429], [$this->event()[0], $this->event()[0]]);
        self::assertSame([202, 429], [$this->checkout('checkout_start', 'S-1', 5)[0], $this->checkout('checkout_start', 'S-2', 5)[0]]);
        self::assertSame(202, $this->checkout('purchase', 'O-1', 20)[0]);
        self::assertSame(202, $this->purchase()[0], 'signed');
        self::assertSame([429, 429], [$this->checkout('purchase', 'O-2', 20)[0], $this->purchase(['metadata' => ['revenue' => 1]])[0]], 'each still has its own limit');
    }

    public function testAForgedPurchaseCannotChangeTheMoneyMuch(): void
    {
        $this->pageview();
        $this->db->exec("UPDATE statio.sites SET hourly_revenue_cap_cents = 60000 WHERE id = 'ie-one'");
        $buy = fn(mixed $value): int => $this->event(['event_type' => 'purchase', 'metadata' => ['value' => $value]])[0];
        self::assertSame([400, 400, 400], [$buy(-5), $buy(120.01), $buy('1e999')], 'negative, over the most for one order, endless');
        self::assertSame([200, 200, 200, 200, 200, 429], array_map($buy, [110, 110, 110, 110, 110, 110]), 'over the hour');
        self::assertSame(200, $this->event(['event_type' => 'purchase'])[0], 'a purchase without an amount');
        self::assertSame(200, $this->event(['event_type' => 'add_to_cart', 'metadata' => ['value' => 5000]])[0], 'no money');
        self::assertSame(202, $this->checkout('purchase', 'O-1', 110)[0]);
        self::assertSame(550.0 + 110, (float) $this->one("SELECT sum(event_value) FROM statio.events WHERE site_id = 'ie-one' AND event_type = 'purchase'"));
    }

    /** One sender with made-up orders must not stop the orders of everybody else. */
    public function testOneNetworkCannotFillTheHourOfTheShop(): void
    {
        $this->db->exec("UPDATE statio.sites SET hourly_revenue_cap_cents = 100000 WHERE id = 'ie-one'");
        self::assertSame([202, 202, 429], array_map(fn(string $o): int => $this->checkout('purchase', $o, 200)[0], ['F-1', 'F-2', 'F-3']));
        $this->ip = '198.51.' . (++self::$client) . '.77';
        self::assertSame(202, $this->checkout('purchase', 'O-1', 49)[0]);
    }

    public function testRefusalsAreNotedOnceAMinute(): void
    {
        $noted = fn(): int => (int) $this->one("SELECT count(*) FROM statio.audit_events WHERE action = 'ingest.rejected' AND target_id = 'ie-one'");
        $before = $noted();
        for ($i = 0; $i < 5; $i++) self::assertSame(401, $this->purchase(secret: 'wrong')[0]);
        self::assertSame($before + 1, $noted());
    }

    /** Without a time in it a signed order could be sent again when the short memory is over. */
    public function testAnOrderIsRememberedForMonths(): void
    {
        self::assertSame(202, $this->purchase(['timestamp' => null, 'metadata' => ['order_id' => 'R-1', 'revenue' => 5]])[0]);
        self::assertSame(202, $this->purchase(['timestamp' => null, 'metadata' => ['revenue' => 5]])[0]);
        self::assertSame('1/1', $this->one("SELECT count(*) FILTER (WHERE expires_at > now() + interval '80 days') || '/' || count(*) FILTER (WHERE expires_at < now() + interval '1 hour') FROM statio.ingest_replay_cache WHERE site_id = 'ie-one'"));
    }

    public function testAnOrderNumberUsedWithAnotherAmountIsNoticed(): void
    {
        $told = fn(string $action): int => (int) $this->one("SELECT count(*) FROM statio.audit_events WHERE action = 'checkout.{$action}' AND target_id = 'ie-one'");
        [$again, $differs] = [$told('idempotent_retry'), $told('amount_differs')];
        foreach ([10, 10, 25] as $value) self::assertSame(202, $this->checkout('purchase', 'O-1', $value)[0]);
        self::assertSame([$again + 1, $differs + 1, 1], [$told('idempotent_retry'), $told('amount_differs'), $this->rows('events')]);
        self::assertSame(['1000', '2500'], explode('/', $this->one("SELECT concat_ws('/', metadata->>'first_value_cents', metadata->>'value_cents') FROM statio.audit_events WHERE action = 'checkout.amount_differs' ORDER BY id DESC LIMIT 1")));
    }

    /** The reports put the path after the domain, where "@evil.example" would be another site. */
    public function testAPagePathStaysOnTheSiteAndTextsHaveALength(): void
    {
        $long = str_repeat('é', 2500);
        $id = $this->pageview(['path' => '@evil.example/login', 'url' => 'https://ie-one.example/?' . $long, 'query' => $long, 'title' => $long, 'referrer' => 'https://r.example/' . $long])[1]['pageview_id'];
        self::assertSame('/@evil.example/login|2048|2048|512', $this->one("SELECT concat_ws('|', url_path, length(url), length(url_query), length(title)) FROM statio.pageviews WHERE id = {$id}"));
        self::assertSame('2048|2048', $this->one("SELECT concat_ws('|', length(landing_page), length(referrer)) FROM statio.sessions WHERE site_id = 'ie-one'"));
        $id = $this->pageview(['path' => ['a'], 'title' => ['b'], 'query' => null])[1]['pageview_id'];
        self::assertSame('t', $this->one("SELECT CASE WHEN num_nonnulls(url_path, title, url_query) = 0 THEN 't' END FROM statio.pageviews WHERE id = {$id}"));
        $this->gif('evil.example');
        self::assertSame('/evil.example', $this->one("SELECT url_path FROM statio.pageviews WHERE site_id = 'ie-one' ORDER BY id DESC LIMIT 1"));
    }

    public function testAForgedCloudflareHeaderIsNotTheAddress(): void
    {
        $id = $this->post('/api/collect', '{"site_guid":"ie-one-guid","visitor_token":"v","session_token":"s"}', ['X-Forwarded-For: 198.51.200.9'])[1]['session_id'];
        self::assertSame('198.51.200.0', $this->one("SELECT host(ip_truncated) FROM statio.sessions WHERE id = {$id}"));
    }

    public function testBehaviourIsStoredOnTheLastPage(): void
    {
        $this->pageview();
        $page = $this->pageview(['path' => '/b'])[1];
        $sent = ['scroll_depth' => 80, 'scroll_direction_changes' => 2, 'mouse_distance_px' => 900, 'mouse_direction_changes' => 5,
            'mouse_straight_line_ratio' => 40, 'clicks' => 3, 'keystrokes' => 7, 'time_to_first_move_ms' => 100,
            'time_to_first_click_ms' => 200, 'time_to_first_scroll_ms' => 300, 'time_on_page_ms' => 4000];
        self::assertSame(200, $this->post('/api/behavior', json_encode($sent + ['site_guid' => 'ie-one-guid', 'session_token' => 's1']))[0]);
        $row = $this->db->query("SELECT * FROM statio.behavior WHERE site_id = 'ie-one'")->fetch(PDO::FETCH_ASSOC);
        self::assertEquals($sent, array_intersect_key($row, $sent));
        self::assertEquals([$page['session_id'], $page['pageview_id']], [$row['session_id'], $row['pageview_id']]);
        self::assertSame(400, $this->post('/api/behavior', '{"site_guid":"ie-two-guid","session_token":"s1"}')[0]);
    }

    public function testLaterBehaviourOfTheSamePageUpdatesItsRow(): void
    {
        $page = $this->pageview()[1]['pageview_id'];
        $send = fn(array $with): int => $this->post('/api/behavior', json_encode($with + ['site_guid' => 'ie-one-guid', 'session_token' => 's1']))[0];
        self::assertSame(200, $send(['page_key' => 'p1', 'clicks' => 1, 'touches' => 2, 'active_ms' => 500, 'load_ms' => 700]));
        $this->pageview(['path' => '/b']);
        self::assertSame(200, $send(['page_key' => 'p1', 'clicks' => 4, 'touches' => 2, 'active_ms' => 900, 'synthetic_events' => 1]));
        $send(['page_key' => 'p1', 'clicks' => 3]);   // an earlier beacon that came late
        $send(['page_key' => 'p2', 'clicks' => 9]);
        self::assertSame("p1/{$page}/4/2/900/700/1", $this->one("SELECT concat_ws('/', page_key, pageview_id, clicks, touches, engaged_time_ms, load_ms, synthetic_events) FROM statio.behavior WHERE page_key = 'p1'"));
        self::assertSame(2, $this->rows('behavior'));
    }

    public function testBehaviourOfAnOldPixelAndRubbishAreStored(): void
    {
        $this->pageview();
        $old = ['site_guid' => 'ie-one-guid', 'session_token' => 's1', 'clicks' => 1];
        self::assertSame(200, $this->post('/api/behavior', json_encode($old))[0]);
        self::assertSame(200, $this->post('/api/behavior', json_encode($old))[0]);
        self::assertSame(2, $this->rows('behavior'), 'no key: every beacon is its own row, as before');
        self::assertSame(200, $this->post('/api/behavior', json_encode(['clicks' => 1e30, 'scroll_depth' => 900, 'touches' => 'x', 'load_ms' => -5, 'page_key' => ['a']] + $old))[0]);
        self::assertSame('2147483647/100/0', $this->one("SELECT concat_ws('/', clicks, scroll_depth, touches, load_ms) FROM statio.behavior WHERE site_id = 'ie-one' ORDER BY id DESC LIMIT 1"));
    }

    public function testOnlyCollectorsAnswerOtherOrigins(): void
    {
        foreach (['/api/collect', '/api/event', '/api/behavior', '/api/checkout'] as $path) {
            self::assertSame(204, $this->post($path, '', method: 'OPTIONS')[0]);
            self::assertContains('Access-Control-Allow-Origin: *', $this->headers, $path);
        }
        foreach (['/api/ingest/server', '/api/leads', '/sites', '/dashboard'] as $path) {
            $this->post($path, '', method: 'OPTIONS');
            self::assertStringNotContainsString('Access-Control-Allow-Origin', implode("\n", $this->headers), $path);
        }
    }

    // ---- /api/ingest/server ----------------------------------------------

    public function testSignedPurchaseIsStoredWithMoneyOnTheVisitOfItsOwnSite(): void
    {
        $session = $this->pageview()[1]['session_id'];
        [$status, $body] = $this->purchase(['bridge_id' => 's1']);
        self::assertSame([202, true], [$status, $body['bridge_matched']]);
        self::assertSame("{$session}/purchase/49.50", $this->one("SELECT concat_ws('/', session_id, event_type, event_value::numeric(10,2)) FROM statio.events WHERE id = " . $body['event_id']));

        [$status, $body] = $this->purchase(['site_guid' => 'ie-two-guid', 'bridge_id' => 's1'], 'ie-secret-two');
        self::assertSame([202, false], [$status, $body['bridge_matched']], 'a visit of another site is never matched');
    }

    public function testSignatureAndReplay(): void
    {
        self::assertSame(401, $this->purchase(secret: 'wrong')[0]);
        self::assertSame(401, $this->purchase(secret: 'ie-secret-two')[0], 'the key of another site');
        self::assertSame(401, $this->post('/api/ingest/server', '{"site_guid":"ie-one-guid","event_type":"purchase"}')[0]);
        self::assertSame(0, $this->rows('events'));
        $same = ['timestamp' => gmdate('c')];
        self::assertSame(202, $this->purchase($same)[0]);
        self::assertSame(409, $this->purchase($same)[0]);
        self::assertSame(1, $this->rows('events'));
    }

    public function testOldKeyWorksUntilItsGraceEnds(): void
    {
        $this->sites->rotateApiSecret('ie-one', 'ie-secret-new');
        self::assertSame(202, $this->purchase(['metadata' => ['revenue' => 1]], 'ie-secret-new')[0]);
        self::assertSame(202, $this->purchase(['metadata' => ['revenue' => 2]])[0]);
        $this->db->exec("UPDATE statio.sites SET api_secret_previous_expires_at = now() - interval '1 minute' WHERE id = 'ie-one'");
        self::assertSame(401, $this->purchase(['metadata' => ['revenue' => 3]])[0]);
    }

    public function testServerEventLimits(): void
    {
        self::assertSame(400, $this->purchase(['timestamp' => gmdate('c', time() - 3600)])[0], 'too old');
        self::assertSame(400, $this->purchase(['event_type' => 'Bad Type'])[0]);
        self::assertSame(400, $this->purchase(['metadata' => ['email' => 'a@b.c']])[0], 'personal data');
        self::assertSame(400, $this->purchase(['bridge_id' => 'a b'])[0]);
        self::assertSame(413, $this->purchase(['metadata' => ['x' => str_repeat('x', 9000)]])[0]);
        $this->db->exec("UPDATE statio.sites SET hourly_revenue_cap_cents = 6000 WHERE id = 'ie-one'");
        self::assertSame(202, $this->purchase()[0]);
        self::assertSame(429, $this->purchase(['metadata' => ['revenue' => 20]])[0], 'over the hourly revenue');
        self::assertSame(1, $this->rows('events'));
    }

    // ---- /api/leads ------------------------------------------------------

    public function testLeadIsKeptOnceWithItsVisitAndCountsAsAForm(): void
    {
        $session = $this->pageview()[1]['session_id'];
        [$status, $body] = $this->lead();
        self::assertSame([200, false, true, false], [$status, $body['duplicate'], $body['session_matched'], $body['is_suspect']]);
        self::assertSame("{$session}/lead@example.org", $this->one("SELECT session_id || '/' || email FROM statio.leads WHERE id = " . $body['lead_id']));
        self::assertTrue($this->lead()[1]['duplicate']);
        self::assertSame(1, $this->rows('leads'));
        self::assertSame("{$session}/form_submit/contact_form", $this->one("SELECT concat_ws('/', session_id, event_type, event_label) FROM statio.events WHERE site_id = 'ie-one'"));
        self::assertFalse((bool) $this->one("SELECT metadata::text LIKE '%example.org%' FROM statio.events WHERE site_id = 'ie-one'"), 'no personal data in events');
    }

    public function testLeadFromABotVisitIsKeptButMarked(): void
    {
        $id = $this->pageview()[1]['session_id'];
        $this->db->exec("UPDATE statio.sessions SET bot_score = 70 WHERE id = {$id}");
        self::assertTrue($this->lead()[1]['is_suspect']);
        self::assertSame(1, $this->rows('leads'));
    }

    public function testRefusedLeads(): void
    {
        self::assertSame(401, $this->lead(secret: 'wrong')[0]);
        self::assertSame(400, $this->lead(['consent' => false])[0]);
        self::assertSame(400, $this->lead(['email' => null])[0], 'no way to answer');
        self::assertSame(400, $this->lead(['email' => 'not-an-email'])[0]);
        self::assertSame(400, $this->lead(['request_id' => 'x'])[0]);
        self::assertSame(200, $this->lead(['_h' => 'filled by a bot'])[0], 'the trap does not show itself');
        self::assertSame(0, $this->rows('leads'));
    }
}
