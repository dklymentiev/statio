<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Services\IngestService;

/**
 * POST /api/ingest/server — platform-agnostic HMAC-authenticated event
 * ingest for server-side callers (webhooks, backend scripts).
 *
 * The controller is deliberately thin: it reads the raw request body as
 * its FIRST action (before any middleware parses $_POST or
 * mutates the input stream), then hands both body and signature header
 * to the service. All security decisions live in the service.
 */
final class IngestController
{
    public function __construct(
        private readonly IngestService $ingest,
    ) {
    }

    public function handle(): void
    {
        // Raw body FIRST. file_get_contents('php://input') is
        // single-read in PHP, so nothing else must touch it before us.
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) $rawBody = '';

        $sig = $_SERVER['HTTP_X_STATIO_SIGNATURE'] ?? '';
        $ip  = ClientIp::resolve();

        $result = $this->ingest->handle($rawBody, (string) $sig, $ip);

        http_response_code($result['status']);
        header('Content-Type: application/json');
        // HSTS on the response so browsers that later visit this
        // origin over HTTP upgrade themselves. The proxy terminates TLS and
        // HTTP requests are redirected upstream, so we don't expect plain
        // HTTP here; the header is defence-in-depth.
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
    }
}
