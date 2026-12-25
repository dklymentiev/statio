<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Services\ReportService;
use Statio\Storage\Database;
use Statio\Support\Config;

/**
 * The six reports on a data set counted by hand. Seven days, counted back from now; "before" is the
 * seven days before them. Rolled back at the end; needs a migrated throwaway Postgres.
 *
 *   A  2 days ago  Google, US     / read to the end, /shop; cart, checkout, two clicks to buy.example, one to our own shop
 *                  order of 50 by the shop's server, brought by the visit above; /thanks; then a refund of 20
 *   B  3 days ago  ChatGPT, DE    /; signs up, taps the phone twice
 *   U  1 day ago   order of 30 of somebody never seen on the site
 *   D  9 days ago  direct, US     /; leaves a lead
 *   automation and an unclear visit, 1 day ago; the automation leaves a lead and taps the phone
 *   With no visit: a sign-up, a lead, a suspect lead, an order for nothing, two orders of test servers
 *   Another site has an order of 999 that must never show.
 */
#[CoversClass(ReportService::class)]
final class ReportServiceTest extends TestCase
{
    private PDO $db;
    private ReportService $report;

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->db->beginTransaction();
        $owner = (int) $this->db->query("INSERT INTO statio.users (email) VALUES ('rs@example.com') RETURNING id")->fetchColumn();
        $this->db->exec("INSERT INTO statio.sites (id, guid, domain, owner_id) VALUES ('rs-site', 'rs-guid', 'www.rs.example', {$owner}), ('rs-other', 'rs-other-guid', 'other.example', {$owner})");

        $a = $this->visit('A', 48, 'person', 'search', 'Google', 'US');
        $this->page($a, 48, '/', 95, 30000);
        $this->page($a, 47.9, '/shop/', 20, 5000);
        $this->event($a, 47.8, 'add_to_cart', 50);
        $this->event($a, 47.7, 'checkout_start');
        foreach (['www.buy.example', 'buy.example', 'pay.rs.example'] as $host) {
            $this->event($a, 47.6, 'outbound_click', null, ['host' => $host, 'href' => "https://{$host}/x"]);
        }
        $sale = $this->visit('A', 47, 'person', 'search', 'Google', 'US', $a);
        $this->event($sale, 47, 'purchase', 50);
        $this->page($a, 45, '/thanks');
        $this->event($sale, 40, 'purchase', -20);

        $b = $this->visit('B', 72, 'person', 'ai', 'ChatGPT', 'DE');
        $this->page($b, 72, '/');
        $this->event($b, 71, 'sign_up');
        $this->event($b, 71, 'phone_click');
        $this->event($b, 70, 'phone_click');

        $this->event($this->visit('U', 24, 'person', 'unknown', 'Unknown', 'US'), 24, 'purchase', 30);
        $d = $this->visit('D', 216, 'person', 'direct', 'Direct', 'US');
        $this->page($d, 216, '/');
        $this->lead($d, 215);

        $bot = $this->visit('X', 24, 'automation', 'direct', 'Direct', 'US');
        $this->page($bot, 24, '/');
        $this->event($bot, 24, 'phone_click');
        $this->lead($bot, 24);
        $this->page($this->visit('Y', 24, 'unclear', 'direct', 'Direct', 'US'), 24, '/');

        $this->event(null, 30, 'sign_up');
        $this->lead(null, 30);
        $this->lead(null, 30, true);
        $this->event(null, 30, 'purchase', 0);
        $this->event(null, 30, 'purchase', 500, ['env' => 'staging']);
        $this->event(null, 30, 'purchase', 70, ['order_id' => 'cs_test_1']);
        $this->event($this->visit('Z', 24, 'person', 'search', 'Google', 'US', null, 'rs-other'), 24, 'purchase', 999, [], 'rs-other');

        $this->report = ReportService::forPeriod($this->db, 'rs-site', '7d', new \DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->db->rollBack();
    }

    private function at(string $table, float $hoursAgo): string
    {
        $time = new \DateTimeImmutable('-' . (int) round($hoursAgo * 60) . ' minutes', new \DateTimeZone('UTC'));
        if ($table !== '') {
            $month = $time->modify('first day of this month')->setTime(0, 0);
            $this->db->exec("CREATE TABLE IF NOT EXISTS statio.{$table}_{$month->format('Y_m')} PARTITION OF statio.{$table} FOR VALUES FROM ('{$month->format('Y-m-d')}') TO ('{$month->modify('+1 month')->format('Y-m-d')}')");
        }
        return $time->format('Y-m-d H:i:sP');
    }

