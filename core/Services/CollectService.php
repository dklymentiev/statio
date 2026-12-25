<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Domain\BotScorer;
use Statio\Domain\IpMasker;
use Statio\Domain\MetadataSanitizer;
use Statio\Domain\RefererExtractor;
use Statio\Domain\UtmParser;
use Statio\Domain\VisitContext;
use Statio\Storage\AuditRepository;
use Statio\Storage\BehaviorRepository;
use Statio\Storage\EventRepository;
use Statio\Storage\IngestCounters;
use Statio\Storage\PageviewRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SessionRepository;
use Statio\Storage\SiteRepository;
use Statio\Storage\VisitorRepository;
use Statio\Support\Logger;

/**
 * Orchestrates a single /api/collect (pageview) or /api/event call.
 * Pure business-flow code; HTTP parsing lives in CollectController.
 */
final class CollectService
{
    /** What a behaviour beacon may carry, with the most a column or good sense allows. */
    private const BEHAVIOR_LIMITS = [
        'scroll_depth' => 100, 'mouse_straight_line_ratio' => 100,
        'scroll_direction_changes' => 2147483647, 'mouse_distance_px' => 2147483647, 'mouse_direction_changes' => 2147483647,
        'clicks' => 2147483647, 'keystrokes' => 2147483647, 'touches' => 2147483647, 'synthetic_events' => 2147483647,
        'time_to_first_move_ms' => 2147483647, 'time_to_first_click_ms' => 2147483647, 'time_to_first_scroll_ms' => 2147483647,
        'time_on_page_ms' => 2147483647, 'active_ms' => 2147483647, 'load_ms' => 2147483647,
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly SiteRepository $sites,
        private readonly VisitorRepository $visitors,
        private readonly SessionRepository $sessions,
        private readonly PageviewRepository $pageviews,
        private readonly EventRepository $events,
        private readonly BehaviorRepository $behavior,
        private readonly RateLimitRepository $rateLimits,
        private readonly IngestCounters $ingestCounters,
        private readonly AuditRepository $audit,
        private readonly BotScorer $botScorer,
        private readonly IpMasker $ipMasker,
        private readonly UtmParser $utmParser,
        private readonly RefererExtractor $refererExtractor,
        private readonly MetadataSanitizer $metadataSanitizer,
        private readonly Logger $logger,
        private readonly int $botThreshold,
        private readonly bool $privacyTruncateIp,
    ) {
    }

