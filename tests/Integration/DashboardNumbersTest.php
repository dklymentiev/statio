<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Services\DashboardService;
use Statio\Storage\Database;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;

/**
 * Every report on one small data set counted by hand, so that a rewrite of the reports shows what it
 * changed. Rolled back at the end; needs a migrated throwaway Postgres and STATIO_TEST_DB=1.
 *
 *   A  ten days ago  /                                             iOS
 *      3 h ago       /, /shop; add_to_cart 10, phone_click         from google.com, US, iOS, 80% scroll, 60 s
 *   B  2 h ago       /; checkout_start                             news/email/dec, "tea", DE, Windows, 40%, 20 s
 *      1 h ago       purchase 50, sent by the shop's server        brought by the visit above
 *   C  90 min ago    /                                             Googlebot, US
 *   Another owner's site has a visit and a purchase of 999 that must never show.
 */
#[CoversClass(DashboardService::class)]
final class DashboardNumbersTest extends TestCase
{
    private PDO $db;
    private DashboardService $reports;
    private int $owner;
    /** @var array<string,int> */
    private array $visit = [];

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->db->beginTransaction();
        $key = str_repeat('a', 64);
        $sites = new SiteRepository($this->db, new SecretBox($key), $key);
        foreach (['dn-other', 'dn-site'] as $site) {
            $this->owner = (int) $this->db->query("INSERT INTO statio.users (email) VALUES ('{$site}@example.com') RETURNING id")->fetchColumn();
            $sites->create($site, "{$site}-guid", "{$site}.example", null, $this->owner);
        }
        $this->visit('dn-site', 'A', 'old', 14400, "os = 'iOS'", ['/']);
        $this->visit('dn-site', 'A', 'a', 180, "os = 'iOS', referrer_domain = 'google.com', source = 'google.com', ip_country = 'US'", ['/', '/shop'], ['add_to_cart' => 10, 'phone_click' => null], [80, 60000, 500, 2]);
        $this->visit('dn-site', 'B', 'b', 120, "os = 'Windows', utm_source = 'news', utm_medium = 'email', utm_campaign = 'dec', utm_term = 'tea', source = 'news', ip_country = 'DE'", ['/'], ['checkout_start' => null], [40, 20000, 100, 0]);
        $this->visit('dn-site', 'B', 'ck-b', 60, "source = 'news', source_session_id = {$this->visit['b']}, landing_page = '/checkout'", [], ['purchase' => 50]);
        $this->visit('dn-site', 'C', 'c', 90, "is_bot = true, bot_score = 100, bot_signals = '{\"ua_bot_pattern\":100}', user_agent = 'Googlebot', ip_country = 'US'", ['/']);
        $this->visit('dn-other', 'Z', 'z', 30, "source = 'evil'", ['/secret'], ['purchase' => 999]);
        $this->reports = new DashboardService($this->db, $sites);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->db->rollBack();
    }

    private function visit(string $site, string $visitor, string $token, int $minutesAgo, string $set, array $pages, array $events = [], ?array $behaviour = null): void
    {
        // Counted back from the start of the hour: the hourly chart must not depend on the minute.
        $ago = fn(int $later): string => "date_trunc('hour', now()) - interval '" . ($minutesAgo - $later) . " minutes'";
        $id = (int) $this->db->query(
            "WITH v AS (INSERT INTO statio.visitors (site_id, visitor_token, first_seen_at) VALUES ('{$site}', '{$visitor}', {$ago(0)})
                        ON CONFLICT (site_id, visitor_token) DO UPDATE SET last_seen_at = {$ago(0)} RETURNING id)
             INSERT INTO statio.sessions (site_id, visitor_id, session_token, started_at, last_activity_at) SELECT '{$site}', id, '{$token}', {$ago(0)}, {$ago(0)} FROM v RETURNING id"
        )->fetchColumn();
        $this->visit[$token] = $id;
        $this->db->exec("UPDATE statio.sessions SET {$set} WHERE id = {$id}");
        foreach ($pages as $i => $path) {
            $this->db->exec("INSERT INTO statio.pageviews (site_id, session_id, url, url_path, timestamp) VALUES ('{$site}', {$id}, 'https://{$site}.example{$path}', '{$path}', {$ago($i)})");
        }
        $later = 5;
        foreach ($events as $type => $value) {
            $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type, event_value, timestamp) VALUES ('{$site}', {$id}, '{$type}', " . ($value ?? 'NULL') . ", {$ago($later++)})");
        }
        if ($behaviour !== null) {
            $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, scroll_depth, time_on_page_ms, mouse_distance_px, clicks) VALUES ('{$site}', {$id}, " . implode(', ', $behaviour) . ')');
        }
    }

    /** @return iterable<string, array{0:string, 1:array, 2:list<string>, 3:list<string>}> report, arguments, "column values" of its rows in order */
    public static function tables(): iterable
    {
        foreach ([
            ['topPages', ['24h'], 'path views visitors', ['/ 3 3', '/shop 1 1']],
            ['topPages', ['30d'], 'path views visitors', ['/ 4 3', '/shop 1 1']],
            ['topSources', ['24h'], 'source sessions', ['news 2', '(direct) 1', 'google.com 1']],
            ['funnel', ['24h', ['pageview', 'event:checkout_start']], 'step sessions drop_from_prev_pct', ['pageview 3 0', 'event:checkout_start 1 66.67']],
            // Three visits opened a page; only a then put something in the cart, and nobody paid after that.
            ['funnel', ['24h', ['pageview', 'event:add_to_cart', 'event:purchase'], 'dn-site'], 'step sessions drop_from_prev_pct', ['pageview 3 0', 'event:add_to_cart 1 66.67', 'event:purchase 0 100']],
            ['topEvents', ['24h'], 'event_type count unique_sessions', ['add_to_cart 1 1', 'checkout_start 1 1', 'phone_click 1 1', 'purchase 1 1']],
            ['recentEvents', ['24h', null], 'event_type event_value visitor_token', ['purchase 50 B', 'checkout_start _ B', 'phone_click _ A', 'add_to_cart 10 A']],
            ['recentEvents', ['24h', 'purchase'], 'event_type event_value', ['purchase 50']],
            ['keywords', ['24h'], 'keyword source paid sessions', ['tea news - 1']],
            ['cartEvents', ['24h'], 'type value keyword source referrer landing', ['purchase 50 tea news  _', 'checkout_start _ tea news  /', 'add_to_cart 10  direct google.com /']],
            ['cartEventsBreakdown', ['24h'], 'event_type keyword source events', ['add_to_cart (none) direct 1', 'checkout_start tea news 1', 'purchase tea news 1']],
            ['eventsByKeyword', ['24h', ['phone_click']], 'event_type keyword referrer unique_visitors', ['phone_click (none) google.com 1']],
            ['visitorEvents', ['dn-site', 'A', '24h'], 'event_type event_value', ['add_to_cart 10', 'phone_click _']],
            ['conversionsByKeyword', ['24h'], 'keyword source conversions revenue', ['tea news 1 50']],
        ] as [$report, $args, $columns, $rows]) {
            yield "{$report} " . json_encode($args) => [$report, $args, $rows, explode(' ', $columns)];
        }
    }

    #[DataProvider('tables')]
    public function testRowsOfAReport(string $report, array $args, array $rows, array $columns): void
    {
        $found = $this->reports->$report($this->owner, ...$args);
        $lines = array_map(fn(array $r): string => implode(' ', array_map(function (string $c) use ($r): string {
            self::assertArrayHasKey($c, $r);
            return (string) ($r[$c] ?? '_');
        }, $columns)), $found);
        if (in_array($report, ['topSources', 'topEvents', 'cartEventsBreakdown'], true)) {
            sort($lines);   // rows with equal counts come in any order
            sort($rows);
        }
        self::assertSame($rows, $lines);
    }

    public function testTotals(): void
    {
        self::assertSame(['visitors' => 3, 'sessions' => 3, 'pageviews' => 4, 'bots' => 1], $this->reports->stats($this->owner, '24h'));
    }

    public function testSomebodyElsesVisitorStaysClosed(): void
    {
        self::assertSame([], $this->reports->visitorEvents($this->owner, 'dn-other', 'Z', '24h'));
    }
}
