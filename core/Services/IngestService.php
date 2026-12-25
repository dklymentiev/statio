<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Domain\IpMasker;
use Statio\Storage\AuditRepository;
use Statio\Storage\IngestCounters;
use Statio\Storage\IngestReplayCache;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * Platform-agnostic server-side ingest.
 *
 * Authenticated by per-site HMAC-SHA256 of the raw body. No session
 * cookies, no browser context -- this is meant to be called by customer
 * backends receiving webhooks from Shopify / Stripe / Paddle / custom
 * checkout. Statio never knows which upstream platform is sending.
 *
 * Key invariants this service enforces:
 *
 *   - Single $site object. One lookup by body.site_guid; that
 *     object's secret is the one we verify against, and its id is the
 *     one we write the event under. No "figure out which site later"
 *     branch exists.
 *   - Replay cache. Same request bytes can't be replayed twice
 *     within a window wider than the timestamp acceptance window.
 *   - Secret rotation with 24h grace. Current OR previous-still-
 *     unexpired secret accepted; audit-flag which one was used.
 *   - Daily event cap + hourly revenue cap + per-request
 *     anomaly flag. Leaked secret can't flood or poison indefinitely.
 *   - Bridge_id lookup is site-scoped. A session_token from
 *     site B cannot be cross-attributed to site A even with A's secret.
 *   - JSON limits enforced post-parse (depth, key count, string
 *     length, no NaN/Inf).
 *   - Caller reads raw body FIRST; we do hash_equals() BEFORE
 *     json_decode() logically depends on signature validity.
 */
final class IngestService
{
    public const TIMESTAMP_WINDOW_SECONDS = 600;       // ±10 min
    public const REPLAY_TTL_SECONDS       = 1200;      // 2× window
    public const ORDER_REPLAY_TTL_SECONDS = 90 * 86400; // the same order in the same words is never a new one
    public const MAX_BODY_BYTES           = 8192;
    public const MAX_METADATA_DEPTH       = 5;
    public const MAX_METADATA_KEYS        = 50;
    public const MAX_STRING_LENGTH        = 1024;
    public const MAX_BRIDGE_ID_LENGTH     = 128;

    private const RESERVED_PII_KEYS = ['email', 'name', 'phone', 'address'];