    /**
     * Record a pageview. Returns result array with ids (or error).
     *
     * @param array<string,mixed> $payload  Client payload from pixel.js.
     * @return array{ok:bool, visitor_id?:int, session_id?:int, pageview_id?:int, error?:string}
     */
    public function recordPageview(array $payload, string $ip, ?string $userAgent): array
    {
        $guid = (string) ($payload['site_guid'] ?? '');
        if ($guid === '') {
            return ['ok' => false, 'error' => 'missing site_guid'];
        }

        $siteId = $this->sites->findIdByGuid($guid);
        if ($siteId === null) {
            return ['ok' => false, 'error' => 'unknown site'];
        }

        $visitorToken = (string) ($payload['visitor_token'] ?? '');
        $sessionToken = (string) ($payload['session_token'] ?? '');
        if ($visitorToken === '' || $sessionToken === '') {
            return ['ok' => false, 'error' => 'missing tokens'];
        }

        $ipBucket = $this->privacyTruncateIp ? $this->ipMasker->maskIp($ip) : $ip;
        $rate = $this->rateLimits->increment($ipBucket ?? '0.0.0.0');

        // Hard block: if rate exceeds threshold, drop the request before any DB write.
        if ($rate >= $this->botScorer->getRateBlock()) {
            return ['ok' => false, 'error' => 'rate_limited', 'http_status' => 429];
        }

        $botSignals = (array) ($payload['bot_signals'] ?? []);
        $score = $this->botScorer->score(
            $userAgent,
            $botSignals,
            $rate,
            [
                'screen_width'  => $payload['screen_width']  ?? null,
                'screen_height' => $payload['screen_height'] ?? null,
            ]
        );

        $url = self::text($payload['url'] ?? null, 2048) ?? '';
        $referrer = self::text($payload['referrer'] ?? null, 2048);
        $utm = $this->utmParser->parse($url);

        $this->db->beginTransaction();
        try {
            $visitorId = $this->visitors->upsert($siteId, $visitorToken);

            $sessionId = $this->sessions->upsert([
                'session_token'   => $sessionToken,
                'visitor_id'      => $visitorId,
                'site_id'         => $siteId,
                'landing_page'    => $url,
                'referrer'        => $referrer,
                'referrer_domain' => $this->refererExtractor->extractDomain($referrer),
                'utm_source'      => $utm['source'],
                'utm_medium'      => $utm['medium'],
                'utm_campaign'    => $utm['campaign'],
                'utm_term'        => $utm['term'],
                'utm_content'     => $utm['content'],
                'ad_platform'     => $utm['ad_platform']  ?? null,
                'ad_network'      => $utm['ad_network']   ?? null,
                'ad_placement'    => $utm['ad_placement'] ?? null,
                'click_id'        => $utm['click_id']      ?? null,
                'click_id_type'   => $utm['click_id_type'] ?? null,
                'ad_matchtype'    => $utm['ad_matchtype']  ?? null,
                'ad_device'       => $utm['ad_device']     ?? null,
                'ad_creative'     => $utm['ad_creative']   ?? null,
                'ip_truncated'    => $ipBucket,
                'user_agent'      => $userAgent,
                'bot_score'       => $score->score,
                'is_bot'          => $score->isBot($this->botThreshold),
                'bot_signals'     => $score->signals,
            ] + VisitContext::fromPayload($payload));

            $pageviewId = $this->pageviews->create([
                'session_id' => $sessionId,
                'site_id'    => $siteId,
                'url'        => $url,
                'url_path'   => self::path($payload['path'] ?? null),
                'url_query'  => self::text($payload['query'] ?? null, 2048),
                'title'      => self::text($payload['title'] ?? null, 512),
            ]);

            $this->visitors->incrementPageview($visitorId);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->logger->error('collect.pageview failed', [
                'site_id' => $siteId,
                'error'   => $e->getMessage(),
            ]);
            return ['ok' => false, 'error' => 'server error'];
        }

        return [
            'ok'          => true,
            'visitor_id'  => $visitorId,
            'session_id'  => $sessionId,
            'pageview_id' => $pageviewId,
        ];
    }

