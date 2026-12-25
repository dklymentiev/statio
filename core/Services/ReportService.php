<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;

/**
 * The six reports of the dashboard, for one site and one period, each against the period before it.
 * Who may see the site is decided by the caller.
 *
 * People    visitors with at least one visit labelled person. Visits that are unclear or automation are
 *           counted only by traffic().
 * Result    order    a purchase above zero; a refund lowers the money and is not an order
 *           signup   sign_up or signup
 *           lead     a lead that is not suspect
 *           contact  a click on the phone, the email or a hidden contact, once per visit and kind
 *           What automation did is not a result, an order excepted. Neither is what a test server
 *           or a test payment reported.
 * Channel   of the visit that brought the person, see VisitEnricher::sources().
 */
final class ReportService
{
    /** In days; 'all' starts on the day of the first visit. */
    public const PERIODS = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90, '180d' => 180, '12m' => 365, 'all' => null];
    public const KINDS = ['order', 'signup', 'lead', 'contact'];
    private const OF_SOURCE = ['people', 'visits', 'views', ...self::KINDS, 'money'];

    private const PERSON = "(s.visit_label = 'person')";
    private const NOT_TEST = "coalesce(e.metadata->>'env', 'production') IN ('production', 'prod', 'live') AND coalesce(e.metadata->>'order_id', '') NOT LIKE 'cs\\_test\\_%'";
    private const STEPS = [
        'signup'   => ['Signed up', "'sign_up', 'signup'"],
        'cart'     => ['Added to cart', "'add_to_cart'"],
        'checkout' => ['Started checkout', "'checkout_start', 'checkout_opened'"],
        'order'    => ['Ordered', "'purchase'"],
    ];

    /** @var array<string,string> the bounds of both periods, for every query */
    private array $bounds;
    private \DateTimeImmutable $from;
    private \DateTimeImmutable $to;
    /** A line has a point an hour within one day, a point a day up to 90 days, a point a week above that. */
    private bool $hourly;
    private int $step;
    /** Points in one period; the period before has as many. */
    private int $points;
    private ?bool $compare = null;

    public function __construct(
        private readonly PDO $db,
        /** One site, or a list of them read as one. */
        private readonly string|array $site,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        private readonly \DateTimeZone $zone,
    ) {
        $this->from = $from->setTimezone($zone);
        $this->to = $to->setTimezone($zone);
        // The period before has as many days and ends at the same time of day, so that a day that is
        // not over yet is compared with the same part of a day.
        $days = (int) $this->from->diff($this->to)->days + 1;
        $this->bounds = array_map(static fn(\DateTimeImmutable $t): string => $t->format('Y-m-d H:i:s.uP'), [
            'f' => $this->from, 't' => $this->to, 'pf' => $this->from->modify("-{$days} days"), 'pt' => $this->to->modify("-{$days} days"),
        ]);
        $this->hourly = $days === 1;
        $this->step = $days > 90 ? 7 : 1;
        $this->points = $this->hourly ? 24 : (int) ceil($days / $this->step);
    }

    /** The last $period days with today, by the calendar of the reader. */
    public static function forPeriod(PDO $db, string|array $site, string $period, \DateTimeZone $zone, ?\DateTimeImmutable $now = null): self
    {
        $now = ($now ?? new \DateTimeImmutable())->setTimezone($zone);
        if (!array_key_exists($period, self::PERIODS)) throw new \InvalidArgumentException('unknown period');
        $days = self::PERIODS[$period];
        $first = self::firstVisit($db, $site)?->setTimezone($zone)->setTime(0, 0);
        $from = $days !== null ? $now->modify('-' . ($days - 1) . ' days')->setTime(0, 0) : $first ?? $now->setTime(0, 0);
        // Days before the first visit were not empty, they were not measured: a line of zeros there would be untrue.
        $late = $first !== null && $first > $from;
        $report = new self($db, $site, $late ? $first : $from, $now, $zone);
        $report->late = $late;
        return $report;
    }

    /**
     * Every site in one list: the figures of its overview and its line of people. Sites with the most people first.
     *
     * @param array<string,string> $sites domain by id
     * @return array{meta:array, data:list<array>}
     */
    public static function everySite(PDO $db, array $sites, string $period, \DateTimeZone $zone, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $first = array_filter(array_map(static fn(string $id): ?\DateTimeImmutable => self::firstVisit($db, $id), array_combine(array_keys($sites), array_map(strval(...), array_keys($sites)))));
        // One period for all: "all time" starts with the site measured first.
        $oldest = $first === [] ? '' : (string) array_search(min($first), $first, false);
        $frame = self::forPeriod($db, $oldest, $period, $zone, $now);
        $list = [];
        foreach ($sites as $id => $domain) {
            $one = new self($db, (string) $id, $frame->from, $frame->to, $zone);
            [$totals, $line] = $one->figures();
            $list[] = ['id' => (string) $id, 'domain' => $domain, 'compare' => $one->compares(), 'line' => array_map(static fn(array $p): int => $p['people'] ?? 0, array_slice($line, $one->points))] + $totals;
        }
        return ['meta' => $frame->meta(), 'data' => $frame->ranked($list)];
    }

    private static function firstVisit(PDO $db, string|array $site): ?\DateTimeImmutable
    {
        $first = [];
        foreach ((array) $site as $id) {
            $stmt = $db->prepare('SELECT min(started_at) FROM statio.sessions WHERE site_id = ?');
            $stmt->execute([$id]);
            $first[] = $stmt->fetchColumn();
        }
        $first = array_map(static fn(string $t): \DateTimeImmutable => new \DateTimeImmutable($t), array_filter($first));
        return $first === [] ? null : min($first);
    }

    /**
     * What the reader needs to read the lines: the points of the period, how many of them have begun, and
     * whether the period before was measured whole. If it was not, a change against it would be made up.
     *
     * @return array{from:string, unit:'hour'|'day'|'week', points:list<string>, begun:int, compare:bool}
     */
    public function meta(): array
    {
        return ['from' => $this->from->format('Y-m-d'), 'unit' => $this->hourly ? 'hour' : ($this->step === 7 ? 'week' : 'day'), 'points' => $this->labels(),
                'begun' => $this->hourly ? 1 + (int) $this->to->format('G') : $this->points, 'compare' => $this->compares(), 'late' => $this->late];
    }

    /** The site is measured for a part of the asked period only. */
    private bool $late = false;

    private function compares(): bool
    {
        $first = $this->compare === null ? self::firstVisit($this->db, $this->site) : null;
        // The day of the first visit counts as measured.
        return $this->compare ??= $first !== null && $first->setTimezone($this->zone)->setTime(0, 0) <= new \DateTimeImmutable($this->bounds['pf']);
    }

    /** People, results and money now and before, day by day, and what changed most. */
    public function overview(): array
    {
        [$totals, $line] = $this->figures();
        $main = self::main($totals);
        return ['main' => $main, 'totals' => $totals, 'days' => $this->pairs($line), 'changes' => $this->compares() && !is_array($this->site) ? $this->changes($main) : []];
    }

    /** @return array{array<string,array>, list<array<string,int|float>>} the totals [now, before] and the line of both periods */
    private function figures(): array
    {
        $people = $this->rows("SELECT {$this->now('s.started_at')} AS now, count(DISTINCT s.visitor_id) AS people, count(*) AS visits
                                 FROM statio.sessions s WHERE {$this->visits()} GROUP BY 1");
        $byDay = $this->rows("SELECT {$this->point('s.started_at')} AS point, count(DISTINCT s.visitor_id) AS people, count(*) AS visits
                                FROM statio.sessions s WHERE {$this->visits()} GROUP BY 1", zone: true);
        $results = $this->rows("WITH {$this->results()} SELECT now, kind, {$this->point('at')} AS point, sum(n) AS n, sum(money) AS money FROM r GROUP BY 1, 2, 3", zone: true);

        $totals = ['people' => [0, 0], 'visits' => [0, 0], 'money' => [0.0, 0.0]] + array_fill_keys(self::KINDS, [0, 0]);
        foreach ($people as $r) {
            $totals['people'][(int) !$r['now']] = $r['people'];
            $totals['visits'][(int) !$r['now']] = $r['visits'];
        }
        $line = $this->line();
        foreach ($byDay as $r) {
            $line[$r['point']]['people'] = $r['people'];
            $line[$r['point']]['visits'] = $r['visits'];
        }
        foreach ($results as $r) {
            $totals[$r['kind']][(int) !$r['now']] += $r['n'];
            $totals['money'][(int) !$r['now']] += (float) $r['money'];
            $line[$r['point']][$r['kind']] = $r['n'];
            $line[$r['point']]['money'] = ($line[$r['point']]['money'] ?? 0) + (float) $r['money'];
        }
        return [$totals, $line];
    }

    /** People and results by channel, and by origin inside a channel. A person who came two ways counts in both. */
    public function sources(): array
    {
        $rows = $this->rows("
            WITH {$this->results()}, came AS (
                SELECT {$this->now('s.started_at')} AS now, s.channel, s.origin, s.visitor_id, v.views FROM statio.sessions s {$this->views()} WHERE {$this->visits()}
            ), people AS (
                SELECT now, channel, origin, count(DISTINCT visitor_id) AS people, count(*) AS visits, coalesce(sum(views), 0)::int AS views FROM came GROUP BY GROUPING SETS ((now, channel), (now, channel, origin))
            ), got AS (
                SELECT now, coalesce(channel, 'unknown') AS channel, coalesce(origin, 'Unknown') AS origin, {$this->kinds()} FROM r GROUP BY GROUPING SETS ((1, 2), (1, 2, 3))
            )
            SELECT now, channel, origin, coalesce(people, 0) AS people, coalesce(visits, 0) AS visits, coalesce(views, 0) AS views, {$this->kindNames('coalesce(%s, 0)')}
              FROM people FULL JOIN got USING (now, channel, origin) WHERE origin IS NOT NULL
            UNION ALL
            SELECT now, channel, NULL, coalesce(people, 0), coalesce(visits, 0), coalesce(views, 0), {$this->kindNames('coalesce(%s, 0)')}
              FROM (SELECT * FROM people WHERE origin IS NULL) p FULL JOIN (SELECT * FROM got WHERE origin IS NULL) g USING (now, channel)");
        $channels = [];
        foreach ($rows as $r) {
            $key = $r['channel'];
            $channels[$key] ??= ['channel' => $key, 'origins' => []];
            if ($r['origin'] === null) {
                $this->pair($channels[$key], $r, self::OF_SOURCE);
            } else {
                $channels[$key]['origins'][$r['origin']] ??= ['origin' => $r['origin']];
                $this->pair($channels[$key]['origins'][$r['origin']], $r, self::OF_SOURCE);
            }
        }
        $channels = $this->ranked($channels);
        foreach ($channels as &$c) {
            $c['origins'] = $this->ranked($c['origins']);
        }
        return ['channels' => $channels, 'domains' => $this->domains(), 'campaigns' => $this->campaigns()];
    }

    /**
     * Every page people opened: how many came to the site on it, how many read it to the end, and how
     * many of the people who saw it gave a result after that, on whatever page.
     */
    public function pages(): array
    {
        $rows = $this->rows("
            WITH {$this->results()}, seen AS MATERIALIZED (
                SELECT {$this->now('s.started_at')} AS now, p.id, {$this->page('p')} AS page, s.visitor_id, s.channel, p.timestamp AS at,
                       row_number() OVER (PARTITION BY p.session_id ORDER BY p.timestamp, p.id) = 1 AS first
                  FROM statio.pageviews p JOIN statio.sessions s ON s.id = p.session_id
                 WHERE p.site_id = :site AND p.timestamp >= :pf AND {$this->visits()}
            ), read AS MATERIALIZED (
                SELECT b.pageview_id, max(b.scroll_depth) AS depth, max(b.time_on_page_ms) AS ms FROM statio.behavior b
                 WHERE b.site_id = :site AND b.timestamp >= :pf GROUP BY 1
            ), after AS MATERIALIZED (
                SELECT x.now, x.page, count(DISTINCT x.visitor_id) FILTER (WHERE r.kind = 'order') AS \"order\", count(DISTINCT x.visitor_id) FILTER (WHERE r.kind = 'signup') AS signup,
                       count(DISTINCT x.visitor_id) FILTER (WHERE r.kind = 'lead') AS lead, count(DISTINCT x.visitor_id) FILTER (WHERE r.kind = 'contact') AS contact
                  FROM (SELECT now, page, visitor_id, min(at) AS at FROM seen GROUP BY 1, 2, 3) x JOIN r ON r.visitor_id = x.visitor_id AND r.now = x.now AND r.at >= x.at AND r.n > 0
                 GROUP BY 1, 2
            )
            SELECT s.now, s.page, count(*) AS views, count(*) FILTER (WHERE s.channel = 'ai') AS ai, count(DISTINCT s.visitor_id) AS people, count(DISTINCT s.visitor_id) FILTER (WHERE s.first) AS entered,
                   count(b.pageview_id) AS measured, count(*) FILTER (WHERE b.depth >= 90) AS finished,
                   percentile_cont(0.5) WITHIN GROUP (ORDER BY b.ms) AS ms, percentile_cont(0.5) WITHIN GROUP (ORDER BY b.depth) AS scroll,
                   max(coalesce(a.\"order\", 0)) AS \"order\", max(coalesce(a.signup, 0)) AS signup, max(coalesce(a.lead, 0)) AS lead, max(coalesce(a.contact, 0)) AS contact
              FROM seen s LEFT JOIN read b ON b.pageview_id = s.id LEFT JOIN after a ON a.now = s.now AND a.page = s.page
             GROUP BY 1, 2");
        $pages = [];
        foreach ($rows as $r) {
            $r['ms'] = (int) $r['ms'];
            $r['scroll'] = (int) $r['scroll'];
            $pages[$r['page']] ??= ['page' => $r['page']];
            $this->pair($pages[$r['page']], $r, ['views', 'people', 'ai', 'entered', 'measured', 'finished', 'ms', 'scroll', ...self::KINDS]);
        }
        return $this->ranked($pages);
    }

    /**
     * The line of every page: people day by day, now and before, and the goal events of each day: a cart, a
     * checkout, a lead and so on, on the page the person was on at that moment.
     *
     * @return array{days:list<string>, pages:array<string, array{now:list<int>, was:list<int>, got:list<int>}>}
     */
    public function pageDays(): array
    {
        $rows = $this->rows("
            WITH seen AS MATERIALIZED (
                SELECT {$this->page('p')} AS page, s.visitor_id, {$this->point('s.started_at')} AS point
                  FROM statio.pageviews p JOIN statio.sessions s ON s.id = p.session_id
                 WHERE p.site_id = :site AND p.timestamp >= :pf AND {$this->visits()}
            )
            SELECT page, point, count(DISTINCT visitor_id) AS people, 0 AS got FROM seen GROUP BY 1, 2
            UNION ALL
            SELECT {$this->page('p')}, {$this->point('e.timestamp')}, 0, count(*)
              FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
              JOIN LATERAL (SELECT v.url, v.url_path FROM statio.pageviews v
                             WHERE v.session_id = e.session_id AND v.timestamp <= e.timestamp ORDER BY v.timestamp DESC, v.id DESC LIMIT 1) p ON true
             WHERE e.site_id = :site AND e.timestamp >= :f AND e.timestamp < :t AND e.duplicate_of IS NULL AND e.event_type IN (" . DashboardService::goalTypesSql() . ") AND {$this->visits()}
             GROUP BY 1, 2", zone: true);
        $pages = [];
        foreach ($rows as $r) {
            $pages[$r['page']] ??= array_fill_keys(['now', 'was', 'got'], array_fill(0, $this->points, 0));
            $i = $r['point'];
            $pages[$r['page']][$i < $this->points ? 'was' : 'now'][$i % $this->points] += $r['people'];
            if ($i >= $this->points) $pages[$r['page']]['got'][$i - $this->points] += $r['got'];
        }
        return ['days' => $this->labels(), 'pages' => $pages];
    }

    /** The way to the goal, the results by kind and what brought them, and the results that are not counted. */
    public function outcomes(): array
    {
        $steps = [];
        $case = '';
        foreach (array_reverse(array_keys(self::STEPS)) as $i => $key) {
            $n = count(self::STEPS) - $i;
            $case .= ' WHEN e.event_type IN (' . self::STEPS[$key][1] . ") THEN {$n}";
        }
        // Whoever did a later step has passed the earlier ones: a buyer may skip the cart.
        $rows = $this->rows("
            WITH did AS (
                SELECT {$this->now('e.timestamp')} AS now, s.visitor_id, CASE{$case} END AS step
                  FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                 WHERE e.site_id = :site AND {$this->within('e.timestamp')} AND " . self::PERSON . ' AND ' . self::NOT_TEST . "
                   AND (e.event_type <> 'purchase' OR e.event_value > 0)
            )
            SELECT now, far AS step, count(*) AS n FROM (SELECT now, visitor_id, max(step) AS far FROM did WHERE step IS NOT NULL GROUP BY 1, 2) f GROUP BY 1, 2");
        $far = [];
        foreach ($rows as $r) {
            $far[$r['step']][(int) !$r['now']] = $r['n'];
        }
        // A step the site has ever seen stays in the way, even when nobody made it in this period.
        $ever = [];
        foreach (array_values(self::STEPS) as $i => [, $types]) {
            foreach (explode(', ', $types) as $type) {
                $ever[$i] ??= $this->rows("SELECT {$type} AS type WHERE EXISTS (SELECT 1 FROM statio.events WHERE site_id = :site AND event_type = {$type})")[0]['type'] ?? null;
            }
        }
        foreach (array_values(self::STEPS) as $i => [$name]) {
            if (!isset($ever[$i])) continue;
            $sum = [0, 0];
            foreach ($far as $step => $n) {
                if ($step >= $i + 1) $sum = [$sum[0] + ($n[0] ?? 0), $sum[1] + ($n[1] ?? 0)];
            }
            $steps[] = ['name' => $name, 'people' => $sum, 'event' => $ever[$i]];
        }
        $kinds = $this->rows("WITH {$this->results()} SELECT now, kind, detail, sum(n) AS n, sum(money) AS money, count(DISTINCT visitor_id) AS people FROM r GROUP BY 1, 2, 3");
        $list = [];
        foreach ($kinds as $r) {
            $key = $r['kind'] . '|' . $r['detail'];
            $list[$key] ??= ['kind' => $r['kind'], 'detail' => $r['detail'], 'n' => [0, 0], 'money' => [0.0, 0.0]];
            $list[$key]['n'][(int) !$r['now']] = $r['n'];
            $list[$key]['money'][(int) !$r['now']] = (float) $r['money'];
        }
        usort($list, static fn(array $a, array $b): int => $b['n'][0] <=> $a['n'][0]);
        $left = $this->rows("
            SELECT count(*) FILTER (WHERE e.event_type = 'purchase' AND NOT (" . self::NOT_TEST . ")) AS test_orders,
                   count(*) FILTER (WHERE e.event_type = 'purchase' AND " . self::NOT_TEST . " AND coalesce(e.event_value, 0) = 0) AS zero_orders,
                   (SELECT count(*) FROM statio.leads l LEFT JOIN statio.sessions s ON s.id = l.session_id
                     WHERE l.site_id = :site AND l.created_at >= :f AND l.created_at < :t AND (l.is_suspect OR s.visit_label = 'automation')) AS automation_leads
              FROM statio.events e WHERE e.site_id = :site AND e.timestamp >= :f AND e.timestamp < :t AND e.event_type = 'purchase'")[0];
        return ['steps' => $steps, 'results' => $list, 'not_counted' => $left];
    }

    /**
     * Every kind of event people caused: how often, by how many, day by day, on which pages, and what it
     * was about: the label the site gave it, or the product, the form, the address, the screen.
     *
     * @return list<array{event:string, times:array{int,int}, people:array{int,int}, days:list<int>, pages:list<array>, details:list<array>}>
     */
    public function events(): array
    {
        $rows = $this->rows("
            WITH c AS (
                SELECT {$this->now('e.timestamp')} AS now, e.event_type AS event, {$this->point('e.timestamp')} AS day, coalesce({$this->page('p')}, 'unknown') AS page,
                       coalesce(nullif(e.event_label, ''), e.metadata->>'product', e.metadata->>'form', e.metadata->>'host', e.metadata->>'screen', '') AS detail, s.visitor_id
                  FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                  LEFT JOIN LATERAL (SELECT v.url, v.url_path FROM statio.pageviews v
                                      WHERE v.session_id = e.session_id AND v.timestamp <= e.timestamp AND v.timestamp >= :pf ORDER BY v.timestamp DESC LIMIT 1) p ON true
                 WHERE e.site_id = :site AND e.duplicate_of IS NULL AND {$this->within('e.timestamp')} AND " . self::PERSON . ' AND ' . self::NOT_TEST . "
            )
            SELECT now, event, day, page, detail, count(*) AS times, count(DISTINCT visitor_id) AS people, grouping(day) AS all_days, grouping(page) AS all_pages, grouping(detail) AS all_details
              FROM c GROUP BY GROUPING SETS ((now, event), (now, event, day), (now, event, page), (now, event, detail))", zone: true);
        $events = [];
        foreach ($rows as $r) {
            $e = &$events[$r['event']];
            $e ??= ['event' => $r['event'], 'days' => array_fill(0, $this->points, 0), 'pages' => [], 'details' => []];
            if (!$r['all_days']) {
                if ($r['now']) $e['days'][$r['day'] - $this->points] = $r['times'];
            } elseif (!$r['all_pages']) {
                $e['pages'][$r['page']] ??= ['page' => $r['page']];
                $this->pair($e['pages'][$r['page']], $r, ['times', 'people']);
            } elseif (!$r['all_details']) {
                if ($r['detail'] !== '') {
                    $e['details'][$r['detail']] ??= ['detail' => $r['detail']];
                    $this->pair($e['details'][$r['detail']], $r, ['times', 'people']);
                }
            } else {
                $this->pair($e, $r, ['times', 'people']);
            }
            unset($e);
        }
        $often = static fn(array $a, array $b): int => $b['times'] <=> $a['times'];
        foreach ($events as &$e) {
            usort($e['pages'], $often);
            usort($e['details'], $often);
        }
        unset($e);
        usort($events, $often);
        return $events;
    }

    /** Is it a list of steps ownSteps() can count: 'page', 'page:/path' or 'event:name', eight at most. */
    public static function areSteps(mixed $steps): bool
    {
        return is_array($steps) && array_is_list($steps) && $steps !== [] && count($steps) <= 8
            && array_filter($steps, static fn(mixed $s): bool => !is_string($s) || strlen($s) > 600 || !preg_match('/^(page|page:.+|event:.+)$/su', $s)) === [];
    }

    /** What a step can be: the events and the pages of people in the last 90 days, the most frequent first, whatever the period is. */
    public function stepChoices(): array
    {
        $of = fn(string $what, string $from, string $x): array => array_column($this->rows("
            SELECT {$what} AS name FROM statio.{$from} {$x} JOIN statio.sessions s ON s.id = {$x}.session_id
             WHERE {$x}.site_id = :site AND {$x}.timestamp >= now() - interval '90 days' AND " . self::PERSON . " GROUP BY 1 ORDER BY count(*) DESC, 1 LIMIT 200"), 'name');
        return ['events' => $of('e.event_type', 'events', 'e'), 'pages' => $of($this->page('p'), 'pageviews', 'p')];
    }

    /**
     * How many people made each step after the one before it, in the same visit or a later one of the period.
     *
     * @param list<string> $steps see areSteps()
     * @return list<array{int,int}>
     */
    public function ownSteps(array $steps): array
    {
        $with = $texts = $count = [];
        foreach ($steps as $i => $step) {
            [$kind, $name] = explode(':', $step, 2) + [1 => null];
            [$x, $from, $is] = $kind === 'page' ? ['p', 'pageviews', $this->page('p')] : ['e', 'events', 'e.event_type'];
            $where = "{$x}.site_id = :site AND {$this->within("{$x}.timestamp")} AND " . self::PERSON . ($kind === 'page' ? '' : ' AND ' . self::NOT_TEST);
            if ($name !== null) {
                $texts["step{$i}"] = $name;
                $where .= " AND {$is} = :step{$i}";
            }
            $before = $i - 1;
            $after = $i ? "JOIN step{$before} v ON v.id = s.visitor_id AND v.now = {$this->now("{$x}.timestamp")} AND {$x}.timestamp >= v.at" : '';
            $with[] = "step{$i} AS MATERIALIZED (SELECT s.visitor_id AS id, {$this->now("{$x}.timestamp")} AS now, min({$x}.timestamp) AS at
                  FROM statio.{$from} {$x} JOIN statio.sessions s ON s.id = {$x}.session_id {$after} WHERE {$where} GROUP BY 1, 2)";
            $count[] = "SELECT {$i} AS step, now, count(*) AS n FROM step{$i} GROUP BY 2";
        }
        $done = array_fill(0, count($steps), [0, 0]);
        foreach ($this->rows('WITH ' . implode(', ', $with) . ' ' . implode(' UNION ALL ', $count), texts: $texts) as $r) {
            $done[$r['step']][(int) !$r['now']] = $r['n'];
        }
        return $done;
    }

    /** Events of the period one by one, the newest first: those of people and those a server sent without a visit. */
    public function eventList(string $event = '', int $limit = 500): array
    {
        $in = "FROM statio.events e LEFT JOIN statio.sessions s ON s.id = e.session_id
              WHERE e.site_id = :site AND e.timestamp >= :f AND e.timestamp < :t AND e.duplicate_of IS NULL AND (s.id IS NULL OR " . self::PERSON . ')' . ($event === '' ? '' : ' AND e.event_type = :event');
        $texts = $event === '' ? [] : ['event' => $event];
        $rows = $this->rows("SELECT {$this->utc('e.timestamp')} AS at, e.event_type AS event, e.event_label AS label, e.event_value AS value, e.metadata AS data, e.session_id AS visit, e.site_id AS site {$in} ORDER BY e.timestamp DESC, e.id DESC LIMIT {$limit}", texts: $texts);
        foreach ($rows as &$r) {
            $r['value'] = $r['value'] === null ? null : (float) $r['value'];
            $r['data'] = (object) json_decode($r['data'] ?? '{}', true);
        }
        return ['total' => $this->rows("SELECT count(*) AS n {$in}", texts: $texts)[0]['n'], 'rows' => $rows];
    }

    /**
     * The tags of the links people came by, and every kind of event that followed. What a person did in a
     * later visit that has no source of its own counts for the visit that brought them.
     *
     * @return list<array{source:string, medium:string, campaign:string, people:array{int,int}, did:array<string,array>}>
     */
    public function tags(): array
    {
        $tags = "coalesce(t.utm_source, '') AS source, coalesce(t.utm_medium, '') AS medium, coalesce(t.utm_campaign, '') AS campaign";
        $from = 'JOIN statio.sessions t ON t.id = coalesce(s.source_session_id, s.id)';
        $list = [];
        $row = static function (array $r) use (&$list): string {
            $key = "{$r['source']}|{$r['medium']}|{$r['campaign']}";
            $list[$key] ??= ['source' => $r['source'], 'medium' => $r['medium'], 'campaign' => $r['campaign'], 'did' => []];
            return $key;
        };
        foreach ($this->rows("SELECT {$this->now('s.started_at')} AS now, {$tags}, count(DISTINCT s.visitor_id) AS people FROM statio.sessions s {$from} WHERE {$this->visits()} GROUP BY 1, 2, 3, 4") as $r) {
            $this->pair($list[$row($r)], $r, ['people']);
        }
        foreach ($this->rows("
            SELECT now, source, medium, campaign, event, sum(times) AS times, count(DISTINCT visitor_id) AS people, coalesce(sum(money), 0) AS money, round(avg(after)) AS after
              FROM (SELECT {$this->now('e.timestamp')} AS now, {$tags}, e.event_type AS event, s.visitor_id, count(*) AS times,
                           sum(e.event_value) FILTER (WHERE e.event_type = 'purchase') AS money, extract(epoch FROM min(e.timestamp) - t.started_at) AS after
                      FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id {$from}
                     WHERE e.site_id = :site AND e.duplicate_of IS NULL AND {$this->within('e.timestamp')} AND " . self::PERSON . ' AND ' . self::NOT_TEST . "
                     GROUP BY 1, 2, 3, 4, 5, 6, t.id, t.started_at) x
             GROUP BY 1, 2, 3, 4, 5") as $r) {
            $did = &$list[$row($r)]['did'][$r['event']];
            $did ??= ['after' => null];
            $this->pair($did, ['times' => (int) $r['times']] + $r, ['times', 'people', 'money']);
            if ($r['now']) $did['after'] = max(0, (int) $r['after']);
            unset($did);
        }
        return $this->ranked($list);
    }

    /** Clicks that lead to other sites: where to, and from which page. */
    public function outbound(): array
    {
        $own = $this->own();
        $rows = $this->rows("
            WITH c AS (
                SELECT {$this->now('e.timestamp')} AS now, regexp_replace(lower(e.metadata->>'host'), '^www\\.', '') AS host, e.metadata->>'href' AS href, coalesce({$this->page('p')}, 'unknown') AS page, s.visitor_id
                  FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                  LEFT JOIN LATERAL (SELECT v.url, v.url_path FROM statio.pageviews v
                                      WHERE v.session_id = e.session_id AND v.timestamp <= e.timestamp AND v.timestamp >= :pf ORDER BY v.timestamp DESC LIMIT 1) p ON true
                 WHERE e.site_id = :site AND e.event_type = 'outbound_click' AND {$this->within('e.timestamp')} AND " . self::PERSON . "
                   AND e.metadata->>'host' IS NOT NULL
                   AND right('.' || lower(e.metadata->>'host'), 1 + length({$own})) <> '.' || {$own}
            )
            SELECT now, host, href, page, count(*) AS clicks, count(DISTINCT visitor_id) AS people, grouping(host) AS all_hosts, grouping(href) AS all_links, grouping(page) AS all_pages
              FROM c GROUP BY GROUPING SETS ((now), (now, host), (now, host, href), (now, host, page), (now, page))");
        $out = ['total' => ['people' => [0, 0], 'clicks' => [0, 0]], 'hosts' => [], 'pages' => []];
        foreach ($rows as $r) {
            $fields = ['people', 'clicks'];
            if ($r['all_hosts'] && $r['all_pages']) {
                $this->pair($out['total'], $r, $fields);
            } elseif ($r['all_hosts']) {
                $out['pages'][$r['page']] ??= ['page' => $r['page']];
                $this->pair($out['pages'][$r['page']], $r, $fields);
            } else {
                $host = &$out['hosts'][$r['host']];
                $host ??= ['host' => $r['host'], 'links' => [], 'pages' => []];
                if (!$r['all_links']) {
                    $host['links'][$r['href']] ??= ['href' => $r['href']];
                    $this->pair($host['links'][$r['href']], $r, $fields);
                } elseif (!$r['all_pages']) {
                    $host['pages'][$r['page']] ??= ['page' => $r['page']];
                    $this->pair($host['pages'][$r['page']], $r, $fields);
                } else {
                    $this->pair($host, $r, $fields);
                }
                unset($host);
            }
        }
        $out['pages'] = $this->ranked($out['pages']);
        $out['hosts'] = $this->ranked($out['hosts']);
        foreach ($out['hosts'] as &$h) {
            $h['links'] = $this->ranked($h['links']);
            $h['pages'] = $this->ranked($h['pages']);
        }
        return $out;
    }

    /**
     * Where people came to a page from and where they went next, on the site and off it, in openings of the
     * page. Opening the same page again right away counts once. Where they went is, in this order: the other
     * site whose link they pressed, the next page, an address of our own that is not measured, or nowhere.
     *
     * @return array<string, array{from:list<array>, to:list<array>}> by page; only $page when it is given
     */
    public function flow(?string $page = null): array
    {
        $own = $this->own();
        $rows = $this->rows("
            WITH seen AS (
                SELECT {$this->now('s.started_at')} AS now, p.session_id, p.id, p.timestamp AS at, {$this->page('p')} AS page, s.origin,
                       lag({$this->page('p')}) OVER (PARTITION BY p.session_id ORDER BY p.timestamp, p.id) AS before
                  FROM statio.pageviews p JOIN statio.sessions s ON s.id = p.session_id
                 WHERE p.site_id = :site AND p.timestamp >= :pf AND {$this->visits()}
            ), step AS MATERIALIZED (
                SELECT now, session_id, at, page, origin, before, lead(page) OVER w AS next, lead(at) OVER w AS until
                  FROM seen WHERE page IS DISTINCT FROM before WINDOW w AS (PARTITION BY session_id ORDER BY at, id)
            ), click AS MATERIALIZED (
                SELECT e.session_id, e.timestamp AS at, regexp_replace(lower(e.metadata->>'host'), '^www\\.', '') AS host,
                       right('.' || lower(e.metadata->>'host'), 1 + length({$own})) = '.' || {$own} AS own
                  FROM statio.events e WHERE e.site_id = :site AND e.event_type = 'outbound_click' AND e.timestamp >= :pf AND e.metadata->>'host' <> ''
            ), away AS (
                SELECT DISTINCT ON (t.session_id, t.at) t.session_id, t.at, c.host, c.own
                  FROM step t JOIN click c ON c.session_id = t.session_id AND c.at >= t.at AND (t.until IS NULL OR c.at < t.until)
                 ORDER BY t.session_id, t.at, c.own, c.at
            ), way AS (
                SELECT t.now, t.page, CASE WHEN t.before IS NULL THEN 'site' ELSE 'page' END AS from_kind, coalesce(t.before, t.origin, 'Unknown') AS from_name,
                       CASE WHEN a.host IS NOT NULL AND NOT a.own THEN 'site' WHEN t.next IS NOT NULL THEN 'page' WHEN a.host IS NOT NULL THEN 'site' ELSE 'left' END AS to_kind,
                       CASE WHEN a.host IS NOT NULL AND NOT a.own THEN a.host ELSE coalesce(t.next, a.host, '') END AS to_name
                  FROM step t LEFT JOIN away a ON a.session_id = t.session_id AND a.at = t.at
            )
            SELECT 'from' AS side, page, from_kind AS kind, from_name AS name, now, count(*) AS n FROM way GROUP BY 1, 2, 3, 4, 5
            UNION ALL
            SELECT 'to', page, to_kind, to_name, now, count(*) FROM way GROUP BY 1, 2, 3, 4, 5");
        $flow = [];
        foreach ($rows as $r) {
            if ($page !== null && $r['page'] !== $page) continue;
            $flow[$r['page']] ??= ['from' => [], 'to' => []];
            $way = &$flow[$r['page']][$r['side']][$r['kind'] . $r['name']];
            $way ??= ['kind' => $r['kind'], 'name' => $r['name']];
            $this->pair($way, $r, ['n']);
            unset($way);
        }
        return array_map(static fn(array $f): array => array_map(static function (array $side): array {
            usort($side, static fn(array $a, array $b): int => $b['n'] <=> $a['n']);
            return $side;
        }, $f), $flow);
    }

    /**
     * The visits of the whole site: the source, the page they came in on, and how they ended: with a link to
     * another site (the last one pressed), after one page, or after more than one.
     *
     * @return list<array{origin:string, page:string, end:'site'|'one'|'more', host:string, n:int}>
     */
    public function siteFlow(): array
    {
        $own = $this->own();
        return $this->rows("
            WITH seen AS (
                SELECT p.session_id, coalesce(s.origin, 'Unknown') AS origin, (array_agg({$this->page('p')} ORDER BY p.timestamp, p.id))[1] AS page, count(DISTINCT {$this->page('p')}) AS pages
                  FROM statio.pageviews p JOIN statio.sessions s ON s.id = p.session_id
                 WHERE p.site_id = :site AND p.timestamp >= :f AND s.started_at >= :f AND {$this->visits()}
                 GROUP BY 1, 2
            ), away AS (
                SELECT DISTINCT ON (e.session_id) e.session_id, regexp_replace(lower(e.metadata->>'host'), '^www\\.', '') AS host
                  FROM statio.events e
                 WHERE e.site_id = :site AND e.event_type = 'outbound_click' AND e.timestamp >= :f AND e.metadata->>'host' <> ''
                   AND right('.' || lower(e.metadata->>'host'), 1 + length({$own})) <> '.' || {$own}
                 ORDER BY e.session_id, e.timestamp DESC, e.id DESC
            )
            SELECT v.origin, v.page, CASE WHEN a.host IS NOT NULL THEN 'site' WHEN v.pages > 1 THEN 'more' ELSE 'one' END AS end, coalesce(a.host, '') AS host, count(*) AS n
              FROM seen v LEFT JOIN away a USING (session_id) GROUP BY 1, 2, 3, 4 ORDER BY 5 DESC, 1, 2, 3, 4");
    }

    /** The countries people were in. */
    public function countries(): array
    {
        $list = [];
        foreach ($this->rows("SELECT {$this->now('s.started_at')} AS now, s.ip_country AS name, count(DISTINCT s.visitor_id) AS people FROM statio.sessions s WHERE {$this->visits()} AND s.ip_country <> '' GROUP BY 1, 2") as $r) {
            $list[$r['name']] ??= ['name' => $r['name']];
            $this->pair($list[$r['name']], $r, ['people']);
        }
        return $this->ranked($list);
    }

    /**
     * What people did one after another within a visit: the first four different steps, the most usual way first.
     *
     * @return list<array{steps:list<string>, more:bool, visits:int}>
     */
    public function inARow(int $limit = 100): array
    {
        $rows = $this->rows("
            WITH did AS (
                SELECT e.session_id, e.event_type AS step, e.timestamp AS at, e.id, lag(e.event_type) OVER w AS before
                  FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                 WHERE e.site_id = :site AND e.timestamp >= :f AND s.started_at >= :f AND e.duplicate_of IS NULL AND {$this->visits()}
                   AND e.event_type NOT IN ('pageview', 'landing_view', 'section_view')
                WINDOW w AS (PARTITION BY e.session_id ORDER BY e.timestamp, e.id)
            ), way AS (
                SELECT session_id, (array_agg(step ORDER BY at, id))[1:4] AS steps, count(*) > 4 AS more FROM did WHERE before IS DISTINCT FROM step GROUP BY 1
            )
            SELECT to_json(steps) AS steps, more, count(*) AS visits FROM way GROUP BY way.steps, more ORDER BY 3 DESC, way.steps LIMIT {$limit}");
        return array_map(static fn(array $r): array => ['steps' => json_decode($r['steps'], true)] + $r, $rows);
    }

    /** Who the visits were: person, probably a person, unclear or automation, and why; then where the people were and on what. */
    public function traffic(): array
    {
        $in = "s.site_id = :site AND {$this->within('s.started_at')}";
        $labels = $this->rows("SELECT {$this->now('s.started_at')} AS now, {$this->point('s.started_at')} AS point, coalesce(s.visit_label, 'unclear') AS label, count(*) AS n
                                 FROM statio.sessions s WHERE {$in} GROUP BY 1, 2, 3", zone: true);
        $line = $this->line();
        $totals = ['person' => [0, 0], 'likely' => [0, 0], 'unclear' => [0, 0], 'automation' => [0, 0]];
        foreach ($labels as $r) {
            $totals[$r['label']][(int) !$r['now']] += $r['n'];
            $line[$r['point']][$r['label']] = $r['n'];
        }
        $reasons = $this->rows("SELECT s.visit_label AS label, s.visit_reasons[1] AS reason, count(*) AS n FROM statio.sessions s
                                 WHERE s.site_id = :site AND s.started_at >= :f AND s.started_at < :t AND s.visit_label IS NOT NULL GROUP BY 1, 2 ORDER BY 3 DESC");
        // Every visit, automation too: the kind of network is what tells one from the other.
        $networks = [];
        foreach ($this->rows("SELECT {$this->now('s.started_at')} AS now, s.network_name AS name, s.network_type AS type, count(*) AS visits, count(*) FILTER (WHERE s.visit_label = 'person') AS person, count(*) FILTER (WHERE s.visit_label = 'likely') AS likely,
                                     count(*) FILTER (WHERE coalesce(s.visit_label, 'unclear') = 'unclear') AS unclear, count(*) FILTER (WHERE s.visit_label = 'automation') AS automation
                                FROM statio.sessions s WHERE {$in} GROUP BY 1, 2, 3") as $r) {
            $key = $r['type'] . '|' . $r['name'];
            $networks[$key] ??= ['name' => $r['name'], 'type' => $r['type']];
            $this->pair($networks[$key], $r, ['visits', 'person', 'likely', 'unclear', 'automation']);
        }
        usort($networks, static fn(array $a, array $b): int => $b['visits'] <=> $a['visits']);
        $cuts = ['country' => 's.ip_country', 'city' => "nullif(concat_ws(', ', nullif(s.ip_city, ''), nullif(s.ip_region, ''), s.ip_country), s.ip_country)", 'device' => 's.device', 'browser' => 's.browser',
                 'screen' => 's.screen_class', 'language' => "split_part(s.language, '-', 1)", 'organization' => "CASE WHEN s.network_type = 'organization' THEN s.network_name END"];
        $names = implode(', ', array_keys($cuts));
        $who = array_fill_keys(array_keys($cuts), []);
        foreach ($this->rows("
            WITH v AS MATERIALIZED (
                SELECT {$this->now('s.started_at')} AS now, s.visitor_id, " . implode(', ', array_map(static fn(string $k, string $v): string => "nullif({$v}, '') AS {$k}", array_keys($cuts), $cuts)) . "
                  FROM statio.sessions s WHERE {$this->visits()}
            )
            SELECT now, grouping({$names}) AS g, coalesce({$names}) AS name, count(DISTINCT visitor_id) AS people, count(*) AS visits
              FROM v GROUP BY GROUPING SETS (" . implode(', ', array_map(static fn(string $k): string => "(now, {$k})", array_keys($cuts))) . ')') as $r) {
            if ($r['name'] === null) continue;
            // grouping() has one bit per cut, the first cut the highest; the cut of this row is the bit that is off.
            $cut = array_keys($cuts)[count($cuts) - 1 - (int) log((2 ** count($cuts) - 1) ^ $r['g'], 2)];
            $who[$cut][$r['name']] ??= ['name' => $r['name']];
            $this->pair($who[$cut][$r['name']], $r, ['people', 'visits']);
        }
        $who = array_map($this->ranked(...), $who);
        return ['totals' => $totals, 'back' => $this->back(), 'days' => $this->pairs($line), 'reasons' => $reasons, 'networks' => $networks, 'who' => $who];
    }

    /**
     * Those who came for the first time and those who came back. A person has come back when
     * a visit is on a later day, in the chosen time zone, than the first one ever seen of them. In the
     * line a person counts at every point they came, in the totals once.
     */
    private function back(): array
    {
        $line = $this->line();
        $totals = array_fill_keys(['new', 'back'], ['people' => 0, 'visits' => 0, 'views' => 0]);
        foreach ($this->rows("
            WITH came AS MATERIALIZED (
                SELECT s.visitor_id, {$this->point('s.started_at')} AS point, coalesce(v.views, 0) AS views,
                       (s.started_at AT TIME ZONE :tz)::date > (p.first_seen_at AT TIME ZONE :tz)::date AS again
                  FROM statio.sessions s JOIN statio.visitors p ON p.id = s.visitor_id {$this->views()}
                 WHERE s.site_id = :site AND s.started_at >= :f AND s.started_at < :t AND " . self::PERSON . "
            ), each AS (
                SELECT point, bool_or(again) AS back, count(*) AS visits, sum(views) AS views FROM came GROUP BY GROUPING SETS ((visitor_id, point), (visitor_id))
            )
            SELECT point, back, count(*) AS people, sum(visits)::int AS visits, sum(views)::int AS views FROM each GROUP BY 1, 2", zone: true) as $r) {
            $kind = $r['back'] ? 'back' : 'new';
            if ($r['point'] === null) $totals[$kind] = ['people' => $r['people'], 'visits' => $r['visits'], 'views' => $r['views']];
            else $line[$r['point']][$kind] = $r['people'];
        }
        return $totals + ['days' => array_column($this->pairs($line), 'now')];
    }

    /** The same people and results by the bare address they came from, or by the tag in the link when it has one. */
    private function domains(): array
    {
        $name = static fn(string $t): string => "CASE WHEN coalesce({$t}.channel, 'unknown') = 'unknown' THEN 'unknown' ELSE coalesce({$t}.source, '(direct)') END";
        $domains = [];
        foreach ($this->rows("
            WITH {$this->results()}, came AS (
                SELECT {$this->now('s.started_at')} AS now, {$name('s')} AS domain, min(s.channel) AS channel, count(DISTINCT s.visitor_id) AS people, count(*) AS visits, coalesce(sum(v.views), 0)::int AS views
                  FROM statio.sessions s {$this->views()} WHERE {$this->visits()} GROUP BY 1, 2
            ), got AS (
                SELECT now, {$name('r')} AS domain, min(channel) AS channel, {$this->kinds()} FROM r GROUP BY 1, 2
            )
            SELECT now, domain, coalesce(came.channel, got.channel, 'unknown') AS channel, coalesce(people, 0) AS people, coalesce(visits, 0) AS visits, coalesce(views, 0) AS views, {$this->kindNames('coalesce(%s, 0)')} FROM came FULL JOIN got USING (now, domain)") as $r) {
            $domains[$r['domain']] ??= ['domain' => $r['domain'], 'channel' => $r['channel']];
            $this->pair($domains[$r['domain']], $r, self::OF_SOURCE);
        }
        return $this->ranked($domains);
    }

    /** Campaigns by their tags. */
    private function campaigns(): array
    {
        $rows = $this->rows("
            WITH {$this->results()}, came AS (
                SELECT {$this->now('s.started_at')} AS now, s.origin, s.utm_campaign AS campaign, count(DISTINCT s.visitor_id) AS people
                  FROM statio.sessions s WHERE {$this->visits()} AND s.utm_campaign <> '' GROUP BY 1, 2, 3
            ), got AS (
                SELECT now, origin, campaign, {$this->kinds()} FROM r WHERE campaign <> '' GROUP BY 1, 2, 3
            )
            SELECT now, origin, campaign, coalesce(people, 0) AS people, {$this->kindNames('coalesce(%s, 0)')} FROM came FULL JOIN got USING (now, origin, campaign)");
        $list = [];
        foreach ($rows as $r) {
            $key = $r['origin'] . '|' . $r['campaign'];
            $list[$key] ??= ['origin' => $r['origin'], 'campaign' => $r['campaign']];
            $this->pair($list[$key], $r);
        }
        return $this->ranked($list);
    }

    /** What moved the number of people and of the main result most: one origin, landing page or country each. */
    private function changes(?string $main): array
    {
        $cuts = ['origin' => ['s.origin', 'r.origin'], 'page' => ['s.page', null], 'country' => ['s.ip_country', 'r.country']];
        $found = [];
        foreach ($cuts as $cut => [$visit, $result]) {
            $from = $cut !== 'page' ? "statio.sessions s WHERE {$this->visits()}" : "(
                SELECT DISTINCT ON (p.session_id) s.started_at, s.visitor_id, {$this->page('p')} AS page
                  FROM statio.pageviews p JOIN statio.sessions s ON s.id = p.session_id
                 WHERE p.site_id = :site AND p.timestamp >= :pf AND {$this->visits()} ORDER BY p.session_id, p.timestamp, p.id) s WHERE true";
            foreach ($this->rows("SELECT {$visit} AS name, count(DISTINCT s.visitor_id) FILTER (WHERE s.started_at >= :f) AS n, count(DISTINCT s.visitor_id) FILTER (WHERE s.started_at < :f) AS was
                                    FROM {$from} GROUP BY 1") as $r) {
                $found[] = ['of' => 'people', 'by' => $cut] + $r;
            }
            if ($main !== null && $result !== null) {
                foreach ($this->rows("WITH {$this->results()} SELECT {$result} AS name, coalesce(sum(n) FILTER (WHERE now), 0) AS n, coalesce(sum(n) FILTER (WHERE NOT now), 0) AS was FROM r WHERE kind = '{$main}' GROUP BY 1") as $r) {
                    $found[] = ['of' => $main, 'by' => $cut] + $r;
                }
            }
        }
        // Where most people live moves with the total and explains nothing.
        $all = array_sum(array_map(static fn(array $c): int => $c['of'] === 'people' && $c['by'] === 'country' ? $c['n'] + $c['was'] : 0, $found));
        $home = array_column(array_filter($found, static fn(array $c): bool => $c['of'] === 'people' && $c['by'] === 'country' && 2 * ($c['n'] + $c['was']) > $all), 'name');
        $found = array_filter($found, static fn(array $c): bool => $c['by'] !== 'country' || !in_array($c['name'], $home, true));
        // A change within chance is not news: two standard deviations of the difference of two counts.
        $found = array_filter($found, static fn(array $c): bool => (string) $c['name'] !== '' && abs($c['n'] - $c['was']) > max(4, 2 * sqrt($c['n'] + $c['was'])));
        // Orders come in tens and people in thousands: the result first, or it would never be seen.
        usort($found, static fn(array $a, array $b): int => [$b['of'] !== 'people', abs($b['n'] - $b['was'])] <=> [$a['of'] !== 'people', abs($a['n'] - $a['was'])]);
        return $found;
    }

    /** The result a site is judged by: the first kind it has, orders before sign-ups before leads. */
    private static function main(array $totals): ?string
    {
        foreach (self::KINDS as $kind) {
            if (array_sum($totals[$kind]) > 0) return $kind;
        }
        return null;
    }

    /** CTE r: one row per result of both periods. */
    private function results(): string
    {
        $visit = 'coalesce(b.id, s.id) AS visit, s.visitor_id, s.channel, s.origin, s.source, coalesce(b.utm_campaign, s.utm_campaign) AS campaign, s.ip_country AS country';
        $join = 'LEFT JOIN statio.sessions s ON s.id = x.session_id LEFT JOIN statio.sessions b ON b.id = s.source_session_id';
        $kind = "CASE WHEN e.event_type = 'purchase' THEN 'order' WHEN e.event_type IN ('sign_up', 'signup') THEN 'signup' ELSE 'contact' END";
        return "r AS MATERIALIZED (
            SELECT {$this->now('x.at')} AS now, x.kind, x.detail, x.at, x.n, x.money, {$visit}
              FROM (SELECT DISTINCT ON (CASE WHEN {$kind} = 'contact' AND e.session_id IS NOT NULL THEN e.session_id || e.event_type ELSE e.id::text END, {$this->now('e.timestamp')})
                           e.session_id, {$kind} AS kind, CASE WHEN {$kind} = 'contact' THEN e.event_type ELSE '' END AS detail, e.timestamp AS at,
                           CASE WHEN e.event_type = 'purchase' AND e.event_value < 0 THEN 0 ELSE 1 END AS n, CASE WHEN e.event_type = 'purchase' THEN e.event_value END AS money
                      FROM statio.events e
                     WHERE e.site_id = :site AND {$this->within('e.timestamp')} AND e.duplicate_of IS NULL
                       AND e.event_type IN ('purchase', 'sign_up', 'signup', 'phone_click', 'email_click', 'whatsapp_click', 'reveal_contact')
                       AND " . self::NOT_TEST . " AND (e.event_type <> 'purchase' OR e.event_value <> 0)) x {$join}
             WHERE x.kind = 'order' OR s.visit_label IS DISTINCT FROM 'automation'
            UNION ALL
            SELECT {$this->now('x.at')}, 'lead', x.source, x.at, 1, NULL, {$visit}
              FROM (SELECT l.session_id, l.source, l.created_at AS at FROM statio.leads l WHERE l.site_id = :site AND {$this->within('l.created_at')} AND NOT l.is_suspect) x {$join}
             WHERE s.visit_label IS DISTINCT FROM 'automation')";
    }

    private function kinds(): string
    {
        return implode(', ', array_map(static fn(string $k): string => "coalesce(sum(n) FILTER (WHERE kind = '{$k}'), 0) AS \"{$k}\"", self::KINDS)) . ', coalesce(sum(money), 0) AS money';
    }

    private function kindNames(string $format): string
    {
        return implode(', ', array_map(static fn(string $k): string => sprintf($format, "\"{$k}\"") . " AS \"{$k}\"", [...self::KINDS, 'money']));
    }

    private function now(string $time): string
    {
        return "({$time} >= :f)";
    }

    private function within(string $time): string
    {
        return "(({$time} >= :f AND {$time} < :t) OR ({$time} >= :pf AND {$time} < :pt))";
    }

    /** The visits of people in both periods. */
    private function visits(): string
    {
        return "s.site_id = :site AND {$this->within('s.started_at')} AND " . self::PERSON;
    }

    /** Pages opened in each visit, as v.views. */
    private function views(): string
    {
        return 'LEFT JOIN (SELECT session_id, count(*) AS views FROM statio.pageviews WHERE site_id = :site AND timestamp >= :pf GROUP BY 1) v ON v.session_id = s.id';
    }

    /** The host of the site an event e was on. */
    private function own(): string
    {
        return "(SELECT regexp_replace(lower(domain), '^www\\.', '') FROM statio.sites WHERE id = " . (is_array($this->site) ? 'e.site_id' : ':site') . ')';
    }

    /** A page of another host of the same site, a shop for one, is told apart by its host; of several sites every page is. */
    private function page(string $p): string
    {
        $host = "lower(split_part({$p}.url, '/', 3))";
        if (is_array($this->site)) return "(regexp_replace({$host}, '^www\\.', '') || coalesce(nullif(rtrim({$p}.url_path, '/'), ''), '/'))";
        return "(CASE WHEN {$host} = '' OR regexp_replace({$host}, '^www\\.', '') = (SELECT regexp_replace(lower(domain), '^www\\.', '') FROM statio.sites WHERE id = :site) THEN '' ELSE {$host} END
                 || coalesce(nullif(rtrim({$p}.url_path, '/'), ''), '/'))";
    }

    /** A page in a list of visits: the bare address, and its host too when the visits are of several sites. */
    private function landing(string $p): string
    {
        return is_array($this->site) ? $this->page($p) : "{$p}.url_path";
    }

    /** The number of the point a moment falls on: the period before has the first $points, this one the rest. Needs zone: true. */
    private function point(string $time): string
    {
        $n = $this->points;
        if ($this->hourly) return "(extract(hour FROM {$time} AT TIME ZONE :tz)::int + CASE WHEN {$this->now($time)} THEN {$n} ELSE 0 END)";
        // Counted back from the last day, so that the last week is a whole one and the first may be short.
        $back = fn(string $bound): string => "(date '" . (new \DateTimeImmutable($this->bounds[$bound]))->setTimezone($this->zone)->format('Y-m-d') . "' - ({$time} AT TIME ZONE :tz)::date) / {$this->step}";
        return "(CASE WHEN {$this->now($time)} THEN " . (2 * $n - 1) . " - {$back('t')} ELSE " . ($n - 1) . " - {$back('pt')} END)";
    }

    /** @return list<string> the points of this period: an hour as 2026-12-24T15, a day or the first day of a week as 2026-12-24 */
    private function labels(): array
    {
        $labels = [];
        for ($i = 0; $i < $this->points; $i++) {
            if ($this->hourly) {
                $labels[] = $this->from->format('Y-m-d') . sprintf('T%02d', $i);
                continue;
            }
            $back = ($this->points - $i) * $this->step - 1;
            $labels[] = max($this->from->format('Y-m-d'), $this->to->modify("-{$back} days")->format('Y-m-d'));
        }
        return $labels;
    }

    /** @return list<array<string,int|float>> an empty place for every point of both periods */
    private function line(): array
    {
        return array_fill(0, 2 * $this->points, []);
    }

    /** @return list<array{day:string, now:array<string,int|float>, was:array<string,int|float>}> each point beside the same point of the period before */
    private function pairs(array $line): array
    {
        $out = [];
        foreach ($this->labels() as $i => $label) {
            $out[] = ['day' => $label, 'now' => $line[$this->points + $i], 'was' => $line[$i]];
        }
        return $out;
    }

    /** What gave programs away: the signs over all visits, and the names automation gives itself. */
    public function automation(): array
    {
        $in = 's.site_id = :site AND s.started_at >= :f AND s.started_at < :t';
        return [
            'signs' => $this->rows("SELECT x.sign, count(*) AS visits, round(avg(x.points::numeric))::int AS points FROM statio.sessions s
                                      CROSS JOIN LATERAL jsonb_each_text(CASE WHEN jsonb_typeof(s.bot_signals) = 'object' THEN s.bot_signals ELSE '{}' END) x(sign, points)
                                     WHERE {$in} AND x.points ~ '^-?[0-9.]+$' GROUP BY 1 ORDER BY 2 DESC, 1"),
            'names' => $this->rows("SELECT coalesce(nullif(s.user_agent, ''), 'No name') AS name, count(*) AS visits FROM statio.sessions s WHERE {$in} AND s.visit_label = 'automation' GROUP BY 1 ORDER BY 2 DESC, 1 LIMIT 200"),
        ];
    }

    /** The people who stayed the longest, and what a measured page is on average. */
    public function longest(int $limit = 100): array
    {
        // A page reports more than once, each time the whole sum so far.
        $measured = "m AS MATERIALIZED (SELECT b.session_id, b.pageview_id, max(b.time_on_page_ms) AS ms, max(b.scroll_depth) AS scroll, max(b.clicks) AS clicks, max(b.mouse_distance_px) AS mouse
                       FROM statio.behavior b JOIN statio.sessions s ON s.id = b.session_id
                      WHERE b.site_id = :site AND b.timestamp >= :f AND s.started_at >= :f AND s.started_at < :t AND " . self::PERSON . ' GROUP BY 1, 2)';
        $all = $this->rows("WITH {$measured} SELECT count(*) AS pages, coalesce(round(avg(ms)), 0)::bigint AS ms, coalesce(round(avg(scroll)), 0)::int AS scroll FROM m WHERE ms IS NOT NULL")[0];
        return $all + ['visits' => $this->rows("
            WITH {$measured}, v AS (SELECT session_id AS id, sum(ms) AS ms, max(scroll) AS scroll, sum(clicks) AS clicks, sum(mouse) AS mouse FROM m GROUP BY 1 HAVING sum(ms) > 0 ORDER BY 2 DESC, 1 LIMIT {$limit})
            SELECT v.*, (SELECT {$this->landing('p')} FROM statio.pageviews p WHERE p.session_id = v.id ORDER BY p.timestamp, p.id LIMIT 1) AS page FROM v ORDER BY v.ms DESC, v.id")];
    }

    /** How many visits of each kind the period has. */
    public function visitCounts(): array
    {
        $rows = $this->rows("SELECT coalesce(s.visit_label, 'unclear') AS label, count(*) AS n FROM statio.sessions s WHERE s.site_id = :site AND s.started_at >= :f AND s.started_at < :t GROUP BY 1");
        return array_column($rows, 'n', 'label') + ['person' => 0, 'likely' => 0, 'unclear' => 0, 'automation' => 0];
    }

    /**
     * Visits of the period, the newest first, to go through them one by one.
     * The order of the rows is the time and then the number, so pages of the list never overlap.
     */
    public function visitList(?string $label = 'person', int $limit = 100, int $offset = 0): array
    {
        $who = match ($label) { null => 'true', 'person', 'likely', 'automation' => "s.visit_label = '{$label}'", 'unclear' => "coalesce(s.visit_label, 'unclear') = 'unclear'" };
        $in = "s.site_id = :site AND s.started_at >= :f AND s.started_at < :t AND {$who}";
        $rows = $this->rows("
            WITH v AS MATERIALIZED (SELECT s.* FROM statio.sessions s WHERE {$in} ORDER BY s.started_at DESC, s.id DESC LIMIT {$limit} OFFSET {$offset})
            SELECT v.id, {$this->utc('v.started_at')} AS at, coalesce(v.visit_label, 'unclear') AS label, p.page, v.channel, v.origin, v.ip_country AS country, v.ip_city AS city,
                   v.device, v.browser, v.network_name AS network, coalesce(p.pages, 0) AS pages, coalesce(b.ms, 0) AS ms, coalesce(b.clicks, 0) AS clicks, coalesce(b.mouse, 0) AS mouse,
                   e.did, coalesce(e.money, 0) AS money, (SELECT count(*) FROM statio.sessions a WHERE a.visitor_id = v.visitor_id) AS times
              FROM v
              LEFT JOIN LATERAL (SELECT count(*) AS pages, (array_agg({$this->landing('q')} ORDER BY timestamp, id))[1] AS page FROM statio.pageviews q WHERE session_id = v.id) p ON true
              LEFT JOIN LATERAL (SELECT sum(ms) AS ms, sum(clicks) AS clicks, sum(mouse) AS mouse FROM (
                    SELECT max(time_on_page_ms) AS ms, max(clicks) AS clicks, max(mouse_distance_px) AS mouse FROM statio.behavior WHERE session_id = v.id GROUP BY pageview_id) x) b ON true
              LEFT JOIN LATERAL (SELECT string_agg(DISTINCT event_type, ',') FILTER (WHERE event_type NOT IN ('pageview', 'landing_view', 'section_view', 'scroll_depth', 'read_time', 'time_on_page', 'cta_impression')) AS did,
                    sum(event_value) FILTER (WHERE event_type = 'purchase') AS money FROM statio.events WHERE session_id = v.id) e ON true
             ORDER BY v.started_at DESC, v.id DESC");
        foreach ($rows as &$r) {
            $r['did'] = $r['did'] === null ? [] : explode(',', $r['did']);
            $r['money'] = (float) $r['money'];
        }
        return ['total' => $this->rows("SELECT count(*) AS n FROM statio.sessions s WHERE {$in}")[0]['n'], 'rows' => $rows];
    }

    /** One visit of this site, of any day: who, from where, every page and event in turn, and how the hand moved. */
    public function visitCard(int $id): ?array
    {
        $visit = $this->rows("
            SELECT s.id, {$this->utc('s.started_at')} AS at, coalesce(s.visit_label, 'unclear') AS label, to_json(s.visit_reasons) AS reasons, s.channel, s.origin, s.referrer, s.landing_page,
                   s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content, s.ip_truncated::text AS ip, s.ip_country AS country, s.ip_region AS region, s.ip_city AS city,
                   s.network_name AS network, s.network_type, s.device, s.os, s.browser, s.app, s.language, s.timezone, s.user_agent, s.bot_score, s.bot_signals,
                   s.visitor_id, {$this->utc('v.first_seen_at')} AS first_seen
              FROM statio.sessions s LEFT JOIN statio.visitors v ON v.id = s.visitor_id WHERE s.site_id = :site AND s.id = {$id}")[0] ?? null;
        if ($visit === null) return null;
        $person = (int) $visit['visitor_id'];
        unset($visit['visitor_id']);
        $visit['reasons'] = json_decode($visit['reasons'] ?? '[]', true);
        $visit['bot_signals'] = json_decode($visit['bot_signals'] ?? '[]', true) ?: [];
        // A page reports what was done on it more than once, each time the whole sum so far.
        $visit['pages'] = $this->rows("
            SELECT p.id, {$this->utc('p.timestamp')} AS at, {$this->page('p')} AS page, p.title, b.*
              FROM statio.pageviews p LEFT JOIN LATERAL (
                   SELECT max(time_on_page_ms) AS ms, max(scroll_depth) AS scroll, max(clicks) AS clicks, max(touches) AS touches, max(keystrokes) AS keys, max(mouse_distance_px) AS mouse,
                          max(mouse_direction_changes) AS turns, (array_agg(mouse_straight_line_ratio ORDER BY timestamp DESC))[1] AS straight, max(scroll_direction_changes) AS scroll_turns,
                          min(time_to_first_move_ms) AS first_move, min(time_to_first_click_ms) AS first_click, min(time_to_first_scroll_ms) AS first_scroll
                     FROM statio.behavior WHERE session_id = p.session_id AND pageview_id = p.id) b ON true
             WHERE p.site_id = :site AND p.session_id = {$id} ORDER BY p.timestamp, p.id");
        $visit['events'] = $this->rows("SELECT {$this->utc('e.timestamp')} AS at, e.pageview_id AS page, e.event_type AS event, e.event_label AS label, e.event_value AS value, e.metadata AS data
                                          FROM statio.events e WHERE e.site_id = :site AND e.session_id = {$id} ORDER BY e.timestamp, e.id");
        foreach ($visit['events'] as &$e) {
            $e['data'] = json_decode($e['data'] ?? '[]', true) ?: [];
        }
        $visit['others'] = $person === 0 ? [] : $this->rows("
            SELECT s.id, {$this->utc('s.started_at')} AS at, s.origin, coalesce(s.visit_label, 'unclear') AS label, (SELECT count(*) FROM statio.pageviews p WHERE p.session_id = s.id) AS pages
              FROM statio.sessions s WHERE s.site_id = :site AND s.visitor_id = {$person} AND s.id <> {$id} ORDER BY s.started_at DESC, s.id DESC");
        return $visit;
    }

    /**
     * Who left a way to answer them on these sites, the newest first. A lead can come without any visit, also
     * before the first one was measured, so its period is that of the calendar and not of the visits.
     *
     * @param list<string> $sites
     */
    public static function leads(PDO $db, array $sites, string $period, \DateTimeZone $zone, ?\DateTimeImmutable $now = null): array
    {
        $days = self::PERIODS[$period];
        $from = $days === null ? '-infinity' : ($now ?? new \DateTimeImmutable())->setTimezone($zone)->setTime(0, 0)->modify('-' . ($days - 1) . ' days')->format('c');
        if ($sites === []) return [];
        $stmt = $db->prepare('SELECT ' . self::LEAD . ' WHERE l.site_id IN (' . implode(',', array_fill(0, count($sites), '?')) . ') AND l.created_at >= ?::timestamptz ORDER BY l.created_at DESC, l.id DESC');
        $stmt->execute([...$sites, $from]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function leadCard(int $id): ?array
    {
        $lead = $this->rows('SELECT l.metadata, s.referrer, s.utm_content, s.bot_score, ' . self::LEAD . " WHERE l.site_id = :site AND l.id = {$id}")[0] ?? null;
        if ($lead !== null) $lead['metadata'] = json_decode($lead['metadata'] ?? '[]', true) ?: [];
        return $lead;
    }

    private const LEAD = "l.id, l.site_id AS site, to_char(l.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS at, l.name, l.email, l.phone, l.message, l.source, l.is_suspect AS suspect, l.session_id AS visit,
               to_char(l.notified_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS told, s.channel, s.origin, s.landing_page, s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.referrer_domain
          FROM statio.leads l LEFT JOIN statio.sessions s ON s.id = l.session_id";

    private function utc(string $time): string
    {
        return "to_char({$time} AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')";
    }

    /** Puts the figures of a row into [now, before]. */
    private function pair(array &$into, array $row, array $fields = ['people', ...self::KINDS, 'money']): void
    {
        foreach ($fields as $f) {
            $into[$f] ??= [0, 0];
            $into[$f][(int) !$row['now']] = $f === 'money' ? (float) $row[$f] : $row[$f];
        }
    }

    private function ranked(array $list): array
    {
        foreach ($list as &$row) {
            $row['people'] ??= [0, 0];
        }
        unset($row);
        usort($list, static fn(array $a, array $b): int => [$b['people'][0], $b['people'][1]] <=> [$a['people'][0], $a['people'][1]]);
        return $list;
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, bool $zone = false, array $texts = []): array
    {
        $binds = ['site' => is_array($this->site) ? '{' . implode(',', array_map(static fn(string $id): string => '"' . addcslashes($id, '"\\') . '"', $this->site)) . '}' : $this->site] + $this->bounds + ($zone ? ['tz' => $this->zone->getName()] : []) + $texts;
        if (is_array($this->site)) $sql = str_replace('= :site', '= ANY(:site::text[])', $sql);
        // One value stands in many places, which a server-side prepared statement does not allow by name.
        $values = [];
        $sql = preg_replace_callback('/(?<!:):(' . implode('|', ['site', 'pf', 'pt', 'tz', 'f', 't', ...array_keys($texts)]) . ')\b/', static function (array $m) use ($binds, &$values): string {
            $values[] = $binds[$m[1]];
            return match ($m[1]) { 'pf', 'pt', 'f', 't' => '?::timestamptz', default => '?::text' };
        }, $sql);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
