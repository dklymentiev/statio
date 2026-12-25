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
 * POST /api/leads/inbox -- agnostic webhook endpoint for external lead sources
 * (Tally, Crisp, n8n, Telegram bots, ...).
 *
 * Differences from LeadIngestService:
 *   - Auth: Bearer token in `Authorization` header (per-site api_secret),
 *     not HMAC over body. External services usually can configure a static
 *     header but rarely can sign a payload before sending.
 *   - No `consent` field: consent is the source's responsibility (it
 *     has its own consent UI). Documented in README so this isn't used as
 *     a consent-laundering bypass.
 *   - No `request_id` from caller: idempotency lives in optional
 *     `external_id` (+ `external_source`). When absent, every call is a new
 *     lead -- the source itself is responsible for not double-firing.
 *   - Synthetic UUID v4 still generated to satisfy the NOT NULL request_id
 *     column; just not used for idempotency in this path.
 *
 * Reuses LeadRepository, NotificationRouter, RateLimitRepository, IpMasker,
 * sessions table, and emits the same `form_submit` event so Conversions /
 * Attribution dashboards see external leads identically to proxy leads.
 */
final class ExternalLeadInboxService
{
    public const MAX_BODY_BYTES        = 16384;
    public const MAX_MESSAGE_LENGTH    = 4000;
    public const MAX_NAME_LENGTH       = 200;
    public const MAX_EMAIL_LENGTH      = 254;
    public const MAX_PHONE_LENGTH      = 32;
    public const MAX_SOURCE_LENGTH     = 64;
    public const MAX_EXTERNAL_ID_LEN   = 255;
    public const RATE_LIMIT_PER_MINUTE = 30;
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
     * @return array{status:int, body:array<string,mixed>}
     */
    public function handle(
        string  $rawBody,
        string  $authHeader,
        ?string $clientIp,
        ?string $userAgent,
        ?string $siteFromQuery,
    ): array {
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_\-]{16,512})$/', $authHeader, $m)) {
            return $this->reject(401, 'invalid');
        }
        $bearer = $m[1];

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

        $site = $this->sites->findByApiSecret($bearer);
        if ($site === null) {
            return $this->reject(401, 'invalid');
        }

        // site selector cross-check: if caller pinned a site explicitly
        // (URL ?site=… or body.site), it must match the bearer's site.
        // Prevents using one site's bearer to write into another.
        $declaredSite = (string) ($payload['site'] ?? $siteFromQuery ?? '');
        if ($declaredSite !== '' && $declaredSite !== (string) $site['id']) {
            return $this->reject(403, 'site mismatch');
        }

        // Validate fields.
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

        $externalId     = $this->stringOrNull($payload, 'external_id',     self::MAX_EXTERNAL_ID_LEN);
        $externalSource = $this->stringOrNull($payload, 'external_source', self::MAX_SOURCE_LENGTH);
        if ($externalSource === null) {
            // Default to source so callers don't have to send both for the
            // common single-system case (a chat sends source=support_chat,
            // we treat external_source=support_chat for idempotency scope).
            $externalSource = $source;
        }
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $externalSource)) {
            return $this->reject(400, 'invalid external_source');
        }

        $metadata = $payload['metadata'] ?? [];
        if (!is_array($metadata)) {
            return $this->reject(400, 'metadata must be object');
        }

        $ipBucket = $this->ipBucket($clientIp);
        if ($ipBucket !== null) {
            $count = $this->rateLimits->increment($ipBucket);
            if ($count > self::RATE_LIMIT_PER_MINUTE) {
                return $this->reject(429, 'too many requests');
            }
        }

        // Optional session bridge (same shape as the proxy path).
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

        $ipTruncated = $clientIp !== null ? $this->ipMasker->maskIp($clientIp) : null;
        $requestId   = $this->generateUuidV4();

        if ($externalId !== null) {
            $insert = $this->leads->insertExternalIfNew(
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
                $externalSource,
                $externalId,
            );
        } else {
            // No external_id -> no idempotency on our side. Fall back to the
            // legacy insertIfNew with our synthetic request_id (which is
            // unique by construction, so the call always inserts).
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
        }
        $leadId = $insert['id'];
        $isNew  = $insert['is_new'];

        if (!$isNew) {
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

        $this->emitFormSubmitEvent((string) $site['id'], $sessionId, $leadId, $source, $email !== null, $phone !== null, $isSuspect);

        try {
            $lead = $this->leads->findById($leadId);
            if ($lead !== null) {
                $this->notifications->dispatch($lead, $site);
            }
        } catch (\Throwable $e) {
            $this->logger->error('lead_inbox.notify.dispatch_failed', [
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
                'via'        => 'inbox',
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

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    /**
     * @return array{status:int, body:array<string,mixed>}
     */
    private function reject(int $status, string $reason): array
    {
        return ['status' => $status, 'body' => ['error' => $reason]];
    }
}
