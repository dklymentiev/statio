<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Storage\SiteRepository;

/**
 * Small read-only service for rendering the dashboard home stats.
 * All queries are filtered by the ACL-scoped list of site ids.
 */
final class DashboardService
{
    private bool $superAdmin = false;

    private static function clampLimit(int $limit): int
    {
        return max(1, min(500, $limit));
    }

    public function __construct(
        private readonly PDO $db,
        private readonly SiteRepository $sites,
    ) {
    }

    public function asSuperAdmin(bool $flag = true): self
    {
        $this->superAdmin = $flag;
        return $this;
    }

    /**
     * Event types that count as a conversion (real visitor intent).
     *
     * Passive telemetry (scroll_depth, cta_impression, read_time, screen_view,
     * section_view, time_on_page, landing_view) and outbound_click are
     * deliberately NOT here -- they fire on their own and would drown the
     * signal. `events.event_category` exists in the schema but is filled on a
     * single row across the whole DB, so classification lives here, not in SQL.
     *
     * Value is identical to the list previously inlined in pageTimeseries(),
     * so promoting it to a constant changes no existing behaviour.
     *
     * @var string[]
     */
    public const GOAL_EVENT_TYPES = [
        'purchase', 'checkout_start', 'add_to_cart', 'form_submit',
        'signup', 'sign_up', 'phone_click', 'whatsapp_click', 'reveal_contact', 'cta_click',
    ];

    /**
     * Ranges accepted across views.
     * @return array<string,string>
     */
    public const RANGES = [
        '24h' => '24 hours',
        '7d'  => '7 days',
        '30d' => '30 days',
        'all' => '100 years',
    ];

    /**
     * Validate a `range` input into a normalized form usable by scopeWindow().
     * Accepts either a preset string from RANGES, or an associative array with
     * {from, to} as YYYY-MM-DD dates (inclusive).
     *
     * Returns the normalized value: string preset or array{from:string,to:string}.
     * Throws \InvalidArgumentException on bad input -- callers translate to the
     * right error envelope (REST 400 / MCP -32602).
     *
     * @param mixed $range
     * @return string|array{from:string,to:string}
     */
    public static function validateRange($range): string|array
    {
        if (is_string($range)) {
            if (!isset(self::RANGES[$range])) {
                throw new \InvalidArgumentException(
                    "range invalid: '{$range}'. Allowed presets: " . implode(', ', array_keys(self::RANGES))
                    . " or object {from:YYYY-MM-DD,to:YYYY-MM-DD}"
                );
            }
            return $range;
        }
        if (is_array($range)) {
            $from = $range['from'] ?? null;
            $to   = $range['to']   ?? null;
            if (!self::isYmd($from) || !self::isYmd($to)) {
                throw new \InvalidArgumentException('range.from and range.to must be YYYY-MM-DD strings');
            }
            if ($from > $to) {
                throw new \InvalidArgumentException('range.from must be <= range.to');
            }
            return ['from' => $from, 'to' => $to];
        }
        throw new \InvalidArgumentException('range must be a preset string or {from,to} object');
    }

    private static function isYmd(mixed $s): bool
    {
        if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{visitors:int, sessions:int, pageviews:int, bots:int} */
    public function stats(int $userId, string|array $range = '24h', ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) {
            return ['visitors' => 0, 'sessions' => 0, 'pageviews' => 0, 'bots' => 0];
        }
        [$tw, $tb] = $this->timeWhere($window, 'p.timestamp');

        $stmt = $this->db->prepare(
            "SELECT
                COUNT(DISTINCT v.id)     AS visitors,
                COUNT(DISTINCT s.id)     AS sessions,
                COUNT(p.id)              AS pageviews,
                COUNT(DISTINCT CASE WHEN s.is_bot THEN s.id END) AS bots
             FROM statio.pageviews p
        LEFT JOIN statio.sessions s ON s.id = p.session_id
        LEFT JOIN statio.visitors v ON v.id = s.visitor_id
            WHERE {$tw}
              AND p.site_id IN ({$placeholders})"
        );
        $stmt->execute([...$tb, ...$siteIds]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'visitors'  => (int) ($row['visitors']  ?? 0),
            'sessions'  => (int) ($row['sessions']  ?? 0),
            'pageviews' => (int) ($row['pageviews'] ?? 0),
            'bots'      => (int) ($row['bots']      ?? 0),
        ];
    }

