<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Domain\IpMasker;
use Statio\Storage\AuditRepository;
use Statio\Storage\IngestCounters;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * POST /api/checkout -- browser-public collector for purchase / checkout_start
 * events from JS sandboxes that cannot run pixel.js (Shopify Custom Pixel,
 * payment-page widgets etc.).
 *
 * Trust model: site_guid only -- same as /api/collect / /api/event. The JS
 * sandbox cannot hold an HMAC secret, so authentication is reduced to "knows
 * a public site identifier". Blast radius is bounded by five independent
 * rate-limit layers (see migration 013 for the full list).
 *
 * Diff from IngestService (server-to-server /api/ingest/server):
 *   - no HMAC          (browser context)
 *   - no replay cache  (browser may legitimately retry on flaky network --
 *                       per-(site,order_id) idempotency catches dupes)
 *   - smaller body cap (checkout payload is tiny)
 *   - synthetic visitor + session if no client-supplied visitor_token (the
 *                       browser sandbox cannot read storefront localStorage)
 *
 * Diff from CollectService::recordEvent:
 *   - does NOT require an existing browser session (the whole point)
 *   - whitelisted event_type (purchase | checkout_start)
 *   - per-(site,order_id) idempotency
 *   - per-request value ceiling (single-order anomaly cap)
 */
final class CheckoutService
{
    public const MAX_BODY_BYTES         = 4096;
    public const MAX_ORDER_ID_LENGTH    = 128;
    public const MAX_VISITOR_TOKEN_LEN  = 64;
    public const MAX_CURRENCY_LENGTH    = 3;
    public const MAX_ITEMS              = 1000;
    public const MAX_VALUE              = 999999.99;
    public const SESSION_TTL_SECONDS    = 3600;
    /** Single order can spend at most this fraction of the hourly revenue cap. */
    public const SINGLE_ORDER_CAP_FRACTION = 5;

    /** event_type whitelist. Only these are accepted by /api/checkout. */
    private const ALLOWED_EVENT_TYPES = ['purchase', 'checkout_start'];

    /** ISO-4217 letter-only currency codes we accept without further checks. */
    private const CURRENCY_RE = '/^[A-Z]{3}$/';

    public function __construct(
        private readonly PDO $db,
        private readonly SiteRepository $sites,
        private readonly RateLimitRepository $rateLimits,
        private readonly IngestCounters $counters,
        private readonly AuditRepository $audit,
        private readonly IpMasker $ipMasker,
        private readonly Logger $logger,
        private readonly int $rateBlock,
        private readonly bool $privacyTruncateIp,
    ) {
    }

    /** The most one unsigned order may be worth, in cents: a fifth of what the site takes in an hour. */
    public static function singleOrderCeiling(int $hourlyCap): int
    {
        return max(10000, intdiv($hourlyCap, self::SINGLE_ORDER_CAP_FRACTION));
    }

    /**
     * Handle a single POST /api/checkout request.
     *
     * @return array{status:int, body:array<string,mixed>}
     */
    public function handle(string $rawBody, ?string $clientIp, ?string $userAgent): array
    {
        // ---- 1. Body size cap ------------------------------------------------
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->reject(413, 'payload too large');
        }

        // ---- 2. JSON parse ---------------------------------------------------
        try {
            $payload = json_decode($rawBody, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->reject(400, 'bad json');
        }
        if (!is_array($payload)) {
            return $this->reject(400, 'payload must be object');
        }

        // ---- 3. site_guid string check (no DB) ------------------------------
        $siteGuid = (string) ($payload['site_guid'] ?? '');
        if ($siteGuid === '' || strlen($siteGuid) > 64) {
            return $this->reject(400, 'missing site_guid');
        }

        // ---- 4. event_type whitelist (no DB) --------------------------------
        $eventType = (string) ($payload['event_type'] ?? '');
        if (!in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
            return $this->reject(400, 'invalid event_type');
        }

        // ---- 5. Field validation (no DB) ------------------------------------
        // All cheap input checks happen before any DB query so malformed
        // payloads cost nothing and can be tested without DB fixtures.
        $orderId = isset($payload['order_id']) ? (string) $payload['order_id'] : '';
        // purchase requires order_id; checkout_start can omit it (no order yet).
        if ($eventType === 'purchase' && $orderId === '') {
            return $this->reject(400, 'missing order_id');
        }
        if ($orderId !== '' && !preg_match('/^[A-Za-z0-9_\-:.]{1,128}$/', $orderId)) {
            return $this->reject(400, 'invalid order_id');
        }

        $valueRaw = $payload['value'] ?? null;
        if ($valueRaw !== null && !is_numeric($valueRaw)) {
            return $this->reject(400, 'invalid value');
        }
        $value = $valueRaw === null ? 0.0 : (float) $valueRaw;
        if ($value < 0 || $value > self::MAX_VALUE) {
            return $this->reject(400, 'value out of range');
        }
        $valueCents = (int) round($value * 100);

        $currency = isset($payload['currency']) ? strtoupper((string) $payload['currency']) : '';
        if ($currency !== '' && !preg_match(self::CURRENCY_RE, $currency)) {
            return $this->reject(400, 'invalid currency');
        }

        $items = 0;
        if (isset($payload['items'])) {
            if (!is_int($payload['items']) && !ctype_digit((string) $payload['items'])) {
                return $this->reject(400, 'invalid items');
            }
            $items = (int) $payload['items'];
            if ($items < 0 || $items > self::MAX_ITEMS) {
                return $this->reject(400, 'items out of range');
            }
        }

        $visitorToken = isset($payload['visitor_token']) ? (string) $payload['visitor_token'] : '';
        if ($visitorToken !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $visitorToken)) {
            return $this->reject(400, 'invalid visitor_token');
        }

