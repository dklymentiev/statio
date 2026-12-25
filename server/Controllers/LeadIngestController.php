<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Services\LeadIngestService;

/**
 * POST /api/leads — server-to-server lead ingest. Mirrors IngestController
 * shape: read raw body FIRST (single-read php://input), pass to service,
 * echo JSON.
 *
 * Authenticated by per-site HMAC signature in `X-Statio-Signature`. The
 * site's own backend holds the api_secret and signs; the browser never
 * sees the secret.
 */
final class LeadIngestController
{
    public function __construct(
        private readonly LeadIngestService $service,
    ) {
    }

    public function handle(): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) $rawBody = '';

        $sig = $_SERVER['HTTP_X_STATIO_SIGNATURE'] ?? '';
        $ip  = ClientIp::resolve();
        $ua  = $_SERVER['HTTP_USER_AGENT']         ?? null;

        $result = $this->service->handle($rawBody, (string) $sig, $ip, $ua);

        http_response_code($result['status']);
        header('Content-Type: application/json');
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
    }
}