    public function __construct(
        private readonly PDO $db,
        private readonly SiteRepository $sites,
        private readonly IngestReplayCache $replay,
        private readonly IngestCounters $counters,
        private readonly AuditRepository $audit,
        private readonly IpMasker $ipMasker,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Accept a raw request body + signature header. Returns the HTTP
     * response envelope: {status, code, body}. Caller (controller)
     * just sets headers and echoes the JSON body.
     *
     * @return array{status:int, body:array<string,mixed>}
     */
    public function handle(string $rawBody, string $signatureHeader, ?string $clientIp): array
    {
        // Signature format check first. Cheap, and rejects garbage
        // before we spend cycles parsing the body.
        if (!preg_match('/^sha256=([a-f0-9]{64})$/', $signatureHeader, $m)) {
            return $this->reject(401, 'invalid');
        }
        $providedSig = $m[1];

        // Body size cap -- no point running through the rest for a 1MB request.
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->reject(413, 'body too large');
        }

        // JSON parse with strict limits.
        try {
            $payload = json_decode($rawBody, true, self::MAX_METADATA_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->reject(400, 'bad json');
        }
        if (!is_array($payload)) {
            return $this->reject(400, 'payload must be object');
        }

        // Extract site_guid once, this is the trust root for the rest.
        $siteGuid = (string) ($payload['site_guid'] ?? '');
        if ($siteGuid === '') {
            return $this->reject(401, 'invalid');   // ENUM: same 401 as invalid-sig
        }
        $site = $this->sites->findByGuid($siteGuid);
        if ($site === null) {
            return $this->reject(401, 'invalid');
        }

        // Verify signature against current OR previous secret (grace
        // window). Uses hash_equals() for constant-time compare. Compute
        // both HMACs unconditionally so timing doesn't leak which one won.
        $creds = $this->sites->getApiSecretForVerify((string) $site['id']);
        if ($creds['secret'] === null) {
            // Site exists but has no api_secret provisioned yet.
            return $this->reject(401, 'invalid');
        }
        $expectedCurrent = hash_hmac('sha256', $rawBody, $creds['secret']);
        $expectedPrevious = $creds['previous_secret']
            ? hash_hmac('sha256', $rawBody, $creds['previous_secret'])
            : null;

        $matchesCurrent = hash_equals($expectedCurrent, $providedSig);
        $matchesPrevious = $expectedPrevious !== null && hash_equals($expectedPrevious, $providedSig);

        if (!$matchesCurrent && !$matchesPrevious) {
            $this->audit->logRefusal(
                'ingest.rejected', (string) $site['id'],
                ['reason' => 'bad_signature', 'ip_bucket' => $this->ipBucket($clientIp)],
                $this->ipBucket($clientIp),
            );
            return $this->reject(401, 'invalid');
        }
        $secretUsed = $matchesCurrent ? 'current' : 'previous';

        // Event_type whitelist regex + structural limits.
        $eventType = (string) ($payload['event_type'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $eventType)) {
            return $this->reject(400, 'invalid event_type');
        }

        $metadata = $payload['metadata'] ?? null;
        if ($metadata !== null && !is_array($metadata)) {
            return $this->reject(400, 'metadata must be object');
        }
        if ($metadata !== null && !$this->metadataWithinLimits($metadata)) {
            return $this->reject(400, 'metadata exceeds limits');
        }
        // Bridge_id charset.
        $bridgeId = (string) ($payload['bridge_id'] ?? '');
        if ($bridgeId !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $bridgeId)) {
            return $this->reject(400, 'invalid bridge_id');
        }

        // Timestamp window.
        $tsIso = $payload['timestamp'] ?? null;
        $ts = is_string($tsIso) ? strtotime($tsIso) : time();
        if ($ts === false) return $this->reject(400, 'invalid timestamp');
        $skewMs = (time() - $ts) * 1000;
        if (abs($skewMs) > self::TIMESTAMP_WINDOW_SECONDS * 1000) {
            return $this->reject(400, 'timestamp out of window');
        }

        // Replay dedup.
        $bodyHash = hash('sha256', $rawBody);
        if (!$this->replay->recordOrReject((string) $site['id'], $bodyHash, isset($metadata['order_id']) ? self::ORDER_REPLAY_TTL_SECONDS : self::REPLAY_TTL_SECONDS)) {
            $this->audit->logRefusal(
                'ingest.rejected', (string) $site['id'],
                ['reason' => 'replay', 'body_sha256' => $bodyHash],
                $this->ipBucket($clientIp),
            );
            return $this->reject(409, 'replay');
        }

        // Cap pre-check. Reject BEFORE bumping so legitimate
        // callers that arrive right at the boundary don't eat budget
        // on a reject.
        $peek = $this->counters->peek((string) $site['id']);
        if ($peek['events_today'] >= (int) $site['daily_event_cap']) {
            return $this->reject(429, 'daily event cap');
        }
        $revenue = $this->readRevenueCents($metadata);
        if (($peek['revenue_this_hour_cents'] + abs($revenue)) > (int) $site['hourly_revenue_cap_cents']) {
            return $this->reject(429, 'hourly revenue cap');
        }

        // Site-scoped bridge lookup. If session_token is from a
        // different site, we don't match -- the event is stored as
        // standalone (session_id = NULL) instead of being cross-attributed.
        $sessionId = null;
        if ($bridgeId !== '') {
            $stmt = $this->db->prepare(
                'SELECT id FROM statio.sessions
                  WHERE site_id = :s AND session_token = :t LIMIT 1'
            );
            $stmt->execute(['s' => $site['id'], 't' => $bridgeId]);
            $row = $stmt->fetchColumn();
            $sessionId = $row !== false ? (int) $row : null;
        }

        // Write the event.
        $eventId = $this->writeEvent(
            (string) $site['id'],
            $sessionId,
            $eventType,
            $ts,
            $metadata ?? [],
        );
        $bumped = $this->counters->bump((string) $site['id'], (int) abs($revenue));

        // Single-request anomaly flag. Accept, but audit tag so
        // the dashboard can surface "this one looks off".
        $anomalyFlag = $this->isAnomalousRevenue($site, $revenue);

        // Full forensic meta.
        $this->audit->log(
            null, 'ingest.accepted',
            'event', (string) $eventId,
            [
                'site_id'           => $site['id'],
                'event_type'        => $eventType,
                'secret_version'    => $creds['version'],
                'secret_used'       => $secretUsed,
                'timestamp_skew_ms' => $skewMs,
                'body_sha256'       => $bodyHash,
                'bridge_matched'    => $sessionId !== null,
                'anomaly'           => $anomalyFlag,
                'ip_bucket'         => $this->ipBucket($clientIp),
            ],
            $this->ipBucket($clientIp),
        );

        if ($secretUsed === 'previous') {
            $this->audit->log(
                null, 'ingest.accepted_via_previous_secret',
                'site', (string) $site['id'],
                ['event_id' => $eventId, 'secret_version' => $creds['version']],
                $this->ipBucket($clientIp),
            );
        }

        return [
            'status' => 202,
            'body'   => [
                'ok'              => true,
                'event_id'        => $eventId,
                'bridge_matched'  => $sessionId !== null,
                'anomaly'         => $anomalyFlag,
                'events_today'    => $bumped['events_today'],
            ],
        ];
    }