        // ---- 6. Site lookup (DB) --------------------------------------------
        $site = $this->sites->findByGuid($siteGuid);
        if ($site === null) {
            // Same opaque error for unknown site as for malformed -- don't
            // help an attacker enumerate valid guids.
            return $this->reject(400, 'invalid');
        }
        $siteId = (string) $site['id'];

        // ---- 7. Per-IP rate limit (Layer 1, DB) -----------------------------
        // Increment first, then check. Identical pattern to recordEvent so a
        // mixed-source flood (pixel.js + checkout) shares the same bucket.
        $ipBucket = $this->privacyTruncateIp
            ? ($this->ipMasker->maskIp((string) $clientIp) ?? '0.0.0.0')
            : (string) $clientIp;
        $rate = $this->rateLimits->increment($ipBucket);
        if ($rate >= $this->rateBlock) {
            $this->audit->logRefusal(
                'checkout.rate_limited', $siteId,
                ['requests' => $rate, 'ip_bucket' => $ipBucket],
                $ipBucket,
            );
            return $this->reject(429, 'rate_limited');
        }

        // ---- 8. Per-site daily event cap (Layer 2) --------------------------
        // Orders and started checkouts are counted apart: a flood of the second does not stop the first.
        $lane = $eventType . ':';
        $peek = $this->counters->peek($siteId, $lane);
        $cap  = (int) ($site['daily_event_cap'] ?? 10000);
        if ($peek['events_today'] >= $cap) {
            $this->audit->logRefusal(
                'checkout.cap_exceeded', $siteId,
                ['kind' => 'daily_event_cap', 'events_today' => $peek['events_today'], 'cap' => $cap, 'ip_bucket' => $ipBucket],
                $ipBucket,
            );
            return $this->reject(429, 'site_quota_exceeded');
        }

        // ---- 9. Per-site hourly revenue cap (Layer 3) -----------------------
        $hourlyCap = (int) ($site['hourly_revenue_cap_cents'] ?? 1000000);
        if (($peek['revenue_this_hour_cents'] + $valueCents) > $hourlyCap) {
            $this->audit->logRefusal(
                'checkout.cap_exceeded', $siteId,
                [
                    'kind' => 'hourly_revenue_cap',
                    'revenue_this_hour_cents' => $peek['revenue_this_hour_cents'],
                    'incoming_cents' => $valueCents,
                    'cap' => $hourlyCap,
                    'ip_bucket' => $ipBucket,
                ],
                $ipBucket,
            );
            return $this->reject(429, 'hourly_revenue_cap');
        }

        // One network may use two fifths of the hour: alone it cannot fill it and so stop the orders of others.
        // The key is short because the column is.
        $network = 'n' . substr(md5($ipBucket), 0, 12) . ':';
        if ($valueCents > 0 && $this->counters->peek($siteId, $network)['revenue_this_hour_cents'] + $valueCents > intdiv($hourlyCap * 2, 5)) {
            $this->audit->logRefusal('checkout.network_share', $siteId, ['order_id' => $orderId, 'value_cents' => $valueCents, 'ip_bucket' => $ipBucket], $ipBucket);
            return $this->reject(429, 'hourly_revenue_cap');
        }

        // ---- 10. Per-request value ceiling (Layer 4) ------------------------
        // A single fake purchase shouldn't exhaust a meaningful slice of the
        // hourly cap. Default fraction = 1/5; tuneable via constant.
        $singleOrderCeiling = self::singleOrderCeiling($hourlyCap);
        if ($valueCents > $singleOrderCeiling) {
            $this->audit->logRefusal(
                'checkout.value_ceiling', $siteId,
                [
                    'order_id' => $orderId,
                    'value_cents' => $valueCents,
                    'ceiling_cents' => $singleOrderCeiling,
                    'ip_bucket' => $ipBucket,
                ],
                $ipBucket,
            );
            return $this->reject(400, 'value exceeds single-order ceiling');
        }

