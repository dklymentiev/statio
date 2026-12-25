<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Services\ExternalLeadInboxService;

/**
 * POST /api/leads/inbox -- thin HTTP wrapper for ExternalLeadInboxService.
 * Mirrors the LeadIngestController shape: read raw body once, hand to the
 * service, echo JSON.
 */
final class ExternalLeadInboxController
{
    public function __construct(
        private readonly ExternalLeadInboxService $service,
    ) {
    }

    public function handle(): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) $rawBody = '';

        $auth          = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $ip            = ClientIp::resolve();
        $ua            = $_SERVER['HTTP_USER_AGENT']    ?? null;
        $siteFromQuery = isset($_GET['site']) && is_string($_GET['site']) && $_GET['site'] !== ''
            ? (string) $_GET['site']
            : null;

        $result = $this->service->handle($rawBody, (string) $auth, $ip, $ua, $siteFromQuery);

        http_response_code($result['status']);
        header('Content-Type: application/json');
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
    }
}