    private function visit(string $visitor, float $hoursAgo, string $label, string $channel, string $origin, string $country, ?int $broughtBy = null, string $site = 'rs-site'): int
    {
        $this->db->exec("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('{$site}', '{$visitor}') ON CONFLICT DO NOTHING");
        $stmt = $this->db->prepare("INSERT INTO statio.sessions (site_id, visitor_id, session_token, started_at, last_activity_at, visit_label, visit_reasons, channel, origin, ip_country, source_session_id)
            SELECT '{$site}', id, md5(random()::text), ?, ?, ?, ARRAY['acted'], ?, ?, ?, ? FROM statio.visitors WHERE site_id = '{$site}' AND visitor_token = '{$visitor}' RETURNING id");
        $stmt->execute([$this->at('', $hoursAgo), $this->at('', $hoursAgo), $label, $channel, $origin, $country, $broughtBy]);
        return (int) $stmt->fetchColumn();
    }

    private function page(int $visit, float $hoursAgo, string $path, ?int $scroll = null, int $ms = 0): void
    {
        $id = (int) $this->db->query("INSERT INTO statio.pageviews (site_id, session_id, url, url_path, timestamp) VALUES ('rs-site', {$visit}, 'https://rs.example{$path}', '{$path}', '{$this->at('pageviews', $hoursAgo)}') RETURNING id")->fetchColumn();
        if ($scroll !== null) {
            $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, pageview_id, scroll_depth, time_on_page_ms, timestamp) VALUES ('rs-site', {$visit}, {$id}, {$scroll}, {$ms}, '{$this->at('behavior', $hoursAgo)}')");
        }
    }