    /** @return array<int,array{path:string, views:int, visitors:int}> */
    public function topPages(int $userId, string|array $range, int $limit = 20, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'p.timestamp');

        $stmt = $this->db->prepare(
            "SELECT COALESCE(p.url_path, '/') AS path,
                    COUNT(*)                 AS views,
                    COUNT(DISTINCT s.visitor_id) AS visitors
               FROM statio.pageviews p
          LEFT JOIN statio.sessions s ON s.id = p.session_id
              WHERE {$tw}
                AND p.site_id IN ({$placeholders})
           GROUP BY 1
           ORDER BY views DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$tb, ...$siteIds]);
        return array_map(fn($r) => ['path' => $r['path'], 'views' => (int) $r['views'], 'visitors' => (int) $r['visitors']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int,array{source:string, sessions:int}> */
    public function topSources(int $userId, string|array $range, int $limit = 20, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 's.started_at');

        $stmt = $this->db->prepare(
            "SELECT COALESCE(s.source, NULLIF(s.utm_source, ''), NULLIF(s.referrer_domain, ''), '(direct)') AS source,
                    COUNT(*)              AS sessions
               FROM statio.sessions s
              WHERE {$tw}
                AND s.site_id IN ({$placeholders})
           GROUP BY 1
           ORDER BY sessions DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$tb, ...$siteIds]);
        return array_map(fn($r) => ['source' => $r['source'], 'sessions' => (int) $r['sessions']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Comma-separated quoted goal types for inlining into SQL. Values come
     *  from a class constant, never from input. */
    public static function goalTypesSql(): string
    {
        return "'" . implode("','", self::GOAL_EVENT_TYPES) . "'";
    }

    /**
     * Funnel analysis. Given an ordered list of steps, each step is either:
     *   - "pageview:/path"     -> pageview with url_path = /path
     *   - "pageview"           -> any pageview (usually first step)
     *   - "event:type"         -> events.event_type = type
     * Returns per-step session count (sessions that reached that step in order,
     * inside the same session) plus drop-off percentage.
     *
     * Order constraint: step N's timestamp must be >= step N-1's timestamp
     * within the same session.
     *
     * @param string[] $steps
     * @return array<int,array{step:string, sessions:int, drop_from_prev_pct:float, conversion_from_start_pct:float}>
     */
    /** Strict whitelist: no user-influenced value may become a table name. */
    private const FUNNEL_TABLES = ['pageviews' => true, 'events' => true];

    public function funnel(int $userId, string $range, array $steps, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $interval] = $this->scope($userId, $range, $siteId);
        if ($siteIds === null || empty($steps)) return [];

        // Each step becomes a subquery producing (session_id, ts) pairs.
        $subs = [];
        $args = [];
        foreach ($steps as $i => $step) {
            [$table, $cond, $condArgs] = $this->stepSql($step);
            if (!isset(self::FUNNEL_TABLES[$table])) {
                throw new \InvalidArgumentException("invalid funnel table: {$table}");
            }
            $subs[] = "s{$i} AS (
                SELECT session_id, MIN(timestamp) AS ts
                  FROM statio.{$table}
                 WHERE timestamp > NOW() - INTERVAL '{$interval}'
                   AND site_id IN ({$placeholders})
                   {$cond}
              GROUP BY session_id
            )";
            foreach ($siteIds as $sid) $args[] = $sid;
            foreach ($condArgs as $ca) $args[] = $ca;
        }

        // Each step needs the one before it, in time order. LEFT, so that a visit that stopped still counts
        // for the steps it made: with INNER every step showed the figure of the last one.
        $joins = "s0";
        for ($i = 1; $i < count($steps); $i++) {
            $prev = $i - 1;
            $joins .= " LEFT JOIN s{$i} ON s{$i}.session_id = s{$prev}.session_id AND s{$i}.ts >= s{$prev}.ts";
        }

        $selects = [];
        for ($i = 0; $i < count($steps); $i++) {
            $selects[] = "COUNT(DISTINCT s{$i}.session_id) AS step_{$i}";
        }

        $sql = 'WITH ' . implode(', ', $subs)
             . ' SELECT ' . implode(', ', $selects)
             . ' FROM ' . $joins;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $counts = [];
        for ($i = 0; $i < count($steps); $i++) {
            $counts[] = (int) ($row["step_{$i}"] ?? 0);
        }
        $start = $counts[0] ?: 1; // avoid div/0

        $out = [];
        foreach ($steps as $i => $step) {
            $c = $counts[$i];
            $prev = $i === 0 ? $c : ($counts[$i - 1] ?: 1);
            $out[] = [
                'step'                     => $step,
                'sessions'                 => $c,
                'drop_from_prev_pct'       => $i === 0 ? 0.0 : round((1 - $c / $prev) * 100, 2),
                'conversion_from_start_pct'=> round($c / $start * 100, 2),
            ];
        }
        return $out;
    }

    /**
     * Translate a funnel-step token into a (table, WHERE fragment, binds)
     * triple. Two step forms are accepted:
     *   - `event:<type>` — filter events table by event_type (≤64 chars,
     *     same regex as the server-ingest event_type validation)
     *   - `pageview:<path>` — filter pageviews by url_path (≤512 chars,
     *     matching the `pageviews.url_path varchar(512)` column)
     *
     * Inputs are length- and format-validated before the
     * caller uses them as bound parameters. A malformed step throws so
     * the caller emits a clean 400, not a confusing downstream SQL error.
     *
     * @return array{0:string,1:string,2:array<int,string>} table, WHERE clause, args
     */
    private function stepSql(string $step): array
    {
        if (strlen($step) > 520) {
            throw new \InvalidArgumentException('funnel step too long');
        }
        if (str_starts_with($step, 'event:')) {
            $type = substr($step, 6);
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $type)) {
                throw new \InvalidArgumentException('funnel event_type format invalid');
            }
            return ['events', 'AND event_type = ?', [$type]];
        }
        if (str_starts_with($step, 'pageview:')) {
            $path = substr($step, 9);
            if ($path === '' || strlen($path) > 512) {
                throw new \InvalidArgumentException('funnel pageview path length invalid');
            }
            // Printable ASCII + common URL characters; block NUL, control bytes,
            // and everything outside what a real url_path would contain.
            if (!preg_match('#^[A-Za-z0-9/_\-.~%+&=?,;:@!$\'()*\[\]]+$#', $path)) {
                throw new \InvalidArgumentException('funnel pageview path format invalid');
            }
            return ['pageviews', 'AND url_path = ?', [$path]];
        }
        // Default = any pageview (empty-string step or unknown prefix falls here)
        return ['pageviews', '', []];
    }

    /**
     * Aggregate events by type with per-type stats for the range.
     *
     * Per-row event_value is intentionally NOT summed here. SUM(value) across
     * heterogeneous events (cart_add, checkout_start, purchase, …) is
     * meaningless on the dashboard — the same dollar amount of one purchase
     * lands in every preceding cart_add row of the same line item, so the
     * total double- or triple-counts revenue. Per-row values stay available
     * in recentEvents() and the events drill-down.
     *
     * @return array<int,array{event_type:string,count:int,unique_sessions:int,last_seen:string}>
     */
    public function topEvents(int $userId, string|array $range, int $limit = 50, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'timestamp');

        $stmt = $this->db->prepare(
            "SELECT event_type,
                    COUNT(*)                                     AS count,
                    COUNT(DISTINCT session_id)                   AS unique_sessions,
                    MAX(timestamp)::text                         AS last_seen
               FROM statio.events
              WHERE {$tw}
                AND site_id IN ({$placeholders})
                AND duplicate_of IS NULL
           GROUP BY event_type
           ORDER BY count DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$tb, ...$siteIds]);
        return array_map(fn($r) => [
            'event_type'      => $r['event_type'],
            'count'           => (int) $r['count'],
            'unique_sessions' => (int) $r['unique_sessions'],
            'last_seen'       => (string) $r['last_seen'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Recent events for drill-down view.
     * @return array<int,array<string,mixed>>
     */
    public function recentEvents(int $userId, string|array $range, ?string $typeFilter, int $limit = 100, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'e.timestamp');

        $args = [...$tb, ...$siteIds];
        $typeClause = '';
        if ($typeFilter !== null && $typeFilter !== '') {
            $typeClause = 'AND e.event_type = ?';
            $args[] = $typeFilter;
        }

        $stmt = $this->db->prepare(
            "SELECT e.timestamp, e.event_type, e.event_value, e.event_label,
                    e.event_category, e.metadata, st.domain,
                    s.session_token, v.visitor_token
               FROM statio.events e
               JOIN statio.sites st     ON st.id = e.site_id
          LEFT JOIN statio.sessions s   ON s.id = e.session_id
          LEFT JOIN statio.visitors v   ON v.id = s.visitor_id
              WHERE {$tw}
                AND e.site_id IN ({$placeholders})
                {$typeClause}
           ORDER BY e.timestamp DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * UTM keywords + source breakdown (utm_term aggregation).
     * Moved from SiteApiController so REST and MCP share one source.
     *
     * @return array<int,array{keyword:string,source:string,paid:string,sessions:int}>
     */
    public function keywords(int $userId, string|array $range, int $limit = 50, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'started_at');

        $stmt = $this->db->prepare(
            "SELECT COALESCE(utm_term, '(none)') AS keyword,
                    COALESCE(utm_source, 'direct') AS source,
                    COALESCE(ad_platform, '-') AS paid,
                    COUNT(*) AS sessions
               FROM statio.sessions
              WHERE {$tw}
                AND site_id IN ({$placeholders})
                AND utm_term IS NOT NULL
           GROUP BY 1, 2, 3
           ORDER BY sessions DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$tb, ...$siteIds]);
        return array_map(static fn(array $r): array => [
            'keyword'  => $r['keyword'],
            'source'   => $r['source'],
            'paid'     => $r['paid'],
            'sessions' => (int) $r['sessions'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cart / checkout / purchase events enriched with source + landing page.
     * Each row is one event with its session attribution and first-pageview path.
     * Moved from SiteApiController so REST and MCP share one source.
     *
     * @return array<int,array<string,mixed>>
     */
    public function cartEvents(int $userId, string|array $range, int $limit = 500, ?string $siteId = null): array
    {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$twPv, $tbPv] = $this->timeWhere($window, 'timestamp');
        [$twEv, $tbEv] = $this->timeWhere($window, 'e.timestamp');

        $stmt = $this->db->prepare(
            "WITH first_pv AS (
                 SELECT DISTINCT ON (session_id) session_id, url_path
                   FROM statio.pageviews
                  WHERE site_id IN ({$placeholders})
                    AND {$twPv}
                  ORDER BY session_id, timestamp ASC
             )
             SELECT COALESCE(s.utm_term, '') AS keyword,
                    COALESCE(s.utm_source, 'direct') AS source,
                    COALESCE(s.ad_platform, '') AS paid,
                    COALESCE(s.referrer_domain, '') AS referrer,
                    fp.url_path AS landing,
                    e.event_type AS type,
                    e.event_value AS value,
                    e.timestamp AS ts
               FROM statio.events e
               JOIN statio.sessions v ON v.id = e.session_id
               JOIN statio.sessions s ON s.id = COALESCE(v.source_session_id, v.id)
          LEFT JOIN first_pv fp ON fp.session_id = e.session_id
              WHERE e.site_id IN ({$placeholders})
                AND {$twEv}
                AND e.duplicate_of IS NULL
                AND e.event_type IN ('add_to_cart','checkout_start','purchase')
           ORDER BY e.timestamp DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$siteIds, ...$tbPv, ...$siteIds, ...$tbEv]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Cart / checkout / purchase events aggregated by (source, keyword, referrer,
     * event_type). Backwards-compat wrapper over eventsByKeyword() with the
     * cart-event filter pre-applied. Response shape unchanged from pre-0.15.0.
     *
     * @return array<int,array{keyword:string,source:string,referrer:string,event_type:string,events:int,unique_sessions:int}>
     */
    public function cartEventsBreakdown(int $userId, string|array $range, int $limit = 200, ?string $siteId = null): array
    {
        $rows = $this->eventsByKeyword(
            $userId,
            $range,
            ['add_to_cart', 'checkout_start', 'purchase'],
            $limit,
            $siteId,
        );
        return array_map(static fn(array $r): array => [
            'keyword'         => $r['keyword'],
            'source'          => $r['source'],
            'referrer'        => $r['referrer'],
            'event_type'      => $r['event_type'],
            'events'          => $r['events'],
            'unique_sessions' => $r['unique_sessions'],
        ], $rows);
    }

    /**
     * Generic events × keyword breakdown. Generalizes cartEventsBreakdown() to
     * arbitrary event types -- lets callers answer "how many phone clicks /
     * outbound clicks / signups / purchases did keyword X drive" without
     * a separate aggregator per event family.
     *
     * Same row shape as cartEventsBreakdown plus `unique_visitors` (count of
     * distinct visitor_token, not just session_id -- needed for cross-session
     * attribution analysis).
     *
     * If $eventTypes is null or empty, all event types are included
     * (one row per (keyword, source, referrer, event_type) tuple).
     *
     * @param string[]|null $eventTypes
     * @return array<int,array{keyword:string,source:string,referrer:string,event_type:string,events:int,unique_sessions:int,unique_visitors:int}>
     */
    public function eventsByKeyword(
        int $userId,
        string|array $range,
        ?array $eventTypes = null,
        int $limit = 200,
        ?string $siteId = null,
    ): array {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'e.timestamp');

        $args = [...$tb, ...$siteIds];

        // Event-type whitelist: validate each entry against the same character
        // class the events table itself uses (varchar 64, alnum + underscore in
        // practice). Use placeholders rather than string-interpolation -- this
        // is user input from the MCP boundary.
        $typeClause = '';
        if ($eventTypes !== null && count($eventTypes) > 0) {
            $clean = [];
            foreach ($eventTypes as $t) {
                if (!is_string($t) || $t === '' || strlen($t) > 64 || !preg_match('/^[a-zA-Z0-9_]+$/', $t)) {
                    continue;
                }
                $clean[] = $t;
            }
            if (count($clean) === 0) return [];
            $typePh = implode(',', array_fill(0, count($clean), '?'));
            $typeClause = "AND e.event_type IN ({$typePh})";
            $args = [...$args, ...$clean];
        }

        $stmt = $this->db->prepare(
            "SELECT COALESCE(NULLIF(s.utm_term,        ''), '(none)')  AS keyword,
                    COALESCE(NULLIF(s.utm_source,      ''), 'direct')  AS source,
                    COALESCE(NULLIF(s.referrer_domain, ''), '')        AS referrer,
                    e.event_type                                       AS event_type,
                    COUNT(*)                                           AS events,
                    COUNT(DISTINCT e.session_id)                       AS unique_sessions,
                    COUNT(DISTINCT s.visitor_id)                       AS unique_visitors
               FROM statio.events e
               JOIN statio.sessions v ON v.id = e.session_id
               JOIN statio.sessions s ON s.id = COALESCE(v.source_session_id, v.id)
              WHERE {$tw}
                AND e.site_id IN ({$placeholders})
                AND e.duplicate_of IS NULL
                {$typeClause}
           GROUP BY 1, 2, 3, 4
           ORDER BY unique_visitors DESC, unique_sessions DESC, events DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute($args);
        return array_map(static fn(array $r): array => [
            'keyword'         => (string) $r['keyword'],
            'source'          => (string) $r['source'],
            'referrer'        => (string) $r['referrer'],
            'event_type'      => (string) $r['event_type'],
            'events'          => (int) $r['events'],
            'unique_sessions' => (int) $r['unique_sessions'],
            'unique_visitors' => (int) $r['unique_visitors'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Full event timeline of a single visitor on one site (cross-session).
     * Useful for "did this purchaser come from paid earlier?" -- caller passes
     * the visitor_token from get_orders / get_purchase_journey and gets every
     * event that visitor fired across all their sessions.
     *
     * ACL: events.site_id is filtered to the user's accessible sites, so a
     * caller can never read events from a tenant they don't own even if they
     * guess a visitor_token.
     *
     * @return array<int,array<string,mixed>>
     */
    public function visitorEvents(
        int $userId,
        string $siteId,
        string $visitorToken,
        string|array $range,
        int $limit = 500,
    ): array {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null) return [];
        [$tw, $tb] = $this->timeWhere($window, 'e.timestamp');

        $args = [$visitorToken, ...$tb, ...$siteIds];

        $stmt = $this->db->prepare(
            "SELECT e.timestamp, e.event_type, e.event_value, e.event_label,
                    e.event_category, e.metadata,
                    s.session_token,
                    s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term,
                    s.referrer_domain, s.landing_page,
                    s.ad_platform, s.ad_network
               FROM statio.events e
               JOIN statio.sessions s ON s.id = e.session_id
               JOIN statio.visitors v ON v.id = s.visitor_id
              WHERE v.visitor_token = ?
                AND {$tw}
                AND e.site_id IN ({$placeholders})
           ORDER BY e.timestamp ASC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * For a given checkout order, return the order metadata + the full event
     * timeline of the visitor who placed it. Pulls visitor_token from the
     * checkout_orders table (denormalized at write time by the /api/checkout
     * endpoint) then delegates to visitorEvents() for the timeline.
     *
     * Returns NULL if order_id isn't found within the user's accessible sites.
     *
     * @return array{order:array<string,mixed>,visitor_token:string,events:array<int,array<string,mixed>>}|null
     */
    public function purchaseJourney(int $userId, string $siteId, string $orderId): ?array
    {
        $accessibleSiteIds = $this->sites->idsForUser($userId, $this->superAdmin);
        if (empty($accessibleSiteIds) || !in_array($siteId, $accessibleSiteIds, true)) {
            return null;
        }

        $stmt = $this->db->prepare(
            "SELECT site_id, order_id, event_type, event_id, value_cents,
                    currency, items, visitor_token, created_at
               FROM statio.checkout_orders
              WHERE site_id = ?
                AND order_id = ?
           ORDER BY created_at DESC
              LIMIT 5"
        );
        $stmt->execute([$siteId, $orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) return null;

        // Pick the canonical purchase row if present (most informative for the
        // caller), else fall back to the most recent event for that order.
        $primary = null;
        foreach ($rows as $r) {
            if (($r['event_type'] ?? '') === 'purchase') { $primary = $r; break; }
        }
        $primary ??= $rows[0];

        $visitorToken = (string) ($primary['visitor_token'] ?? '');
        $events       = $visitorToken === ''
            ? []
            : $this->visitorEvents($userId, $siteId, $visitorToken, 'all', 500);

        return [
            'order' => [
                'site_id'       => (string) $primary['site_id'],
                'order_id'      => (string) $primary['order_id'],
                'event_type'    => (string) $primary['event_type'],
                'value_cents'   => isset($primary['value_cents']) ? (int) $primary['value_cents'] : null,
                'currency'      => $primary['currency'] !== null ? (string) $primary['currency'] : null,
                'items'         => isset($primary['items']) ? (int) $primary['items'] : null,
                'created_at'    => (string) $primary['created_at'],
                'all_events'    => array_map(static fn(array $r): array => [
                    'event_type' => (string) $r['event_type'],
                    'event_id'   => (int) $r['event_id'],
                    'created_at' => (string) $r['created_at'],
                ], $rows),
            ],
            'visitor_token' => $visitorToken,
            'events'        => $events,
        ];
    }

    /**
     * Aggregate conversion events grouped by utm_term (keyword).
     * "Conversion" = any event whose type is in $conversionTypes (default: ecommerce terminal).
     *
     * @param string[] $conversionTypes
     * @return array<int,array{keyword:string,source:string,conversions:int,revenue:?float}>
     */
    public function conversionsByKeyword(
        int $userId,
        string|array $range,
        array $conversionTypes = ['purchase'],
        int $limit = 50,
        ?string $siteId = null
    ): array {
        [$siteIds, $placeholders, $window] = $this->scopeWindow($userId, $range, $siteId);
        if ($siteIds === null || empty($conversionTypes)) return [];
        [$tw, $tb] = $this->timeWhere($window, 'e.timestamp');

        $convPlaceholders = implode(',', array_fill(0, count($conversionTypes), '?'));

        $stmt = $this->db->prepare(
            "SELECT COALESCE(NULLIF(s.utm_term, ''), '(none)') AS keyword,
                    COALESCE(NULLIF(s.utm_source, ''), 'direct') AS source,
                    COUNT(DISTINCT e.id) AS conversions,
                    SUM(e.event_value) AS revenue
               FROM statio.events e
               JOIN statio.sessions v ON v.id = e.session_id
               JOIN statio.sessions s ON s.id = COALESCE(v.source_session_id, v.id)
              WHERE {$tw}
                AND e.site_id IN ({$placeholders})
                AND e.duplicate_of IS NULL
                AND e.event_type IN ({$convPlaceholders})
           GROUP BY 1, 2
           ORDER BY conversions DESC
              LIMIT " . self::clampLimit($limit) . ""
        );
        $stmt->execute([...$tb, ...$siteIds, ...$conversionTypes]);
        return array_map(static fn(array $r): array => [
            'keyword'     => (string) $r['keyword'],
            'source'      => (string) $r['source'],
            'conversions' => (int) $r['conversions'],
            'revenue'     => $r['revenue'] !== null ? (float) $r['revenue'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int,array<string,mixed>> */
    /**
     * Returns [siteIds, placeholders, interval] or [null, null, null] if the
     * user has no accessible sites. The interval string is a trusted literal
     * from self::RANGES, safe to inline into SQL.
     *
     * When $filterSiteId is provided, the result is narrowed to that single
     * site, but ONLY if the user has access to it -- otherwise returns all
     * user sites (the UI should fall back to "all" for bad ids).
     *
     * @return array{0:?array<string>, 1:?string, 2:?string}
     */
    private function scope(int $userId, string $range, ?string $filterSiteId = null): array
    {
        $siteIds = $this->sites->idsForUser($userId, $this->superAdmin);
        if (empty($siteIds)) return [null, null, null];
        if ($filterSiteId !== null && in_array($filterSiteId, $siteIds, true)) {
            $siteIds = [$filterSiteId];
        }
        $interval = self::RANGES[$range] ?? self::RANGES['24h'];
        // Even though $interval is already the
        // result of a key lookup against a class constant map, reject
        // anything that isn't one of the exact hardcoded literals. This
        // means a future bug (e.g., RANGES becomes dynamic, or a subclass
        // overrides it) cannot reach raw SQL interpolation. The assertion
        // fails fast with a clear server error rather than generating an
        // injectable query.
        if (!in_array($interval, self::RANGES, true)) {
            throw new \UnexpectedValueException('scope: interval not whitelisted');
        }
        // Secondary regex check: accepted formats are "<int> hours", "<int>
        // days", "<int> years" and nothing else. Belt-and-braces; if the
        // above changes in a future refactor this still fails closed.
        if (!preg_match('/^\d+ (hours|days|years)$/', $interval)) {
            throw new \UnexpectedValueException('scope: interval format invalid');
        }
        $placeholders = implode(',', array_fill(0, count($siteIds), '?'));
        return [$siteIds, $placeholders, $interval];
    }

    /**
     * Newer scope helper that supports both preset ranges ("7d") and explicit
     * date windows ({from, to} as YYYY-MM-DD). Returns the same first two
     * elements as scope() plus an opaque "window" descriptor consumed by
     * timeWhere() to produce the right SQL fragment + binds.
     *
     * @param string|array{from:string,to:string} $range
     * @return array{0:?array<string>, 1:?string, 2:?array{0:string,1:string,2?:string}}
     */
    private function scopeWindow(int $userId, string|array $range, ?string $filterSiteId = null): array
    {
        $siteIds = $this->sites->idsForUser($userId, $this->superAdmin);
        if (empty($siteIds)) return [null, null, null];
        if ($filterSiteId !== null && in_array($filterSiteId, $siteIds, true)) {
            $siteIds = [$filterSiteId];
        }
        $placeholders = implode(',', array_fill(0, count($siteIds), '?'));

        if (is_array($range)) {
            // Validated already by validateRange() in callers, but defend in
            // depth -- this method is private but the input flows from HTTP.
            $from = $range['from'] ?? null;
            $to   = $range['to']   ?? null;
            if (!self::isYmd($from) || !self::isYmd($to) || $from > $to) {
                throw new \UnexpectedValueException('scopeWindow: invalid {from,to} pair');
            }
            $fromTs = $from . ' 00:00:00';
            // `to` is inclusive on date level: bump to next-day 00:00 and use `<` in SQL.
            $toTs = (new \DateTimeImmutable($to . ' 00:00:00', new \DateTimeZone('UTC')))
                      ->modify('+1 day')
                      ->format('Y-m-d H:i:s');
            $window = ['between', $fromTs, $toTs];
        } else {
            if (!isset(self::RANGES[$range])) {
                throw new \UnexpectedValueException("scopeWindow: unknown preset '{$range}'");
            }
            $interval = self::RANGES[$range];
            // Same belt-and-braces format check as scope() -- a future RANGES
            // mutation cannot reach raw SQL interpolation.
            if (!preg_match('/^\d+ (hours|days|years)$/', $interval)) {
                throw new \UnexpectedValueException('scopeWindow: interval format invalid');
            }
            $window = ['interval', $interval];
        }

        return [$siteIds, $placeholders, $window];
    }

    /**
     * Translate a window descriptor into a SQL fragment + binds for one column.
     * Two shapes:
     *   ['interval', '7 days']          -> "{$col} > NOW() - INTERVAL '7 days'", []
     *   ['between', $fromTs, $toTs]     -> "{$col} >= ? AND {$col} < ?", [$from, $to]
     *
     * @param array{0:string,1:string,2?:string} $window
     * @return array{0:string, 1:array<int,string>}
     */
    private function timeWhere(array $window, string $col): array
    {
        if ($window[0] === 'interval') {
            return ["{$col} > NOW() - INTERVAL '{$window[1]}'", []];
        }
        return ["{$col} >= ? AND {$col} < ?", [$window[1], $window[2]]];
    }
}
