<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Services\CheckoutService;

/**
 * POST /api/checkout -- thin HTTP edge for browser-public purchase ingest.
 * Reads raw body, hands it to CheckoutService, writes JSON response. All
 * security decisions live in the service.
 */
final class CheckoutController
{
    public function __construct(
        private readonly CheckoutService $service,
    ) {
    }

    public function handle(): void
    {
        // Read raw body. Body is JSON; we don't pre-parse here so the service
        // can apply size cap before json_decode allocates memory.
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) $rawBody = '';

        $ip = ClientIp::resolve();
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null;

        $result = $this->service->handle($rawBody, $ip, $ua);

        http_response_code($result['status']);
        header('Content-Type: application/json');
        // CORS Allow-Origin is set centrally in public/index.php for this path
        // (the same way /api/collect + /api/event get it).
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
    }
}