        // ---- 11. Resolve visitor + session ----------------------------------
        // If client supplied visitor_token (e.g. via Shopify cart attribute
        // bridged from storefront), look it up; if it matches a real visitor
        // for this site, link to it. Otherwise mint a synthetic visitor based
        // on truncated IP + UA hash (same shape as t.php noscript fallback).
        $ua = $userAgent !== null ? mb_substr($userAgent, 0, 512) : '';
        $resolvedVisitor = $this->resolveVisitor($siteId, $visitorToken, $ipBucket, $ua);
        $sessionId = $this->upsertSession($siteId, $resolvedVisitor['id'], $resolvedVisitor['token'], $ipBucket, $ua);

        // ---- 12. Idempotency + write event (atomic, Layer 5) ---------------
        // Order matters: insert into checkout_orders FIRST (PK conflict on
        // duplicate). Only on success do we write the event row + bump
        // counters. This guarantees no orphan events on retry.
        $eventId = null;
        $idempotent = false;
        $firstCents = $valueCents;

        $this->db->beginTransaction();
        try {
            // Use a sentinel order_id for events that don't carry one yet
            // (checkout_start without order). We still want one row per
            // (site, sentinel, event_type, visitor_token) so a single visitor
            // can't spam the counter.
            $dedupOrderId = $orderId !== '' ? $orderId : ('csv:' . substr($resolvedVisitor['token'], 0, 32));

            $insOrder = $this->db->prepare(
                'INSERT INTO statio.checkout_orders
                    (site_id, order_id, event_type, event_id, value_cents, currency, items, visitor_token)
                 VALUES (:s, :o, :t, 0, :vc, :c, :it, :vt)
                 ON CONFLICT (site_id, order_id, event_type) DO NOTHING
                 RETURNING site_id'
            );
            $insOrder->execute([
                's'  => $siteId,
                'o'  => $dedupOrderId,
                't'  => $eventType,
                'vc' => $valueCents > 0 ? $valueCents : null,
                'c'  => $currency !== '' ? $currency : null,
                'it' => $items > 0 ? $items : null,
                'vt' => $resolvedVisitor['token'],
            ]);
            $insertedRow = $insOrder->fetchColumn();

            if ($insertedRow === false) {
                // Duplicate -- idempotent retry. Don't write a second event.
                $idempotent = true;
                $first = $this->db->prepare('SELECT coalesce(value_cents, 0) FROM statio.checkout_orders WHERE site_id = :s AND order_id = :o AND event_type = :t');
                $first->execute(['s' => $siteId, 'o' => $dedupOrderId, 't' => $eventType]);
                $firstCents = (int) $first->fetchColumn();
                $this->db->commit();
            } else {
                // Write event row.
                $metadata = [
                    'source'   => 'checkout-pixel',
                    'order_id' => $orderId !== '' ? $orderId : null,
                    'currency' => $currency !== '' ? $currency : null,
                    'items'    => $items > 0 ? $items : null,
                ];
                $insEvent = $this->db->prepare(
                    'INSERT INTO statio.events (session_id, site_id, event_type, event_value, metadata, timestamp)
                     VALUES (:sid, :site, :type, :val, :meta, NOW())
                     RETURNING id'
                );
                $insEvent->execute([
                    'sid'  => $sessionId,
                    'site' => $siteId,
                    'type' => $eventType,
                    'val'  => $value > 0 ? $value : null,
                    'meta' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
                $eventId = (int) $insEvent->fetchColumn();

                // Update checkout_orders.event_id with the freshly-minted id.
                $upd = $this->db->prepare(
                    'UPDATE statio.checkout_orders
                        SET event_id = :eid
                      WHERE site_id = :s AND order_id = :o AND event_type = :t'
                );
                $upd->execute(['eid' => $eventId, 's' => $siteId, 'o' => $dedupOrderId, 't' => $eventType]);

                $this->db->commit();
            }
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->logger->error('checkout.write_failed', [
                'site_id'  => $siteId,
                'error'    => $e->getMessage(),
                'order_id' => $orderId,
            ]);
            return $this->reject(500, 'internal');
        }

        if (!$idempotent) {
            // Bump counters AFTER the write commits, same pattern as IngestService.
            $bumped = $this->counters->bump($siteId, $valueCents, $lane);
            if ($valueCents > 0) $this->counters->bump($siteId, $valueCents, $network);
        } else {
            $bumped = $peek;
        }

        $this->audit->log(
            null,
            match (true) {
                !$idempotent => 'checkout.accepted',
                // The same order cannot cost two amounts: somebody may have used its number first.
                $eventType === 'purchase' && $firstCents !== $valueCents => 'checkout.amount_differs',
                default => 'checkout.idempotent_retry',
            },
            'site', $siteId,
            [
                'first_value_cents' => $firstCents,
                'event_type' => $eventType,
                'order_id'   => $orderId,
                'event_id'   => $eventId,
                'value_cents'=> $valueCents,
                'currency'   => $currency,
                'items'      => $items,
                'ip_bucket'  => $ipBucket,
                'session_id' => $sessionId,
                'visitor_id' => $resolvedVisitor['id'],
            ],
            $ipBucket,
        );

        return [
            'status' => 202,
            'body'   => [
                'ok'           => true,
                'event_id'     => $eventId,
                'idempotent'   => $idempotent,
                'events_today' => $bumped['events_today'] ?? null,
            ],
        ];
    }

    // ----------------------------------------------------------------

    /**
     * Find or create a visitor for this site. Returns id + the visitor_token
     * that should be used for session linkage.
     *
     * @return array{id:int, token:string}
     */
    private function resolveVisitor(string $siteId, string $clientToken, string $ipBucket, string $ua): array
    {
        if ($clientToken !== '') {
            $stmt = $this->db->prepare(
                'SELECT id FROM statio.visitors
                  WHERE site_id = :s AND visitor_token = :t LIMIT 1'
            );
            $stmt->execute(['s' => $siteId, 't' => $clientToken]);
            $vid = $stmt->fetchColumn();
            if ($vid !== false) {
                return ['id' => (int) $vid, 'token' => $clientToken];
            }
        }

        // Mint a synthetic token. "ck-" namespace separates these from the
        // pixel.js visitors ("statio-v" UUID) and noscript ones ("ns-").
        $synthetic = 'ck-' . substr(hash('sha256', $ipBucket . '|' . $ua . '|' . $siteId), 0, 28);

        $stmt = $this->db->prepare(
            "INSERT INTO statio.visitors (site_id, visitor_token, first_seen_at, last_seen_at, total_sessions, total_pageviews)
             VALUES (:sid, :tok, NOW(), NOW(), 1, 0)
             ON CONFLICT (site_id, visitor_token) DO UPDATE
               SET last_seen_at = NOW()
             RETURNING id"
        );
        $stmt->execute(['sid' => $siteId, 'tok' => $synthetic]);
        return ['id' => (int) $stmt->fetchColumn(), 'token' => $synthetic];
    }

    /**
     * Find or create a 1-hour synthetic session keyed off (visitor, hour).
     * Mirrors t.php's noscript-fallback session shape; the dashboard treats
     * these the same as any other session.
     */
    private function upsertSession(string $siteId, int $visitorId, string $visitorToken, string $ipBucket, string $ua): int
    {
        $sessionToken = 'ck-' . substr(
            hash('sha256', $visitorToken . '|' . $siteId . '|' . gmdate('Y-m-d-H')),
            0, 28
        );

        $ins = $this->db->prepare(
            "INSERT INTO statio.sessions (session_token, visitor_id, site_id, started_at, last_activity_at,
                                          landing_page, ip_truncated, user_agent, bot_score, is_bot)
             VALUES (:tok, :vid, :sid, NOW(), NOW(), :lp, :ip, :ua, :bs, :ib)
             ON CONFLICT DO NOTHING
             RETURNING id"
        );
        $ins->execute([
            'tok' => $sessionToken,
            'vid' => $visitorId,
            'sid' => $siteId,
            'lp'  => '/checkout',
            'ip'  => $ipBucket,
            'ua'  => $ua,
            'bs'  => 0,
            'ib'  => 'false',
        ]);
        $row = $ins->fetchColumn();
        if ($row !== false) {
            return (int) $row;
        }

        // Existing session for this visitor + hour -- look it up + bump activity.
        $sel = $this->db->prepare(
            'SELECT id FROM statio.sessions
              WHERE site_id = :s AND session_token = :t LIMIT 1'
        );
        $sel->execute(['s' => $siteId, 't' => $sessionToken]);
        $sid = (int) $sel->fetchColumn();

        $this->db->prepare(
            'UPDATE statio.sessions SET last_activity_at = NOW() WHERE id = :id'
        )->execute(['id' => $sid]);

        return $sid;
    }

    /**
     * @return array{status:int, body:array<string,mixed>}
     */
    private function reject(int $status, string $reason): array
    {
        return [
            'status' => $status,
            'body'   => ['ok' => false, 'error' => $reason],
        ];
    }
}