    private function event(?int $visit, float $hoursAgo, string $type, ?float $value = null, array $data = [], string $site = 'rs-site'): void
    {
        $this->db->prepare('INSERT INTO statio.events (site_id, session_id, event_type, event_value, metadata, timestamp) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$site, $visit, $type, $value, json_encode((object) $data), $this->at('events', $hoursAgo)]);
    }

    private function lead(?int $visit, float $hoursAgo, bool $suspect = false): void
    {
        $this->db->prepare("INSERT INTO statio.leads (site_id, session_id, request_id, source, is_suspect, created_at) VALUES ('rs-site', ?, gen_random_uuid(), 'contact_form', ?, ?)")
            ->execute([$visit, $suspect ? 't' : 'f', $this->at('', $hoursAgo)]);
    }

    /** @return array<string,array<string,array>> the rows by name, only the figures that are not zero */
    private static function figures(array $rows, string $name): array
    {
        return array_map(static fn(array $r): array => array_filter($r, static fn(mixed $v): bool => is_array($v) && isset($v[0]) && is_numeric($v[0]) && array_sum($v) != 0), array_column($rows, null, $name));
    }

    public function testOverviewCountsPeopleAndWhatIsTrulyAResult(): void
    {
        $o = $this->report->overview();
        self::assertSame('order', $o['main']);
        self::assertEquals(['people' => [3, 1], 'visits' => [4, 1], 'money' => [60, 0], 'order' => [2, 0], 'signup' => [2, 0], 'lead' => [1, 1], 'contact' => [1, 0]], $o['totals']);
        self::assertCount(7, $o['days']);
        self::assertSame((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'), $o['days'][6]['day']);
        self::assertEquals(60, array_sum(array_map(static fn(array $d): float => $d['now']['money'] ?? 0, $o['days'])));
        self::assertEquals(1, array_sum(array_map(static fn(array $d): int => $d['was']['people'] ?? 0, $o['days'])));
        self::assertSame([], $o['changes'], 'a few people more or less is chance, not news');
    }

    public function testAChangeBeyondChanceIsNamed(): void
    {
        $this->visit('first', 24 * 30, 'person', 'direct', 'Direct', 'US');   // the period before is measured whole
        for ($i = 0; $i < 12; $i++) {
            $this->page($this->visit("N{$i}", 10, 'person', 'social', 'Reddit', 'FR'), 10, '/new');
        }
        $found = array_map(static fn(array $c): string => "{$c['of']} {$c['by']} {$c['name']} {$c['n']} {$c['was']}", $this->report->overview()['changes']);
        sort($found);
        self::assertSame(['people origin Reddit 12 0', 'people page /new 12 0'], $found, 'most people are in France now, so the country says nothing more');
    }

    public function testSourcesGiveAResultToTheVisitThatBroughtThePerson(): void
    {
        $this->db->exec("UPDATE statio.sessions SET source = CASE channel WHEN 'search' THEN 'google.com' WHEN 'ai' THEN 'chatgpt.com' ELSE '(direct)' END WHERE site_id = 'rs-site'");
        $s = $this->report->sources();
        self::assertEquals([
            'search'  => ['people' => [1, 0], 'visits' => [2, 0], 'views' => [3, 0], 'order' => [1, 0], 'money' => [30, 0]],
            'ai'      => ['people' => [1, 0], 'visits' => [1, 0], 'views' => [1, 0], 'signup' => [1, 0], 'contact' => [1, 0]],
            'unknown' => ['people' => [1, 0], 'visits' => [1, 0], 'order' => [1, 0], 'signup' => [1, 0], 'lead' => [1, 0], 'money' => [30, 0]],
            'direct'  => ['people' => [0, 1], 'visits' => [0, 1], 'views' => [0, 1], 'lead' => [0, 1]],
        ], self::figures($s['channels'], 'channel'));
        foreach ($s['channels'] as $c) {
            self::assertCount(1, $c['origins'], $c['channel']);
            self::assertEquals($c['people'], $c['origins'][0]['people']);
        }
        $same = static fn(array $rows, string $k): array => array_map(static fn(array $r): array => array_diff_key($r, ['channel' => 1, 'origins' => 1, 'domain' => 1]), array_column($rows, null, $k));
        $c = $same($s['channels'], 'channel');
        self::assertEquals(['google.com' => $c['search'], 'chatgpt.com' => $c['ai'], 'unknown' => $c['unknown'], '(direct)' => $c['direct']], $same($s['domains'], 'domain'), 'the domains are the same figures cut another way');
        self::assertSame([], $s['campaigns']);
    }

    public function testPagesTellWhoCameInWhoReadAndWhatFollowed(): void
    {
        self::assertEquals([
            '/'     => ['views' => [2, 1], 'ai' => [1, 0], 'scroll' => [95, 0], 'people' => [2, 1], 'entered' => [2, 1], 'measured' => [1, 0], 'finished' => [1, 0], 'ms' => [30000, 0], 'order' => [1, 0], 'signup' => [1, 0], 'lead' => [0, 1], 'contact' => [1, 0]],
            '/thanks' => ['views' => [1, 0], 'people' => [1, 0]],   // seen after the order, and a refund is not one
            '/shop' => ['views' => [1, 0], 'scroll' => [20, 0], 'people' => [1, 0], 'measured' => [1, 0], 'ms' => [5000, 0], 'order' => [1, 0]],
        ], self::figures($this->report->pages(), 'page'));
    }

    public function testEveryPageHasItsLineAndTheDaysOfItsGoalEvents(): void
    {
        $d = $this->report->pageDays();
        self::assertCount(7, $d['days']);
        $line = array_map(static fn(array $p): array => array_map('array_sum', $p), $d['pages']);
        ksort($line);
        // B signed up and tapped the phone twice on /; A filled the cart and went to the checkout on /shop.
        self::assertSame(['/' => ['now' => 2, 'was' => 1, 'got' => 3], '/shop' => ['now' => 1, 'was' => 0, 'got' => 2], '/thanks' => ['now' => 1, 'was' => 0, 'got' => 0]], $line);
        $on = static fn(float $hours): string => (new \DateTimeImmutable('-' . (int) round($hours * 60) . ' minutes', new \DateTimeZone('UTC')))->format('Y-m-d');
        // A person counts on the day the visit began, an event on its own day.
        self::assertSame(1, $d['pages']['/shop']['now'][array_search($on(48), $d['days'], true)]);
        // A few minutes a day midnight lies between the two.
        foreach (array_count_values([$on(47.8), $on(47.7)]) as $day => $n) self::assertSame($n, $d['pages']['/shop']['got'][array_search($day, $d['days'], true)]);
    }

    public function testOutcomesShowTheWayAndWhatIsLeftOut(): void
    {
        $o = $this->report->outcomes();
        // Whoever ordered has passed every step before it, U with no other visit included.
        self::assertEquals([['Signed up', [3, 0], 'sign_up'], ['Added to cart', [2, 0], 'add_to_cart'], ['Started checkout', [2, 0], 'checkout_start'], ['Ordered', [2, 0], 'purchase']], array_map(static fn(array $s): array => array_values($s), $o['steps']));
        $lines = array_map(static fn(array $r): string => "{$r['kind']} {$r['detail']} {$r['n'][0]} {$r['n'][1]} {$r['money'][0]}", $o['results']);
        sort($lines);
        self::assertSame(['contact phone_click 1 0 0', 'lead contact_form 1 1 0', 'order  2 0 60', 'signup  2 0 0'], $lines);
        self::assertEquals(['test_orders' => 2, 'zero_orders' => 1, 'automation_leads' => 2], $o['not_counted']);
    }

    public function testWhatAStepCanBeDoesNotDependOnThePeriod(): void
    {
        $of = fn(string $period): array => ReportService::forPeriod($this->db, 'rs-site', $period, new \DateTimeZone('UTC'))->stepChoices();
        self::assertSame($of('30d'), $of('today'));
        self::assertContains('purchase', $of('today')['events']);
        self::assertContains('/', $of('today')['pages']);
    }

    public function testAStepOfTheWayStaysWhenNobodyMadeItInThePeriod(): void
    {
        $steps = ReportService::forPeriod($this->db, 'rs-site', 'today', new \DateTimeZone('UTC'))->outcomes()['steps'];
        self::assertSame(['Signed up', 'Added to cart', 'Started checkout', 'Ordered'], array_column($steps, 'name'));
        self::assertSame(0, $steps[0]['people'][0]);
    }

    public function testOutboundLeavesOutTheSitesOwnAddresses(): void
    {
        $o = $this->report->outbound();
        self::assertEquals(['people' => [1, 0], 'clicks' => [2, 0]], $o['total']);
        self::assertSame(['buy.example'], array_column($o['hosts'], 'host'));
        self::assertEqualsCanonicalizing(['https://www.buy.example/x', 'https://buy.example/x'], array_column($o['hosts'][0]['links'], 'href'));
        self::assertEquals([['page' => '/shop', 'people' => [1, 0], 'clicks' => [2, 0]]], $o['pages']);
        self::assertEquals($o['pages'], $o['hosts'][0]['pages']);
    }

    public function testEveryEventHasItsLineAndItsPagesWithoutAutomation(): void
    {
        $events = array_column($this->report->events(), null, 'event');
        self::assertEqualsCanonicalizing(['add_to_cart', 'checkout_start', 'outbound_click', 'purchase', 'sign_up', 'phone_click'], array_keys($events));
        self::assertEquals([[2, 0], [1, 0]], [$events['phone_click']['times'], $events['phone_click']['people']], 'the tap of the bot is not among them');
        self::assertEquals([[3, 0], [2, 0]], [$events['purchase']['times'], $events['purchase']['people']]);
        self::assertEquals([['page' => '/shop', 'times' => [1, 0], 'people' => [1, 0]]], $events['add_to_cart']['pages']);
        self::assertSame(['unknown'], array_column($events['purchase']['pages'], 'page'));
        self::assertEqualsCanonicalizing(['www.buy.example', 'buy.example', 'pay.rs.example'], array_column($events['outbound_click']['details'], 'detail'));
        self::assertSame([], $events['phone_click']['details']);
        foreach ($events as $e) {
            self::assertSame($e['times'][0], array_sum($e['days']), $e['event']);
        }
    }

    public function testAnyEventIsCountedForTheTagsOfTheLinkThatBroughtThePerson(): void
    {
        $this->db->exec("UPDATE statio.sessions SET utm_source = 'news', utm_medium = 'email', utm_campaign = 'dec' WHERE site_id = 'rs-site' AND channel = 'search' AND source_session_id IS NULL");
        $tags = array_column($this->report->tags(), null, 'source');
        self::assertEqualsCanonicalizing(['news', ''], array_keys($tags));
        $news = $tags['news'];
        self::assertSame(['email', 'dec', [1, 0]], [$news['medium'], $news['campaign'], $news['people']]);
        self::assertEqualsCanonicalizing(['add_to_cart', 'checkout_start', 'outbound_click', 'purchase'], array_keys($news['did']));
        self::assertEquals([[3, 0], [1, 0]], [$news['did']['outbound_click']['times'], $news['did']['outbound_click']['people']]);
        self::assertEquals([30, 0], $news['did']['purchase']['money'], 'the order came in a visit of its own, less the refund');
        self::assertEquals([0, 0], $news['did']['add_to_cart']['money'], 'a cart is not money');
        self::assertEqualsWithDelta(3600, $news['did']['purchase']['after'], 2);
        self::assertEquals([[2, 0], [1, 0]], [$tags['']['did']['phone_click']['times'], $tags['']['did']['phone_click']['people']], 'the bot is not counted');
    }

    public function testOwnStepsAreCountedInTheirOrder(): void
    {
        self::assertSame([[2, 1], [1, 0], [1, 0]], $this->report->ownSteps(['page', 'event:add_to_cart', 'event:checkout_start']), 'the bot, the unclear visit and those without a page are not here');
        self::assertSame([[1, 0], [0, 0]], $this->report->ownSteps(['event:checkout_start', 'event:add_to_cart']), 'the other way round nobody went');
        self::assertSame([[1, 0], [1, 0]], $this->report->ownSteps(['event:add_to_cart', 'page:/thanks']), 'a page after an event');
        self::assertSame([[1, 0], [1, 0]], $this->report->ownSteps(['page:/shop', 'page']), 'a step is looked for after the one before it, not only at its first time');
        self::assertSame([[2, 1], [1, 0]], $this->report->ownSteps(['page', 'event:purchase']), 'an order in the next visit of the same person');
        self::assertSame([[0, 0]], $this->report->ownSteps(["event:x' OR true --"]));
    }

    public function testOnlyStepsThatCanBeCountedAreTaken(): void
    {
        self::assertTrue(ReportService::areSteps(['page', 'page:/a b', 'event:x']));
        foreach ([null, 'page', [], ['a' => 'page'], ['visit'], ['event:'], [1], array_fill(0, 9, 'page'), ['page:' . str_repeat('x', 600)]] as $wrong) {
            self::assertFalse(ReportService::areSteps($wrong), json_encode($wrong));
        }
    }

    public function testEventsAreListedOneByOneWithThoseOfAServerAndWithoutBots(): void
    {
        $all = $this->report->eventList();
        self::assertSame([15, 15], [$all['total'], count($all['rows'])]);
        $times = array_column($all['rows'], 'at');
        self::assertSame($times, array_reverse(array_values(array_filter([...array_reverse($times)]))));
        $taps = $this->report->eventList('phone_click');
        self::assertSame(2, $taps['total'], 'the tap of the bot is not here');
        $sales = $this->report->eventList('purchase', 2);
        self::assertSame([6, 2], [$sales['total'], count($sales['rows'])]);
        self::assertSame(30.0, $sales['rows'][0]['value']);
        self::assertSame([null, 'cs_test_1'], [$sales['rows'][1]['visit'], $sales['rows'][1]['data']->order_id ?? 'cs_test_1']);
        self::assertSame(0, $this->report->eventList("x' OR true --")['total']);
    }

    public function testFlowMixesTheSiteItselfAndTheWorldOutside(): void
    {
        $e = $this->visit('E', 20, 'person', 'social', 'Reddit', 'US');
        foreach ([[20, '/'], [19.9, '/'], [19.8, '/shop'], [19.7, '/']] as [$ago, $path]) $this->page($e, $ago, $path);   // reloads, looks, returns
        $this->event($e, 19.6, 'outbound_click', null, ['host' => 'pay.rs.example']);
        $lines = static function (array $side): array {
            $out = array_map(static fn(array $r): string => trim("{$r['kind']} {$r['name']}") . " {$r['n'][0]} {$r['n'][1]}", $side);
            sort($out);
            return $out;
        };
        $flow = $this->report->flow();
        self::assertSame(['page /shop 1 0', 'site ChatGPT 1 0', 'site Direct 0 1', 'site Google 1 0', 'site Reddit 1 0'], $lines($flow['/']['from']));
        self::assertSame(['left 1 1', 'page /shop 2 0', 'site pay.rs.example 1 0'], $lines($flow['/']['to']));
        self::assertSame(['page / 2 0'], $lines($flow['/shop']['from']));
        self::assertSame(['page / 1 0', 'site buy.example 1 0'], $lines($flow['/shop']['to']), 'the shop went on to /thanks after the click, and the click is what counts');
        self::assertSame(['/shop' => $flow['/shop']], $this->report->flow('/shop'));
    }

    public function testTheWholeSiteFromTheSourceToTheEndOfTheVisit(): void
    {
        $e = $this->visit('E', 20, 'person', 'social', 'Reddit', 'US');
        $this->page($e, 20, '/');
        $this->page($e, 19.9, '/shop');
        $this->event($e, 19.8, 'outbound_click', null, ['host' => 'pay.rs.example']);   // our own address is not leaving
        $lines = array_map(static fn(array $r): string => trim("{$r['origin']} {$r['page']} {$r['end']} {$r['host']}") . " {$r['n']}", $this->report->siteFlow());
        sort($lines);
        self::assertSame(['ChatGPT / one 1', 'Google / site buy.example 1', 'Reddit / more 1'], $lines);
    }

    /** Back is a later day than the first ever seen, in the time zone of the report. */
    public function testThoseWhoCameBack(): void
    {
        $this->db->exec("DELETE FROM statio.sessions WHERE site_id = 'rs-site'");
        $noon = 24 + (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp() % 86400 / 3600 - 12;   // hours since noon of yesterday, UTC
        foreach (['twice-a-day' => [$noon + 3, $noon], 'next-day' => [$noon + 48, $noon, $noon - 1], 'long-ago' => [$noon], 'robot' => [$noon + 24, $noon]] as $who => $hours) {
            foreach ($hours as $i => $ago) $this->page($this->visit($who, $ago, $who === 'robot' ? 'automation' : 'person', 'direct', 'Direct', 'US'), $ago, '/' . $i);
            $first = max($hours) + ($who === 'long-ago' ? 2400 : 0);
            $this->db->exec("UPDATE statio.visitors SET first_seen_at = '{$this->at('', $first)}' WHERE site_id = 'rs-site' AND visitor_token = '{$who}'");
        }
        $b = $this->report->traffic()['back'];
        self::assertSame(['people' => 1, 'visits' => 2, 'views' => 2], $b['new']);
        self::assertSame(['people' => 2, 'visits' => 4, 'views' => 4], $b['back']);
        self::assertCount(7, $b['days']);
        self::assertEquals([['new' => 1], ['new' => 1, 'back' => 2]], [$b['days'][3], $b['days'][5]], 'a first day is a first day, also of those who came back later');

        // Three hours before noon and noon are two days where midnight falls between them.
        $east = ReportService::forPeriod($this->db, 'rs-site', '7d', new \DateTimeZone('Pacific/Kiritimati'))->traffic()['back'];
        self::assertSame([3, 0], [$east['back']['people'], $east['new']['people']]);
    }

    public function testTrafficKeepsPeopleAutomationAndUnclearApart(): void
    {
        $this->db->exec("UPDATE statio.sessions SET device = 'phone', network_type = 'organization', network_name = 'City' WHERE site_id = 'rs-site' AND channel = 'ai'");
        $this->db->exec("UPDATE statio.visitors SET first_seen_at = now() - interval '30 days' WHERE site_id = 'rs-site' AND visitor_token = 'B'");
        $t = $this->report->traffic();
        self::assertSame(1, $t['back']['back']['people'], 'B had been here before');
        self::assertEquals(['person' => [4, 1], 'likely' => [0, 0], 'unclear' => [1, 0], 'automation' => [1, 0]], $t['totals']);
        self::assertEquals(['US' => ['people' => [2, 1], 'visits' => [3, 1]], 'DE' => ['people' => [1, 0], 'visits' => [1, 0]]], self::figures($t['who']['country'], 'name'));
        self::assertSame(['phone'], array_column($t['who']['device'], 'name'));
        self::assertSame(['City'], array_column($t['who']['organization'], 'name'));
        self::assertSame([[], [], [], []], [$t['who']['city'], $t['who']['browser'], $t['who']['screen'], $t['who']['language']]);
        self::assertEqualsCanonicalizing(['person 4', 'unclear 1', 'automation 1'], array_map(static fn(array $r): string => "{$r['label']} {$r['n']}", $t['reasons']));
    }

    public function testNetworksCountEveryVisitByWhoItWas(): void
    {
        $net = function (string $who, float $ago, string $label, ?string $name, ?string $type): void {
            $id = $this->visit($who, $ago, $label, 'direct', 'Direct', 'US');
            $this->db->prepare('UPDATE statio.sessions SET network_name = ?, network_type = ? WHERE id = ?')->execute([$name, $type, $id]);
        };
        foreach (['person', 'person', 'unclear', 'automation', 'likely'] as $i => $label) {
            $net("net{$i}", 20, $label, 'Net One', 'home');
        }
        $net('net5', 20, 'automation', 'Net Two', 'cloud');
        $net('net6', 20, 'person', 'Net Three', null);
        $t = $this->report->traffic();
        $by = array_column($t['networks'], null, 'name');
        self::assertSame(['name' => 'Net One', 'type' => 'home', 'visits' => [5, 0], 'person' => [2, 0], 'likely' => [1, 0], 'unclear' => [1, 0], 'automation' => [1, 0]], $by['Net One']);
        self::assertSame([[1, 0], [0, 0], [1, 0]], [$by['Net Two']['visits'], $by['Net Two']['person'], $by['Net Two']['automation']]);
        self::assertNull($by['Net Three']['type'], 'a network of an unknown kind is still listed');
        foreach ([0, 1] as $period) {
            self::assertSame(array_sum(array_column($t['totals'], $period)), array_sum(array_column(array_column($t['networks'], 'visits'), $period)), 'networks add up to all visits');
        }
    }

    public function testListsAreWholeBecauseTheTableTurnsThePages(): void
    {
        for ($i = 0; $i < 210; $i++) {
            $v = $this->visit("many{$i}", 20, 'person', 'direct', 'Direct', chr(65 + intdiv($i, 26)) . chr(65 + $i % 26));
            $this->page($v, 20, "/many/{$i}");
        }
        self::assertGreaterThanOrEqual(210, count($this->report->traffic()['who']['country']));
        self::assertGreaterThanOrEqual(210, count($this->report->pages()));
    }

    public function testVisitsAreListedOneByOneAndPagesOfTheListDoNotOverlap(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->visit("list{$i}", 20, 'unclear', 'direct', 'Direct', 'ZZ');
        }
        $this->visit('maybe', 20, 'likely', 'search', 'Google', 'ZZ');
        self::assertSame(1, $this->report->visitList('likely')['total']);
        $all = array_column($this->report->visitList('unclear')['rows'], 'id');
        $parts = [];
        for ($from = 0; $from < count($all); $from += 3) {
            array_push($parts, ...array_column($this->report->visitList('unclear', 3, $from)['rows'], 'id'));
        }
        self::assertSame($all, $parts, 'the same time does not mix up the pages');
        self::assertSame(count($all), $this->report->visitList('unclear')['total']);
        $sum = array_sum(array_map(fn(string $l): int => $this->report->visitList($l)['total'], ['person', 'likely', 'unclear', 'automation']));
        $counts = $this->report->visitCounts();
        self::assertSame([$sum, count($all)], [array_sum($counts), $counts['unclear']]);
        self::assertSame($sum, $this->report->visitList(null)['total']);
    }

    public function testAVisitOpensWithItsPagesEventsAndMouse(): void
    {
        $id = $this->visit('card', 20, 'person', 'search', 'Google', 'US');
        $again = $this->visit('card', 10, 'person', 'direct', 'Direct', 'US');
        $this->page($id, 20, '/one', 40, 5000);
        $this->page($id, 19.9, '/two');
        // The page reported a second time, with the whole sum so far.
        $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, pageview_id, scroll_depth, time_on_page_ms, clicks, mouse_distance_px, timestamp)
                         SELECT 'rs-site', {$id}, id, 70, 9000, 2, 1500, '{$this->at('behavior', 19.95)}' FROM statio.pageviews WHERE session_id = {$id} AND url_path = '/one'");
        $this->event($id, 19.8, 'purchase', 50.0, ['order_id' => 'A1']);
        $this->event($id, 19.8, 'section_view');
        $v = $this->report->visitCard($id);
        self::assertSame(['/one', '/two'], array_column($v['pages'], 'page'));
        self::assertSame([9000, 70, 2, 1500], [$v['pages'][0]['ms'], $v['pages'][0]['scroll'], $v['pages'][0]['clicks'], $v['pages'][0]['mouse']], 'reports of one page are not added up');
        self::assertNull($v['pages'][1]['ms'], 'nothing measured is not zero');
        self::assertSame(['purchase', 'section_view'], array_column($v['events'], 'event'));
        self::assertSame('A1', $v['events'][0]['data']['order_id']);
        self::assertSame([$again], array_column($v['others'], 'id'));
        self::assertSame(['acted'], $v['reasons']);
        $row = array_column($this->report->visitList()['rows'], null, 'id')[$id];
        self::assertSame(['/one', 2, 9000, 2, 1500, ['purchase'], 50.0, 2], [$row['page'], $row['pages'], $row['ms'], $row['clicks'], $row['mouse'], $row['did'], $row['money'], $row['times']]);
    }

    public function testTheSignsOfProgramsAndTheLongestVisits(): void
    {
        $before = [$this->report->automation(), $this->report->longest()];
        $bot = $this->visit('signs', 20, 'automation', 'direct', 'Direct', 'US');
        $this->db->exec("UPDATE statio.sessions SET bot_signals = '{\"tiny_ua\": 20}', user_agent = 'a-crawler/1.0' WHERE id = {$bot}");
        $none = $this->visit('no-signs', 20, 'person', 'direct', 'Direct', 'US');
        $this->db->exec("UPDATE statio.sessions SET bot_signals = '[]' WHERE id = {$none}");
        $this->page($none, 20, '/long', 40, 5000);
        $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, pageview_id, scroll_depth, time_on_page_ms, clicks, mouse_distance_px, timestamp)
                         SELECT 'rs-site', {$none}, id, 70, 90000000, 2, 1500, '{$this->at('behavior', 19.95)}' FROM statio.pageviews WHERE session_id = {$none}");
        self::assertContains(['sign' => 'tiny_ua', 'visits' => 1, 'points' => 20], $this->report->automation()['signs']);
        self::assertContains(['name' => 'a-crawler/1.0', 'visits' => 1], $this->report->automation()['names']);
        self::assertSame(count($before[0]['signs']) + 1, count($this->report->automation()['signs']));
        $long = $this->report->longest();
        self::assertSame(['id' => $none, 'ms' => 90000000, 'scroll' => 70, 'clicks' => 2, 'mouse' => 1500, 'page' => '/long'], array_map(static fn($x) => is_numeric($x) ? (int) $x : $x, $long['visits'][0]), 'the last sum of a page, not all of them');
        self::assertSame($before[1]['pages'] + 1, $long['pages']);
    }

    public function testAVisitOfAnotherSiteDoesNotOpen(): void
    {
        $foreign = $this->visit('stranger', 20, 'person', 'direct', 'Direct', 'US', null, 'rs-other');
        self::assertNull($this->report->visitCard($foreign));
        self::assertNotContains($foreign, array_column($this->report->visitList(null, 1000)['rows'], 'id'));
    }

    public function testAnUnfinishedDayIsComparedWithTheSamePartOfTheDayBefore(): void
    {
        $noon = (new \DateTimeImmutable('-20 days', new \DateTimeZone('America/Chicago')))->setTime(12, 30);
        $hours = static fn(\DateTimeImmutable $t): float => (time() - $t->getTimestamp()) / 3600;
        foreach (['-1 hour', '-11 hours', '-25 hours', '-23 hours', '+1 hour'] as $i => $shift) {
            $this->visit("T{$i}", $hours($noon->modify($shift)), 'person', 'direct', 'Direct', 'US');
        }
        $o = ReportService::forPeriod($this->db, 'rs-site', 'today', $noon->getTimezone(), $noon)->overview();
        self::assertSame([2, 1], $o['totals']['people'], '23 hours before noon is the afternoon of the day before');
        self::assertSame($noon->format('Y-m-d') . 'T00', $o['days'][0]['day'], 'one day is drawn by the hour');
        self::assertCount(24, $o['days']);
        self::assertSame([1, 1], [$o['days'][11]['now']['people'], $o['days'][1]['now']['people']]);
        self::assertSame(1, $o['days'][11]['was']['people'], 'an hour stands beside the same hour of the day before');
        $this->expectException(\InvalidArgumentException::class);
        ReportService::forPeriod($this->db, 'rs-site', '1000d', $noon->getTimezone());
    }

    public function testALongPeriodIsDrawnByWeeksThatEndToday(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->visit('old', 24 * 100, 'person', 'direct', 'Direct', 'US');
        $this->visit('first', 24 * 200, 'person', 'direct', 'Direct', 'US');
        $r = ReportService::forPeriod($this->db, 'rs-site', '180d', $now->getTimezone(), $now);
        $meta = $r->meta();
        self::assertSame(['week', 26, 26, false], [$meta['unit'], count($meta['points']), $meta['begun'], $meta['compare']]);
        self::assertSame($now->modify('-6 days')->format('Y-m-d'), $meta['points'][25], 'the last week is a whole one');
        self::assertSame($now->modify('-179 days')->format('Y-m-d'), $meta['points'][0], 'the first may be short');
        $o = $r->overview();
        self::assertSame(3, $o['days'][25]['now']['people'], 'a person who came twice in a week is one');
        self::assertSame(1, $o['days'][25 - intdiv(100, 7)]['now']['people']);
        self::assertSame($o['totals']['people'][0], array_sum(array_map(static fn(array $d): int => $d['now']['people'] ?? 0, $o['days'])));
        self::assertSame([], $o['changes'], 'half a period before is nothing to compare with');
    }

    public function testDaysBeforeTheFirstVisitAreNotDrawnAsEmpty(): void
    {
        $this->visit('old', 24 * 40, 'person', 'direct', 'Direct', 'US');
        $first = gmdate('Y-m-d', time() - 40 * 86400);
        $meta = ReportService::forPeriod($this->db, 'rs-site', '12m', new \DateTimeZone('UTC'))->meta();
        self::assertSame([$first, 'day', true, false], [$meta['from'], $meta['unit'], $meta['late'], $meta['compare']]);
        self::assertSame([$first, 41], [$meta['points'][0], count($meta['points'])]);
        $meta = ReportService::forPeriod($this->db, 'rs-site', '30d', new \DateTimeZone('UTC'))->meta();
        self::assertSame([30, false], [count($meta['points']), $meta['late']], 'a period measured whole stays as asked');
    }

    public function testAllTimeStartsWithTheFirstVisit(): void
    {
        $this->visit('old', 24 * 40, 'person', 'direct', 'Direct', 'US');
        $r = ReportService::forPeriod($this->db, 'rs-site', 'all', new \DateTimeZone('UTC'));
        self::assertSame(gmdate('Y-m-d', time() - 40 * 86400), $r->meta()['from']);
        self::assertFalse($r->meta()['compare']);
        self::assertSame([5, 0], $r->overview()['totals']['people']);
        self::assertSame([], ReportService::forPeriod($this->db, 'nothing-here', 'all', new \DateTimeZone('UTC'))->pages(), 'a site without visits is no error');
    }

    public function testCountriesAndWhatPeopleDoInARow(): void
    {
        self::assertSame(['US' => [2, 1], 'DE' => [1, 0]], array_column($this->report->countries(), 'people', 'name'));
        $ways = array_column($this->report->inARow(), null, 'visits') ?: [];
        $all = array_map(static fn(array $w): string => implode(' > ', $w['steps']) . ($w['more'] ? ' ...' : '') . ' ' . $w['visits'], $this->report->inARow());
        self::assertContains('add_to_cart > checkout_start > outbound_click 1', $all, 'the same step again right away counts once');
        self::assertContains('purchase 2', $all);
        self::assertNotContains('phone_click 1', $all, 'automation is left out');
        self::assertNotEmpty($ways);
    }

    public function testEverySiteStandsInOneListWithItsOwnFigures(): void
    {
        $r = ReportService::everySite($this->db, ['rs-other' => 'other.example', 'rs-site' => 'www.rs.example'], '7d', new \DateTimeZone('UTC'));
        self::assertSame(['rs-site', 'rs-other'], array_column($r['data'], 'id'), 'most people first');
        [$site, $other] = $r['data'];
        $o = $this->report->overview();
        foreach ($o['totals'] as $name => $pair) self::assertEquals($pair, $site[$name], $name);
        self::assertSame(array_map(static fn(array $d): int => $d['now']['people'] ?? 0, $o['days']), $site['line']);
        self::assertEquals([[1, 0], [999, 0]], [$other['people'], $other['money']]);
        self::assertCount(7, $r['meta']['points']);
        self::assertSame([], ReportService::everySite($this->db, [], 'all', new \DateTimeZone('UTC'))['data']);
    }

    public function testSeveralSitesAreReadAsOneInEveryReport(): void
    {
        $zone = new \DateTimeZone('UTC');
        $all = ReportService::forPeriod($this->db, ['rs-site', 'rs-other'], '7d', $zone);
        $other = ReportService::forPeriod($this->db, 'rs-other', '7d', $zone);
        $sum = static fn(array $a, array $b): array => [$a[0] + $b[0], $a[1] + $b[1]];
        [$t, $a, $b] = [$all->overview()['totals'], $this->report->overview()['totals'], $other->overview()['totals']];
        foreach ($t as $name => $pair) self::assertEquals($sum($a[$name], $b[$name]), $pair, $name);
        self::assertEquals(999, $b['money'][0], 'the other site has something to add');

        $own = array_column($this->report->pages(), 'people', 'page');
        $pages = array_column($all->pages(), 'people', 'page');
        self::assertSame($own['/'], $pages['rs.example/'], 'a page is told by its host');
        self::assertSame(array_sum(array_column($own, 0)), array_sum(array_column($pages, 0)));
        self::assertEqualsCanonicalizing(array_keys($pages), array_keys($all->pageDays()['pages']));
        self::assertEquals($this->report->flow()['/'], array_map(static fn(array $side): array => array_map(static fn(array $r): array => $r['kind'] === 'page' ? ['name' => substr($r['name'], strlen('rs.example'))] + $r : $r, $side), $all->flow('rs.example/')['rs.example/']));

        self::assertSame(array_column($this->report->outbound()['hosts'], 'host'), array_column($all->outbound()['hosts'], 'host'), 'a link to a host of the same site is not a way out');
        $visits = $all->visitCounts();
        foreach ($visits as $label => $n) self::assertSame($n, $this->report->visitCounts()[$label] + $other->visitCounts()[$label], $label);
        $list = $all->visitList();
        self::assertSame($visits['person'], $list['total']);
        self::assertContains('rs.example/', array_column($list['rows'], 'page'));
        self::assertNotNull($all->visitCard($other->visitList()['rows'][0]['id']));
        $feed = $all->eventList();
        self::assertSame($feed['total'], $this->report->eventList()['total'] + $other->eventList()['total']);
        self::assertEqualsCanonicalizing(['rs-site', 'rs-other'], array_values(array_unique(array_column($feed['rows'], 'site'))));
        self::assertEquals($visits, array_map(static fn(array $n): int => $n[0], $all->traffic()['totals']));
        self::assertSame($sum($this->report->ownSteps(['page'])[0], $other->ownSteps(['page'])[0]), $all->ownSteps(['page'])[0]);
        foreach (['sources', 'tags', 'outcomes', 'events', 'siteFlow', 'countries', 'inARow', 'stepChoices', 'automation', 'longest'] as $report) self::assertNotEmpty($all->$report(), $report);
        self::assertSame($this->report->meta(), $all->meta(), 'measured since the first of them');
    }
}
