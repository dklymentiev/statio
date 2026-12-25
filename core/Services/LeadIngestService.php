<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Domain\IpMasker;
use Statio\Storage\LeadRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * POST /api/leads — server-to-server lead ingest from a site's own backend.
 *
 * The form posts to a small proxy on the site's own origin; that proxy
 * signs the body with the per-site api_secret and forwards here. So we
 * mirror IngestService's HMAC scheme: signature header `X-Statio-Signature:
 * sha256=<hex>`, site_guid in JSON body, HMAC over raw body with the
 * current OR previous secret (24h grace).
 *
 * Differences from IngestService:
 *   - Idempotency by client-supplied `request_id` (UUID v4) rather than
 *     body-sha replay cache; lets us return the SAME lead_id on retries
 *     instead of 409.
 *   - No timestamp window or daily/revenue caps — leads are low-volume,
 *     human-paced; rate limiting is per-IP-per-minute via
 *     RateLimitRepository.
 *   - No PII keys are blocked: this is the lead inbox, PII is the point.
 *     Storage stays inside Statio's own DB; nothing leaks to events.
 *   - Bot-score gate: if the bridged session has bot_score > 70, lead is
 *     stored with `is_suspect = true`. Still notified, but flagged in UI.
 *   - On success we ALSO emit a `form_submit` event into statio.events so
 *     Conversions / Attribution dashboards see the conversion. Event
 *     metadata carries no PII (only lead_id, source, has_email,
 *     has_phone, is_suspect).
 */
final class LeadIngestService
{
    public const MAX_BODY_BYTES        = 16384;          // forms can carry a longer message
    public const MAX_MESSAGE_LENGTH    = 4000;
    public const MAX_NAME_LENGTH       = 200;
    public const MAX_EMAIL_LENGTH      = 254;            // RFC 5321
    public const MAX_PHONE_LENGTH      = 32;
    public const MAX_SOURCE_LENGTH     = 64;
    public const RATE_LIMIT_PER_MINUTE = 10;
    public const BOT_SCORE_SUSPECT_AT  = 70;

    public function __construct(
        private readonly PDO                 $db,
        private readonly SiteRepository      $sites,
        private readonly LeadRepository      $leads,
        private readonly RateLimitRepository $rateLimits,
        private readonly NotificationRouter  $notifications,
        private readonly IpMasker            $ipMasker,
        private readonly Logger              $logger,
    ) {
    }

    /**
     * Accept a raw lead-ingest request. Returns {status, body}.
     *
     * @return array{status:int, body:array<string,mixed>}
     */
    public function handle(
        string  $rawBody,
        string  $signatureHeader,
        ?string $clientIp,
        ?string $userAgent,
    ): array {
        // Signature format check before we spend cycles on JSON parse.
        if (!preg_match('/^sha256=([a-f0-9]{64})$/', $signatureHeader, $m)) {
            return $this->reject(401, 'invalid');
        }
        $providedSig = $m[1];

        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->reject(413, 'body too large');
        }

        try {
            $payload = json_decode($rawBody, true, 6, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->reject(400, 'bad json');
        }
        if (!is_array($payload)) {
            return $this->reject(400, 'payload must be object');
        }

        // Site lookup (trust root for HMAC verify).
        $siteGuid = (string) ($payload['site_guid'] ?? '');
        if ($siteGuid === '') {
            return $this->reject(401, 'invalid');
        }
        $site = $this->sites->findByGuid($siteGuid);
        if ($site === null) {
            return $this->reject(401, 'invalid');
        }

        // HMAC verify (current or previous secret within 24h grace).
        $creds = $this->sites->getApiSecretForVerify((string) $site['id']);
        if ($creds['secret'] === null) {
            return $this->reject(401, 'invalid');
        }
        $expectedCurrent  = hash_hmac('sha256', $rawBody, $creds['secret']);
        $expectedPrevious = $creds['previous_secret']
            ? hash_hmac('sha256', $rawBody, $creds['previous_secret'])
            : null;
        $matchesCurrent  = hash_equals($expectedCurrent, $providedSig);
        $matchesPrevious = $expectedPrevious !== null && hash_equals($expectedPrevious, $providedSig);
        if (!$matchesCurrent && !$matchesPrevious) {
            return $this->reject(401, 'invalid');
        }

        // Honeypot — silent reject (200) so a bot can't tell it was caught.
        if (!empty($payload['_h'])) {
            $this->logger->info('lead.honeypot_tripped', [
                'site_id' => $site['id'],
                'ip_bucket' => $this->ipBucket($clientIp),
            ]);
            return ['status' => 200, 'body' => ['ok' => true, 'lead_id' => null, 'duplicate' => false]];
        }

        // request_id (idempotency key)
        $requestId = (string) ($payload['request_id'] ?? '');
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $requestId)) {
            return $this->reject(400, 'invalid request_id');
        }

        // GDPR consent
        if (($payload['consent'] ?? false) !== true) {
            return $this->reject(400, 'consent required');
        }

        // Validate fields
        $email   = $this->stringOrNull($payload, 'email',   self::MAX_EMAIL_LENGTH);
        $phone   = $this->stringOrNull($payload, 'phone',   self::MAX_PHONE_LENGTH);
        $name    = $this->stringOrNull($payload, 'name',    self::MAX_NAME_LENGTH);
        $message = $this->stringOrNull($payload, 'message', self::MAX_MESSAGE_LENGTH);
        if ($email === null && $phone === null) {
            return $this->reject(400, 'email or phone required');
        }
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->reject(400, 'invalid email');
        }

        $source = $this->stringOrNull($payload, 'source', self::MAX_SOURCE_LENGTH);
        if ($source === null || !preg_match('/^[a-z][a-z0-9_]*$/', $source)) {
            return $this->reject(400, 'invalid source');
        }

        $metadata = $payload['metadata'] ?? [];
        if (!is_array($metadata)) {
            return $this->reject(400, 'metadata must be object');
        }

        // Rate limit — per IP, generic counter (shared with collect path is OK,
        // leads are too low-rate to ever push the bucket over).
        $ipBucket = $this->ipBucket($clientIp);
        if ($ipBucket !== null) {
            $count = $this->rateLimits->increment($ipBucket);
            if ($count > self::RATE_LIMIT_PER_MINUTE) {
                return $this->reject(429, 'too many requests');
            }
        }

        // Session bridge + bot-score gate.
        $sessionToken = (string) ($payload['session_token'] ?? '');
        $sessionId    = null;
        $isSuspect    = false;
        if ($sessionToken !== '') {
            $stmt = $this->db->prepare(
                'SELECT id, bot_score
                   FROM statio.sessions
                  WHERE site_id = :s AND session_token = :t LIMIT 1'
            );
            $stmt->execute(['s' => $site['id'], 't' => $sessionToken]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $sessionId = (int) $row['id'];
                if ((int) $row['bot_score'] >= self::BOT_SCORE_SUSPECT_AT) {
                    $isSuspect = true;
                }
            }
        }

        // Insert (or fetch on idempotent replay).
        $ipTruncated = $clientIp !== null ? $this->ipMasker->maskIp($clientIp) : null;
        $insert = $this->leads->insertIfNew(
            (string) $site['id'],
            $sessionId,
            $requestId,
            $email,
            $phone,
            $name,
            $message,
            $source,
            $metadata,
            $isSuspect,
            $userAgent,
            $ipTruncated,
        );
        $leadId = $insert['id'];
        $isNew  = $insert['is_new'];

        if (!$isNew) {
            // Replay — skip event emission and notifications.
            return [
                'status' => 200,
                'body'   => [
                    'ok'              => true,
                    'lead_id'         => $leadId,
                    'duplicate'       => true,
                    'session_matched' => $sessionId !== null,
                    'is_suspect'      => $isSuspect,
                ],
            ];
        }

        // Emit form_submit event so existing analytics see the conversion.
        // No PII in metadata — keep raw lead in statio.leads only.
        $this->emitFormSubmitEvent((string) $site['id'], $sessionId, $leadId, $source, $email !== null, $phone !== null, $isSuspect);

        // Dispatch notifications. Failures here don't fail the request —
        // the lead is already saved.
        try {
            $lead = $this->leads->findById($leadId);
            if ($lead !== null) {
                $this->notifications->dispatch($lead, $site);
            }
        } catch (\Throwable $e) {
            $this->logger->error('lead.notify.dispatch_failed', [
                'lead_id' => $leadId,
                'error'   => $e->getMessage(),
            ]);
        }

        return [
            'status' => 200,
            'body'   => [
                'ok'              => true,
                'lead_id'         => $leadId,
                'duplicate'       => false,
                'session_matched' => $sessionId !== null,
                'is_suspect'      => $isSuspect,
            ],
        ];
    }

    // ------------------------------------------------------------------

    private function emitFormSubmitEvent(
        string  $siteId,
        ?int    $sessionId,
        int     $leadId,
        string  $source,
        bool    $hasEmail,
        bool    $hasPhone,
        bool    $isSuspect,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.events
                (session_id, site_id, event_type, event_label, metadata)
             VALUES
                (:sid, :site, :type, :label, :meta)'
        );
        $stmt->execute([
            'sid'   => $sessionId,
            'site'  => $siteId,
            'type'  => 'form_submit',
            'label' => $source,
            'meta'  => json_encode([
                'lead_id'    => $leadId,
                'source'     => $source,
                'has_email'  => $hasEmail,
                'has_phone'  => $hasPhone,
                'is_suspect' => $isSuspect,
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function stringOrNull(array $payload, string $key, int $max): ?string
    {
        $v = $payload[$key] ?? null;
        if ($v === null) return null;
        if (!is_string($v)) return null;
        $v = trim($v);
        if ($v === '') return null;
        if (mb_strlen($v) > $max) return null;
        return $v;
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
        return ['status' => $status, 'body' => ['error' => $reason]];
    }
}
