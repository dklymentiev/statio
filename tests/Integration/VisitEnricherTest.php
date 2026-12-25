<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Services\VisitEnricher;
use Statio\Storage\Database;
use Statio\Support\Config;

/** Needs a migrated throwaway Postgres and STATIO_TEST_DB=1; rolled back at the end. */
#[CoversClass(VisitEnricher::class)]
final class VisitEnricherTest extends TestCase
{
    private PDO $db;
    private int $visitor;

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->db->beginTransaction();
        $owner = (int) $this->db->query("INSERT INTO statio.users (email) VALUES ('ve@example.com') RETURNING id")->fetchColumn();
        $this->db->exec("INSERT INTO statio.sites (id, guid, domain, owner_id) VALUES ('ve-site', 've-guid', 've.example', {$owner})");
        $this->visitor = (int) $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ve-site', 'v') RETURNING id")->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->db->rollBack();
    }

    private function visit(string $token, ?string $ip, ?string $ua): void
    {
        $this->db->prepare("INSERT INTO statio.sessions (site_id, visitor_id, session_token, ip_truncated, user_agent) VALUES ('ve-site', ?, ?, ?, ?)")
            ->execute([$this->visitor, $token, $ip, $ua]);
    }

    /** @return array<string,string> */
    private function column(string $sql): array
    {
        return $this->db->query("SELECT session_token, {$sql} FROM statio.sessions WHERE site_id = 've-site' ORDER BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function testEveryNetworkIsLookedUpOnceAndUnknownOnesLeaveTheQueue(): void
    {
        $this->visit('a', '203.0.113.0', null);
        $this->visit('b', '203.0.113.0', null);
        $this->visit('c', '2001:db8:1::', null);
        $this->visit('d', null, null);
        $asked = [];
        $lookup = function (string $ip) use (&$asked): array {
            $asked[] = $ip;
            return $ip === '203.0.113.0' ? ['asn' => 4200000000, 'name' => "O'Neil Cable", 'type' => 'home'] : ['asn' => null, 'name' => null, 'type' => null];
        };
        $enricher = new VisitEnricher($this->db);
        self::assertSame(3, $enricher->networks($lookup));
        sort($asked);
        self::assertSame(['2001:db8:1::', '203.0.113.0'], $asked);
        self::assertSame(['a' => "4200000000/O'Neil Cable/home", 'b' => "4200000000/O'Neil Cable/home", 'c' => '', 'd' => ''], $this->column("concat_ws('/', asn, network_name, network_type)"));
        self::assertSame(0, $enricher->networks($lookup), 'nothing left to do');
    }

    public function testDevicesAreFilledOnceForPastVisits(): void
    {
        $this->visit('a', null, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) Version/27.2 Mobile/15E148 Safari/604.1');
        $this->visit('b', null, 'curl/8.5.0');
        $this->visit('c', null, null);
        $enricher = new VisitEnricher($this->db);
        self::assertSame(2, $enricher->devices());
        self::assertSame(['a' => 'phone/iOS/Safari', 'b' => '', 'c' => ''], $this->column("concat_ws('/', device, os, browser)"));
        self::assertSame(0, $enricher->devices());
    }

    /** One visit per rule: signs of the first second, network, what was done -> label and reasons. */
    public function testEveryRuleOfTheLabel(): void
    {
        $visits = [
            // token => [bot_signals, is_bot, network_type, behaviour, event]
            'bot'        => ['{"ua_bot_pattern":100}', true, 'cloud', 'clicks = 5', null],
            'library'    => ['{"ua_bot_pattern":50}', false, 'home', null, null],
            'webdriver'  => ['{"client_webdriver":40}', false, 'home', 'clicks = 5', null],
            'headless'   => ['{"client_headless_ua":35}', false, 'home', null, null],
            'scanner'    => ['{}', false, 'cloud', 'mouse_distance_px = 900', null],
            'weak-signs' => ['{"client_zero_screen":30}', true, 'home', 'clicks = 1', null],
            'person'     => ['{}', false, 'home', 'scroll_depth = 40', null],
            'touch'      => ['{}', false, null, 'touches = 1', null],
            'relay'      => ['{}', false, 'relay', 'clicks = 1', null],
            'event-only' => ['{}', false, 'mobile', null, 'add_to_cart'],
            'left'       => ['{}', false, 'home', 'scroll_depth = 0', null],
            'nothing'    => ['{}', false, 'mobile', null, null],
            'by-script'  => ['{}', false, 'home', 'clicks = 2, synthetic_events = 2', null],
            'buyer'      => ['{"client_webdriver":40}', false, 'cloud', null, 'purchase'],
        ];
        foreach ($visits as $token => [$signals, $isBot, $network, $behaviour, $event]) {
            $this->visitor = (int) $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ve-site', '{$token}') RETURNING id")->fetchColumn();
            $this->visit($token, null, null);
            $id = (int) $this->db->query("SELECT id FROM statio.sessions WHERE site_id = 've-site' AND session_token = '{$token}'")->fetchColumn();
            $this->db->prepare('UPDATE statio.sessions SET bot_signals = ?, is_bot = ?, network_type = ? WHERE id = ?')->execute([$signals, $isBot ? 't' : 'f', $network, $id]);
            if ($behaviour !== null) {
                $row = (int) $this->db->query("INSERT INTO statio.behavior (site_id, session_id) VALUES ('ve-site', {$id}) RETURNING id")->fetchColumn();
                $this->db->exec("UPDATE statio.behavior SET {$behaviour} WHERE id = {$row}");
            }
            if ($event !== null) $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type) VALUES ('ve-site', {$id}, '{$event}')");
        }
        $enricher = new VisitEnricher($this->db);
        self::assertSame(count($visits), $enricher->labels());
        self::assertEquals([
            'bot'        => 'automation: says_bot,server_network,bot_score,acted',
            'library'    => 'unclear: no_action',
            'webdriver'  => 'automation: driven_browser,acted',
            'headless'   => 'automation: driven_browser,no_action',
            'scanner'    => 'automation: server_network,acted',
            'weak-signs' => 'automation: bot_score,acted',
            'person'     => 'person: acted',
            'touch'      => 'person: acted',
            'relay'      => 'person: acted',
            'event-only' => 'person: acted',
            'left'       => 'unclear: no_action',
            'nothing'    => 'unclear: no_action',
            'by-script'  => 'unclear: no_action',
            'buyer'      => 'person: order,driven_browser,server_network,acted',
        ], $this->column("visit_label || ': ' || array_to_string(visit_reasons, ',')"));
        self::assertSame(0, $enricher->labels(), 'nothing changed, nothing written');
    }

    /** Somebody who came by a link and left at once is most likely a person. */
    public function testASilentVisitByALinkIsProbablyAPerson(): void
    {
        $from = ['search' => 'google.com', 'ai' => 'chatgpt.com', 'ads' => 'google', 'social' => 'x.com', 'email' => 'news', 'direct' => '(direct)', 'referral' => 'spam.example', 'known' => 'blog.example', 'reader' => 'blog.example'];
        foreach ($from as $token => $source) {
            $this->visit($token, null, null);
            $this->db->prepare("UPDATE statio.sessions SET channel = ?, source = ? WHERE site_id = 've-site' AND session_token = ?")->execute([in_array($token, ['known', 'reader'], true) ? 'referral' : $token, $source, $token]);
        }
        // blog.example has also sent somebody who read, spam.example only silence.
        $this->db->exec("UPDATE statio.sessions SET visit_label = 'person', visit_reasons = '{acted}', started_at = now() - interval '9 days' WHERE site_id = 've-site' AND session_token = 'reader'");
        $enricher = new VisitEnricher($this->db);
        $enricher->labels();
        $likely = 'likely: came_by_link';
        self::assertEquals(['search' => $likely, 'ai' => $likely, 'ads' => $likely, 'social' => $likely, 'email' => $likely, 'direct' => 'unclear: no_action', 'referral' => 'unclear: no_action', 'known' => $likely, 'reader' => 'person: acted'],
            $this->column("visit_label || ': ' || array_to_string(visit_reasons, ',')"));
        self::assertSame(0, $enricher->labels(), 'nothing changed, nothing written');
    }

    /** A silent search on a Linux computer is not called a person; any other sign still decides first. */
    public function testASilentSearchOnALinuxComputerIsUnclear(): void
    {
        $visits = ['robot' => ['search', 'computer', 'Linux'], 'reader' => ['search', 'computer', 'Linux'], 'buyer' => ['search', 'computer', 'Linux'], 'windows' => ['search', 'computer', 'Windows'],
            'phone' => ['search', 'phone', 'Android'], 'unknown' => ['search', null, null], 'ai' => ['ai', 'computer', 'Linux'], 'cloud' => ['search', 'computer', 'Linux']];
        foreach ($visits as $token => [$channel, $device, $os]) {
            $this->visitor = (int) $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ve-site', '{$token}') RETURNING id")->fetchColumn();
            $this->visit($token, null, null);
            $this->db->prepare("UPDATE statio.sessions SET channel = ?, device = ?, os = ?, source = 'google.com', network_type = ? WHERE site_id = 've-site' AND session_token = ?")->execute([$channel, $device, $os, $token === 'cloud' ? 'cloud' : 'home', $token]);
        }
        $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, scroll_depth) SELECT site_id, id, 40 FROM statio.sessions WHERE site_id = 've-site' AND session_token = 'reader'");
        $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type) SELECT site_id, id, 'purchase' FROM statio.sessions WHERE site_id = 've-site' AND session_token = 'buyer'");
        $enricher = new VisitEnricher($this->db);
        $enricher->labels();
        $label = fn(): array => $this->column("visit_label || ': ' || array_to_string(visit_reasons, ',')");
        $expected = ['robot' => 'unclear: linux_search', 'reader' => 'person: acted', 'buyer' => 'person: order,acted', 'windows' => 'likely: came_by_link', 'phone' => 'likely: came_by_link',
            'unknown' => 'likely: came_by_link', 'ai' => 'likely: came_by_link', 'cloud' => 'automation: server_network,linux_search'];
        self::assertEquals($expected, $label());
        self::assertSame(0, $enricher->labels(), 'nothing changed, nothing written');

        // Migration 031 sends a stored one through again, however old, and no other visit.
        $this->db->exec("UPDATE statio.sessions SET visit_label = 'likely', visit_reasons = '{came_by_link}', started_at = now() - interval '60 days' WHERE site_id = 've-site' AND session_token = 'robot'");
        $this->db->exec(file_get_contents(dirname(__DIR__, 2) . '/migrations/031_silent_linux_searches.sql'));
        self::assertSame(['robot'], array_keys(array_filter($this->column("coalesce(visit_label, '')"), static fn(string $l): bool => $l === '')));
        $enricher->labels();
        self::assertEquals($expected, $label());
    }

    /** Many silent visits of one network are a program, unless people are seen there too. */
    public function testACrowdOfSilentVisitsFromOneNetworkIsAutomation(): void
    {
        $come = function (string $name, string $ip, int $silent, int $people, string $ago = '3 days'): void {
            for ($i = 0; $i < $silent + $people; $i++) $this->visit("{$name}{$i}", $ip, null);
            $this->db->exec("UPDATE statio.sessions SET started_at = now() - interval '{$ago}' WHERE site_id = 've-site' AND session_token LIKE '{$name}%'");
            $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, clicks) SELECT site_id, id, 1 FROM statio.sessions WHERE site_id = 've-site' AND session_token LIKE '{$name}%' ORDER BY id LIMIT {$people}");
        };
        $come('crowd', '203.0.113.0', 11, 2);
        $come('office', '198.51.100.0', 11, 3);
        $come('few', '192.0.2.0', 10, 0);
        $come('past', '203.0.112.0', 6, 0, '200 days');
        $come('later', '203.0.112.0', 6, 0, '100 days');
        $enricher = new VisitEnricher($this->db);
        $enricher->labels();
        $count = fn(): array => $this->db->query("SELECT rtrim(session_token, '0123456789') || ' ' || visit_label || ' ' || visit_reasons[1], count(*) FROM statio.sessions WHERE site_id = 've-site' GROUP BY 1 ORDER BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
        $expected = ['crowd automation crowd' => 11, 'crowd person acted' => 2, 'few unclear no_action' => 10, 'later unclear no_action' => 6, 'office person acted' => 3, 'office unclear no_action' => 11, 'past unclear no_action' => 6];
        self::assertEquals($expected, $count());
        self::assertSame(0, $enricher->labels(), 'nothing changed, nothing written');

        // The eleventh silent visit makes a crowd of the ten before it; one of them that does something is a person after all.
        $this->visit('few10', '192.0.2.0', null);
        $enricher->labels();
        self::assertSame(11, $count()['few automation crowd']);
        $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, clicks) SELECT site_id, id, 1 FROM statio.sessions WHERE site_id = 've-site' AND session_token = 'few10'");
        $enricher->labels();
        self::assertSame([10, 1], [$count()['few automation crowd'], $count()['few person acted']]);
        self::assertSame(0, $enricher->labels());
    }

    public function testLabelFollowsWhatHappensLater(): void
    {
        $this->visit('a', '203.0.113.0', null);
        $enricher = new VisitEnricher($this->db);
        $enricher->labels();
        self::assertSame(['a' => 'unclear'], $this->column('visit_label'));
        $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, clicks) SELECT site_id, id, 1 FROM statio.sessions WHERE session_token = 'a' AND site_id = 've-site'");
        $enricher->labels();
        self::assertSame(['a' => 'person'], $this->column('visit_label'));

        // An old visit is not looked at again, unless its network has just become known.
        $this->db->exec("UPDATE statio.sessions SET started_at = now() - interval '5 days' WHERE site_id = 've-site'");
        $enricher->networks(static fn(): array => ['asn' => 1, 'name' => 'Cloud', 'type' => 'cloud']);
        $enricher->labels();
        self::assertSame(['a' => 'automation'], $this->column('visit_label'));
        self::assertSame(['a' => 'f'], array_map(fn($v) => $v ? 't' : 'f', $this->column('is_bot')), 'the old verdict stays');
    }

    public function testSourceOfAVisitAndOfASale(): void
    {
        $sets = [
            'tag'      => "utm_source = 'newsletter', referrer_domain = 'google.com'",
            'link'     => "referrer_domain = 'google.com'",
            'own'      => "referrer_domain = 've.example'",
            'own-sub'  => "referrer_domain = 'shop.ve.example'",
            'lookalike' => "referrer_domain = 'notve.example'",
            'app'      => "app = 'Instagram', device_parsed = true",
            'none'     => 'landing_page = NULL',
        ];
        foreach ($sets as $token => $set) {
            $this->visit($token, null, null);
            $this->db->exec("UPDATE statio.sessions SET {$set} WHERE site_id = 've-site' AND session_token = '{$token}'");
        }
        (new VisitEnricher($this->db))->sources();
        self::assertEquals([
            'tag' => 'newsletter', 'link' => 'google.com', 'own' => '(direct)', 'own-sub' => '(direct)',
            'lookalike' => 'notve.example', 'app' => 'instagram', 'none' => '(direct)',
        ], $this->column('source'));
    }

    public function testASaleTakesTheLastKnownSourceOfThirtyDays(): void
    {
        $buyer = function (string $name, array $visits): void {
            $this->visitor = (int) $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ve-site', '{$name}') RETURNING id")->fetchColumn();
            foreach ($visits as $token => [$days, $referrer]) {
                $this->visit($token, null, null);
                $this->db->prepare("UPDATE statio.sessions SET started_at = now() - make_interval(days => ?), last_activity_at = now() - make_interval(days => ?), referrer_domain = ? WHERE site_id = 've-site' AND session_token = ?")
                    ->execute([$days, $days, $referrer, $token]);
            }
        };
        $buyer('b1', ['b1-old' => [20, 'bing.com'], 'b1-last' => [3, 'google.com'], 'b1-own' => [1, 'shop.ve.example'], 'ck-b1' => [0, null]]);
        $buyer('b2', ['b2-old' => [40, 'google.com'], 'ck-b2' => [0, null]]);
        $buyer('b3', ['b3-back' => [0, null], 'b3-first' => [2, 'google.com']]);
        $enricher = new VisitEnricher($this->db);
        $enricher->sources();
        $source = $this->column('source');
        self::assertSame('google.com', $source['ck-b1']);
        self::assertSame('(direct)', $source['b1-own'], 'a visit without a sale keeps its own answer');
        self::assertSame('(direct)', $source['ck-b2'], '40 days is too long ago');
        self::assertSame('(direct)', $source['b3-back']);

        // The purchase came from the browser, after the visit had been looked at.
        $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type) SELECT site_id, id, 'purchase' FROM statio.sessions WHERE site_id = 've-site' AND session_token = 'b3-back'");
        self::assertSame(1, $enricher->sources());
        self::assertSame('google.com', $this->column('source')['b3-back']);
        self::assertSame(0, $enricher->sources());
    }

    public function testOneCheckoutReportedTwiceCountsOnceUnderItsSource(): void
    {
        $this->visit('web', null, null);
        $this->visit('ck-1', null, null);
        $this->db->exec("UPDATE statio.sessions SET utm_source = 'news', utm_campaign = 'dec' WHERE site_id = 've-site' AND session_token = 'web'");
        $event = fn(string $token, string $type, string $meta, string $ago): bool => $this->db->prepare(
            "INSERT INTO statio.events (site_id, session_id, event_type, event_value, metadata, timestamp)
             SELECT site_id, id, ?, 50, ?::jsonb, now() - ?::interval FROM statio.sessions WHERE site_id = 've-site' AND session_token = ?"
        )->execute([$type, $meta, $ago, $token]);
        $server = '{"source":"checkout-pixel"}';
        $event('web', 'checkout_start', '{}', '100 seconds');
        $event('ck-1', 'checkout_start', $server, '95 seconds');
        $event('ck-1', 'checkout_start', $server, '1 day');       // the browser said nothing then
        $event('ck-1', 'purchase', $server, '10 seconds');
        $enricher = new VisitEnricher($this->db);
        $enricher->sources();
        self::assertSame(1, $enricher->repeats());
        self::assertSame(0, $enricher->repeats());

        $owner = (int) $this->db->query("SELECT owner_id FROM statio.sites WHERE id = 've-site'")->fetchColumn();
        $reports = new \Statio\Services\DashboardService($this->db, new \Statio\Storage\SiteRepository($this->db, new \Statio\Domain\SecretBox(str_repeat('a', 64)), str_repeat('a', 64)));
        self::assertEquals(['checkout_start' => 2, 'purchase' => 1], array_column($reports->topEvents($owner, '30d', 50, 've-site'), 'count', 'event_type'));
        self::assertSame(['news'], array_values(array_unique(array_column($reports->cartEvents($owner, '30d', 50, 've-site'), 'source'))));
        self::assertSame([['news', 1, 50.0]], array_map(fn(array $r): array => [$r['source'], $r['conversions'], $r['revenue']], $reports->conversionsByKeyword($owner, '30d', ['purchase'], 50, 've-site')));
    }

    /** Migration 027 must decide about a stored visit exactly as the collector does about a new one. */
    public function testStoredFacebookVisitsAreCorrectedByTheSameRule(): void
    {
        $links = ['fbclid=x', 'utm_source=ig&utm_medium=social&fbclid=x', 'utm_medium=paid&fbclid=x', 'utm_medium=Paid_Social&fbclid=x', 'utm_campaign=c&fbclid=x',
            'utm_medium=&fbclid=x', 'utm_medium=loads&fbclid=x', 'utm_medium=ads&fbclid=x', 'utm_platform=meta_ads&fbclid=x', 'utm_source=facebook&fbclid=x', 'gclid=x'];
        $expected = $before = [];
        foreach ($links as $i => $query) {
            $url = 'https://ve.example/?' . $query;
            $now = (new \Statio\Domain\UtmParser())->parse($url);
            $token = sprintf('f%02d', $i);
            $this->visit($token, null, null);
            $this->db->prepare("UPDATE statio.sessions SET landing_page = ?, click_id_type = ?, utm_medium = ?, ad_platform = ? WHERE site_id = 've-site' AND session_token = ?")
                ->execute([$url, $now['click_id_type'], preg_match('/utm_medium=([^&]+)/', $query, $m) ? $m[1] : 'cpc', $now['click_id_type'] === 'gclid' ? 'google_ads' : 'meta_ads', $token]);
            $expected[$token] = ($now['medium'] ?? '-') . '/' . ($now['ad_platform'] ?? '-');
        }
        $stored = fn(): array => $this->column("coalesce(utm_medium, '-') || '/' || coalesce(ad_platform, '-')");
        $before = $stored();
        $this->db->exec('DROP TABLE statio.backup_027_fbclid');
        $this->db->exec(file_get_contents(dirname(__DIR__, 2) . '/migrations/027_fbclid_without_ad_tags.sql'));
        self::assertSame($expected, $stored());
        $this->db->exec('UPDATE statio.sessions s SET utm_medium = b.utm_medium, ad_platform = b.ad_platform FROM statio.backup_027_fbclid b WHERE b.id = s.id');
        self::assertSame($before, $stored(), 'and can be undone');
    }

    public function testChannelOfAVisitAndOfTheSaleItBrought(): void
    {
        foreach (['own', 'tag', 'ck-sale', 'ck-seen', 'plain'] as $token) $this->visit($token, null, null);
        $this->db->exec("UPDATE statio.sessions SET visitor_id = NULL WHERE site_id = 've-site' AND session_token = 'plain'");
        $stranger = (int) $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('ve-site', 'stranger') RETURNING id")->fetchColumn();
        $this->visitor = $stranger;
        $this->visit('ck-lost', null, null);
        $set = fn(string $token, string $sql) => $this->db->exec("UPDATE statio.sessions SET {$sql} WHERE site_id = 've-site' AND session_token = '{$token}'");
        $set('own', "utm_source = 'VE.example', utm_medium = 'sidebar', started_at = now() - interval '3 hours'");
        $set('tag', "utm_source = 'google', utm_medium = 'cpc', ad_platform = 'google_ads', started_at = now() - interval '2 hours'");
        $enricher = new VisitEnricher($this->db);
        $enricher->sources();
        $enricher->channels();
        self::assertSame(['ck-lost' => 'unknown Unknown', 'ck-sale' => 'ads Google', 'ck-seen' => 'ads Google', 'own' => 'direct Direct', 'plain' => 'direct Direct', 'tag' => 'ads Google'], $this->column("channel || ' ' || origin"));
        self::assertSame(0, $enricher->channels(), 'nothing is worked out twice');
    }
}
