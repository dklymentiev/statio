<?php

declare(strict_types=1);

namespace Statio\Server\Controllers\Api;

use PDO;
use Statio\Server\RequestContext;
use Statio\Services\DashboardService;
use Statio\Storage\SiteRepository;

/**
 * Read-only JSON endpoints under /api/v1/sites/*.
 * All methods assume BearerAuthMiddleware has already populated $context->user.
 */
final class SiteApiController
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly SiteRepository $sites,
        private readonly RequestContext $context,
        private readonly PDO $db,
    ) {}

    /** GET /api/v1/sites  -- sites this token's user can see */
    public function listSites(): void
    {
        $rows = $this->sites->listForUser(
            $this->context->userId(),
            all: $this->context->isSuperAdmin,
        );
        $rows = array_values(array_filter($rows, fn(array $r): bool => $this->context->tokenAllowsSite((string) $r['id'])));
        $this->json([
            'sites' => array_map(fn(array $r): array => [
                'id'         => $r['id'],
                'guid'       => $r['guid'],
                'domain'     => $r['domain'],
                'name'       => $r['name'],
                'created_at' => $r['created_at'],
            ], $rows),
        ]);
    }

    /**
     * GET /api/v1/sites/{id}/stats?range=24h|7d|30d
     *   or  /api/v1/sites/{id}/stats?from=YYYY-MM-DD&to=YYYY-MM-DD
     * Returns a single raw-stats blob: headline + events + keywords + sources + top pages + cart detail + conversions by keyword.
     */
    public function stats(string $siteId): void
    {
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:stats');
        $range = $this->parseRangeFromQuery();
        $userId = $this->context->userId();

        $headline      = $this->dashboard->stats($userId, $range, $siteId);
        $topPages      = $this->dashboard->topPages($userId, $range, 20, $siteId);
        $topSources    = $this->dashboard->topSources($userId, $range, 20, $siteId);
        $topEvents     = $this->dashboard->topEvents($userId, $range, 50, $siteId);
        $keywords      = $this->dashboard->keywords($userId, $range, 50, $siteId);
        $conversions   = $this->dashboard->conversionsByKeyword($userId, $range, ['purchase'], 50, $siteId);
        $cartEvents    = $this->dashboard->cartEvents($userId, $range, 500, $siteId);
        $cartBreakdown = $this->dashboard->cartEventsBreakdown($userId, $range, 200, $siteId);

        $this->json([
            'site'                   => $siteId,
            'range'                  => $range,
            'generated_at'           => gmdate('c'),
            'headline'               => $headline,
            'events'                 => $topEvents,
            'keywords'               => $keywords,
            'conversions_by_keyword' => $conversions,
            'sources'                => $topSources,
            'top_pages'              => $topPages,
            'cart_detail'            => $cartEvents,
            'cart_events_breakdown'  => $cartBreakdown,
        ]);
    }

    /**
     * GET /api/v1/sites/{id}/events?range=7d&type=purchase&limit=500
     *   or  /api/v1/sites/{id}/events?from=YYYY-MM-DD&to=YYYY-MM-DD&...
     * Raw event rows for the period -- firehose for downstream analysis.
     */
    public function events(string $siteId): void
    {
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:events');
        $range = $this->parseRangeFromQuery();
        $type  = isset($_GET['type']) ? substr((string) $_GET['type'], 0, 64) : null;
        $limit = max(1, min(1000, (int) ($_GET['limit'] ?? 500)));

        $rows = $this->dashboard->recentEvents($this->context->userId(), $range, $type, $limit, $siteId);
        $this->json(['site' => $siteId, 'range' => $range, 'events' => $rows]);
    }

    /* ---------- helpers ---------- */

    private function requireSiteAccess(string $siteId): void
    {
        if (!$this->context->tokenAllowsSite($siteId)) {
            $this->json(['error' => 'site_not_found_or_forbidden'], 404);
        }
        if ($this->context->isSuperAdmin) {
            return;
        }
        if (!$this->sites->userHasAccess($this->context->userId(), $siteId)) {
            $this->json(['error' => 'site_not_found_or_forbidden'], 404);
        }
    }

    /**
     * Reject the request if the PAT lacks the required scope. Cookie sessions
     * (no token) are exempt -- {@see RequestContext::tokenHasScope()}.
     */
    private function requireScope(string $scope): void
    {
        if (!$this->context->tokenHasScope($scope)) {
            $this->json(['error' => 'forbidden_scope', 'detail' => "Token lacks required scope: {$scope}"], 403);
        }
    }

    /**
     * Parse `range` from the query string. Two forms:
     *   ?range=7d                   -> preset
     *   ?from=YYYY-MM-DD&to=YYYY-MM-DD -> explicit window
     * Emits a 400 JSON envelope and exits when invalid.
     *
     * @return string|array{from:string,to:string}
     */
    private function parseRangeFromQuery(): string|array
    {
        if (isset($_GET['from']) || isset($_GET['to'])) {
            $candidate = ['from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')];
        } else {
            $candidate = (string) ($_GET['range'] ?? '7d');
        }
        try {
            return DashboardService::validateRange($candidate);
        } catch (\InvalidArgumentException $e) {
            $this->json(['error' => 'bad_range', 'detail' => $e->getMessage()], 400);
            exit; // json() already exits, but make the type-checker happy.
        }
    }

    private function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
}