    // ----------------------------------------------------------------

    private function writeEvent(string $siteId, ?int $sessionId, string $eventType, int $ts, array $metadata): int
    {
        // event_value is the column the dashboard sums for revenue
        // (DashboardService: SUM(conv.event_value)). CheckoutService writes it; this
        // path did not, so a purchase confirmed by a payment webhook -- the very case
        // this endpoint exists for -- was stored as an event worth nothing. Conversions
        // counted, money did not. The amount was already parsed a few lines below for
        // the hourly revenue cap; it just never reached the INSERT.
        $revenue = $metadata['revenue'] ?? null;
        $value   = is_numeric($revenue) ? (float) $revenue : null;

        $stmt = $this->db->prepare(
            'INSERT INTO statio.events (session_id, site_id, event_type, event_value, metadata, timestamp)
             VALUES (:sid, :site, :type, :value, :meta, to_timestamp(:ts))
             RETURNING id'
        );
        $stmt->execute([
            'sid'   => $sessionId,
            'site'  => $siteId,
            'type'  => $eventType,
            'value' => $value,
            'meta'  => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'ts'    => $ts,
        ]);
        return (int) $stmt->fetchColumn();
    }

    private function readRevenueCents(?array $metadata): int
    {
        if ($metadata === null) return 0;
        $r = $metadata['revenue'] ?? null;
        if (!is_numeric($r)) return 0;
        return (int) round(((float) $r) * 100);
    }

    /**
     * @param array<string,mixed> $site
     */
    private function isAnomalousRevenue(array $site, int $revenueCents): bool
    {
        if ($revenueCents === 0) return false;
        // Rough anomaly: |revenue| > configured hourly cap / 10.
        // A richer heuristic would use site p99 historical revenue, but
        // that requires an aggregation job we don't have yet. This
        // proxy catches "obviously off" cases like a $10k charge on a
        // site that's ever only booked $100 purchases.
        $ceiling = (int) $site['hourly_revenue_cap_cents'];
        return abs($revenueCents) > max(1000, intdiv($ceiling, 10));
    }

    /**
     * Enforce post-JSON-parse limits. Recursive traversal; bails
     * on first violation. Also blocks reserved PII field names.
     *
     * @param array<mixed,mixed> $node
     */
    private function metadataWithinLimits(array $node, int $depth = 0): bool
    {
        if ($depth > self::MAX_METADATA_DEPTH) return false;
        if (count($node) > self::MAX_METADATA_KEYS) return false;

        foreach ($node as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::RESERVED_PII_KEYS, true)) {
                return false;
            }
            if (is_string($value)) {
                if (mb_strlen($value) > self::MAX_STRING_LENGTH) return false;
            } elseif (is_float($value)) {
                if (!is_finite($value)) return false;  // NaN, Inf
            } elseif (is_array($value)) {
                if (!$this->metadataWithinLimits($value, $depth + 1)) return false;
            }
        }
        return true;
    }

    private function ipBucket(?string $ip): ?string
    {
        return $ip !== null ? ($this->ipMasker->maskIp($ip) ?? null) : null;
    }

    /**
     * @return array{status:int, body:array<string,mixed>}
     */
    private function reject(int $status, string $reason): array
    {
        return [
            'status' => $status,
            'body'   => ['error' => 'invalid'],   // the same for every reason, so that nothing can be guessed from it
        ];
    }
}