    /** Anybody may send here, so a text has a length, and what is not a text is none. */
    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, $max) : null;
    }

    /** Always begins with "/": the reports put it after the domain, where "@evil.example" would be another site. */
    public static function path(mixed $value): ?string
    {
        $path = self::text($value, 512);
        return $path === null || $path === '' || $path[0] === '/' ? $path : mb_substr('/' . $path, 0, 512);
    }

    /**
     * Record an arbitrary custom event. Requires an existing session (visitor has
     * loaded at least one pageview first). Pageview id may be omitted.
     */
    public function recordEvent(array $payload, string $ip, ?string $userAgent): array
    {
        $guid = (string) ($payload['site_guid'] ?? '');
        $site = $guid === '' ? null : $this->sites->findByGuid($guid);
        if ($site === null) {
            return ['ok' => false, 'error' => 'unknown site'];
        }
        $siteId = (string) $site['id'];

        $sessionToken = (string) ($payload['session_token'] ?? '');
        if ($sessionToken === '') {
            return ['ok' => false, 'error' => 'missing session_token'];
        }

        // Layer 1: per-IP rate-limit (handles single-source flood).
        // Auto-recovery is structural -- minute_key resets every minute.
        $ipBucket = $this->privacyTruncateIp ? ($this->ipMasker->maskIp($ip) ?? '0.0.0.0') : $ip;
        $rate = $this->rateLimits->increment($ipBucket);
        if ($rate >= $this->botScorer->getRateBlock()) {
            $this->audit->logRefusal(
                'pixel.rate_limited', $siteId,
                ['endpoint' => 'event', 'requests' => $rate, 'ip_bucket' => $ipBucket],
                $ipBucket,
            );
            return ['ok' => false, 'error' => 'rate_limited', 'http_status' => 429];
        }

        // Layer 2: per-site daily cap (handles distributed flood).
        // Counted apart from orders and signed server events: anybody may send here.
        $peek = $this->ingestCounters->peek($siteId, IngestCounters::PIXEL);
        $cap  = (int) ($site['daily_event_cap'] ?? 10000);
        if ($peek['events_today'] >= $cap) {
            $this->audit->logRefusal(
                'pixel.cap_exceeded', $siteId,
                ['endpoint' => 'event', 'events_today' => $peek['events_today'], 'cap' => $cap, 'ip_bucket' => $ipBucket],
                $ipBucket,
            );
            return ['ok' => false, 'error' => 'site_quota_exceeded', 'http_status' => 429];
        }

        // Look up session by (site_id, token)
        $stmt = $this->db->prepare(
            'SELECT id FROM statio.sessions WHERE site_id = :s AND session_token = :t'
        );
        $stmt->execute(['s' => $siteId, 't' => $sessionToken]);
        $sessionId = $stmt->fetchColumn();
        if (!$sessionId) {
            return ['ok' => false, 'error' => 'unknown session'];
        }

        $type = (string) ($payload['event_type'] ?? '');
        if ($type === '') {
            return ['ok' => false, 'error' => 'missing event_type'];
        }

        $metadata = $payload['metadata'] ?? null;
        if ($metadata !== null && !is_array($metadata)) {
            $metadata = null;
        }

        // Strip PII keys, truncate oversized strings, cap depth/keys before
        // anything reaches the JSONB column. Anonymous pixel path -> log
        // warnings, never reject (would silently break customer sites).
        if (is_array($metadata)) {
            $result   = $this->metadataSanitizer->sanitize($metadata);
            $metadata = $result['cleaned'];
            if ($result['warnings'] !== []) {
                $this->logger->warn('collect.metadata.sanitized', [
                    'site_id'    => $siteId,
                    'event_type' => $type,
                    'warnings'   => $result['warnings'],
                ]);
            }
        }

        // First-class columns for fast filtering/aggregation. If present in
        // metadata, they get promoted to their own column; they stay in
        // metadata too for backward compat / full context.
        $value    = is_array($metadata) && isset($metadata['value'])    && is_numeric($metadata['value']) ? (float) $metadata['value']    : null;
        $category = is_array($metadata) && isset($metadata['category']) && is_string($metadata['category']) ? mb_substr($metadata['category'], 0, 64)  : null;
        $action   = is_array($metadata) && isset($metadata['action'])   && is_string($metadata['action'])   ? mb_substr($metadata['action'],   0, 128) : null;
        $label    = is_array($metadata) && isset($metadata['label'])    && is_string($metadata['label'])    ? mb_substr($metadata['label'],    0, 255) : null;

        // Money of an unsigned purchase has the same limits as in CheckoutService. Refunds come signed.
        $cents = 0;
        if ($type === 'purchase' && $value !== null) {
            $hourlyCap = (int) ($site['hourly_revenue_cap_cents'] ?? 1000000);
            $refused = match (true) {
                $value < 0 || $value * 100 > CheckoutService::singleOrderCeiling($hourlyCap) => 'value out of range',
                $peek['revenue_this_hour_cents'] + (int) round($value * 100) > $hourlyCap => 'hourly_revenue_cap',
                default => null,
            };
            if ($refused !== null) {
                $this->audit->log(null, 'pixel.purchase_refused', 'site', $siteId, ['reason' => $refused, 'value' => (string) $value, 'ip_bucket' => $ipBucket], $ipBucket);
                return ['ok' => false, 'error' => $refused, 'http_status' => $refused === 'hourly_revenue_cap' ? 429 : 400];
            }
            $cents = (int) round($value * 100);
        }

        try {
            $eventId = $this->events->create([
                'session_id'     => (int) $sessionId,
                'site_id'        => $siteId,
                'event_type'     => mb_substr($type, 0, 64),
                'event_category' => $category,
                'event_action'   => $action,
                'event_label'    => $label,
                'event_value'    => $value,
                'metadata'       => $metadata,
            ]);
            // Bump counter so this event counts toward the per-site daily cap.
            $this->ingestCounters->bump($siteId, $cents, IngestCounters::PIXEL);
        } catch (\Throwable $e) {
            $this->logger->error('collect.event failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'server error'];
        }

        return ['ok' => true, 'event_id' => $eventId];
    }

    /**
     * Record aggregate behavior signals for a session.
     * Called each time the person leaves the tab. No raw coordinates stored.
     */
    public function recordBehavior(array $payload, string $ip, ?string $userAgent): array
    {
        $guid = (string) ($payload['site_guid'] ?? '');
        $siteId = $guid === '' ? null : $this->sites->findIdByGuid($guid);
        if ($siteId === null) {
            return ['ok' => false, 'error' => 'unknown site'];
        }

        $sessionToken = (string) ($payload['session_token'] ?? '');
        if ($sessionToken === '') {
            return ['ok' => false, 'error' => 'missing session_token'];
        }

        // Per-IP rate-limit. Behavior writes are structured (numeric only) and
        // bounded in size, so per-site daily cap is unnecessary -- per-IP
        // throttle alone bounds blast radius to ~7200 rows/hour/IP at the
        // 120/min default. Auto-recovers next minute.
        $ipBucket = $this->privacyTruncateIp ? ($this->ipMasker->maskIp($ip) ?? '0.0.0.0') : $ip;
        $rate = $this->rateLimits->increment($ipBucket);
        if ($rate >= $this->botScorer->getRateBlock()) {
            $this->audit->logRefusal(
                'pixel.rate_limited', $siteId,
                ['endpoint' => 'behavior', 'requests' => $rate, 'ip_bucket' => $ipBucket],
                $ipBucket,
            );
            return ['ok' => false, 'error' => 'rate_limited', 'http_status' => 429];
        }

        $stmt = $this->db->prepare(
            'SELECT id FROM statio.sessions WHERE site_id = :s AND session_token = :t'
        );
        $stmt->execute(['s' => $siteId, 't' => $sessionToken]);
        $sessionId = $stmt->fetchColumn();
        if (!$sessionId) {
            return ['ok' => false, 'error' => 'unknown session'];
        }

        // Which page these signals belong to. The beacon fires on unload and
        // carries no path, so the page is the session's latest pageview at or
        // before now -- the same attribution the dashboard uses for events.
        // Resolved server-side on purpose: the pixel would otherwise have to
        // carry the id, forcing a rebuild + cache bust on every embedding site.
        // Null is acceptable (older rows have it too); readers fall back to the
        // session lookup.
        $pv = $this->db->prepare(
            'SELECT id FROM statio.pageviews
              WHERE session_id = :s
           ORDER BY timestamp DESC
              LIMIT 1'
        );
        $pv->execute(['s' => (int) $sessionId]);
        $pageviewId = $pv->fetchColumn();

        try {
            $numbers = [];
            foreach (self::BEHAVIOR_LIMITS as $key => $most) {
                $value = $payload[$key] ?? null;
                $numbers[$key] = is_numeric($value) ? (int) max(0, min($most, $value)) : null;
            }
            $this->behavior->save([
                'session_id'  => (int) $sessionId,
                'pageview_id' => $pageviewId ? (int) $pageviewId : null,
                'site_id'     => $siteId,
                'page_key'    => is_string($payload['page_key'] ?? null) && preg_match('/^[\w-]{1,64}$/', $payload['page_key']) ? $payload['page_key'] : null,
            ] + $numbers);
        } catch (\Throwable $e) {
            $this->logger->error('collect.behavior failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'server error'];
        }

        return ['ok' => true];
    }
}
