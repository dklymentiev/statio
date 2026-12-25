<?php

declare(strict_types=1);

namespace Statio\Server\Controllers\Api;

use Statio\Server\RequestContext;
use Statio\Services\DashboardService;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * Stateless Streamable-HTTP MCP server for Statio.
 *
 * Exposes read-only analytics tools over the MCP protocol so a user can
 * connect Claude Desktop / Cursor / any MCP client with just a bearer token
 * and the URL — no npm install, no stdio bridge, no extra package.
 *
 * Transport: a single POST /mcp endpoint. Request body is JSON-RPC 2.0;
 * response is a single JSON-RPC response. No SSE, no sessions, no server-
 * initiated notifications — every tool call is one request/response.
 *
 * Auth: BearerAuthMiddleware has already validated the token and populated
 * $context->user before this controller runs. ACL is enforced via
 * SiteRepository::userHasAccess on every per-site tool call.
 *
 * Scope: read-only. All tools return JSON shapes that mirror /api/v1/* so
 * there is exactly one source of truth for the data surface.
 */
final class McpController
{
    private const PROTOCOL_VERSION = '2025-06-18';
    private const SERVER_NAME      = 'statio';
    private const MAX_BATCH        = 10;

    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly SiteRepository $sites,
        private readonly RequestContext $context,
        private readonly Logger $logger,
    ) {}

    public function handle(): void
    {
        $raw = (string) file_get_contents('php://input');
        if ($raw === '') {
            $this->sendError(null, -32700, 'Parse error: empty body');
            return;
        }

        $msg = json_decode($raw, true);
        if (!is_array($msg)) {
            $this->sendError(null, -32700, 'Parse error: invalid JSON');
            return;
        }

        // Batched request (array of messages) — respond with array of responses.
        if (array_is_list($msg)) {
            if (count($msg) > self::MAX_BATCH) {
                $this->sendError(null, -32600, 'Invalid request: at most ' . self::MAX_BATCH . ' messages in a batch');
                return;
            }
            $out = [];
            foreach ($msg as $one) {
                if (is_array($one)) {
                    $resp = $this->dispatch($one);
                    if ($resp !== null) $out[] = $resp;
                }
            }
            $this->sendJson($out);
            return;
        }

        $resp = $this->dispatch($msg);
        if ($resp === null) {
            // Notification — no response body, 202 Accepted is the MCP convention.
            http_response_code(202);
            return;
        }
        $this->sendJson($resp);
    }

    /**
     * Dispatch a single JSON-RPC request. Returns the response array, or null
     * for notifications (messages with no `id`).
     *
     * @param array<string,mixed> $msg
     * @return array<string,mixed>|null
     */
    private function dispatch(array $msg): ?array
    {
        $id     = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        // Notifications (no id) — accept known ones, ignore rest.
        if (!array_key_exists('id', $msg)) {
            // notifications/initialized, notifications/cancelled, etc.
            return null;
        }

        try {
            $result = match ($method) {
                'initialize'        => $this->initialize($params),
                'tools/list'        => $this->toolsList(),
                'tools/call'        => $this->toolsCall($params),
                'ping'              => (object) [],
                default             => throw new McpException(-32601, "Method not found: {$method}"),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (McpException $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode(), 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            $this->logger->error('mcp.unhandled', ['method' => $method, 'error' => $e->getMessage()]);
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'Internal error']];
        }
    }

    /** @param array<string,mixed> $params */
    private function initialize(array $params): array
    {
        $clientVersion = (string) ($params['protocolVersion'] ?? self::PROTOCOL_VERSION);
        return [
            'protocolVersion' => $clientVersion,
            'capabilities'    => [
                'tools' => (object) [],   // we expose tools; no list_changed notifications
            ],
            'serverInfo' => [
                'name'    => self::SERVER_NAME,
                'version' => trim((string) file_get_contents(__DIR__ . '/../../../VERSION')),
            ],
            'instructions' => "Privacy-first web analytics for the sites this token can access. Use list_sites to discover site IDs, then get_stats for an aggregated snapshot (headline + top events / sources / pages / keywords / conversions / cart events) or get_events for raw rows. For attribution analysis use events_by_keyword (keyword × event_type breakdown for any event family, not just cart), get_visitor_events (full timeline of one visitor across sessions), and get_purchase_journey (order + visitor + journey). The `range` argument accepts either a preset (\"24h\", \"7d\", \"30d\", \"all\") or an explicit window {\"from\": \"YYYY-MM-DD\", \"to\": \"YYYY-MM-DD\"} where both endpoints are inclusive (a single day is from=to=that-day). All reads are read-only and ACL-scoped to your token's account.",
        ];
    }

    private function toolsList(): array
    {
        return [
            'tools' => [
                [
                    'name'        => 'list_sites',
                    'title'       => 'List accessible sites',
                    'description' => 'Return every site the current token can read. Use the returned `id` as the `site_id` argument for get_stats / get_events.',
                    'inputSchema' => [
                        'type'       => 'object',
                        'properties' => (object) [],
                    ],
                ],
                [
                    'name'        => 'get_stats',
                    'title'       => 'Site snapshot (aggregates)',
                    'description' => 'Single-call snapshot for one site: headline counts (visitors/sessions/pageviews/bots), top events, top sources, top pages, UTM keywords, conversions grouped by keyword, and cart-event detail rows. Use this for "how many visitors yesterday", "what keywords brought traffic / conversions", "how is the site doing".',
                    'inputSchema' => [
                        'type'       => 'object',
                        'required'   => ['site_id'],
                        'properties' => [
                            'site_id' => [
                                'type'        => 'string',
                                'description' => 'Site identifier from list_sites (e.g. "my-site").',
                            ],
                            'range' => self::rangeSchema('7d'),
                            'pages_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 20, 'description' => 'How many rows of top_pages to return, by views. Raise it to get every page of a site, not only the most visited.'],
                            'sources_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 20, 'description' => 'How many rows of top_sources to return, by sessions. Raise it to count small referrers (AI assistants, niche sites) over a long range in one call.'],
                        ],
                    ],
                ],
                [
                    'name'        => 'get_events',
                    'title'       => 'Raw event rows',
                    'description' => 'Firehose of recent events for a site: timestamp, type, label, value, metadata, plus session_token and visitor_token for cross-session attribution. Filterable by event_type. Use when get_stats aggregates are not enough — e.g. "show me the last 50 purchase events".',
                    'inputSchema' => [
                        'type'       => 'object',
                        'required'   => ['site_id'],
                        'properties' => [
                            'site_id' => ['type' => 'string', 'description' => 'Site identifier from list_sites.'],
                            'range'   => self::rangeSchema('7d'),
                            'type'    => ['type' => 'string', 'description' => 'Optional event_type filter (e.g. "purchase", "add_to_cart", "form_submit").'],
                            'limit'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100],
                        ],
                    ],
                ],
                [
                    'name'        => 'events_by_keyword',
                    'title'       => 'Events × keyword breakdown',
                    'description' => 'Aggregate any event types (chat_widget_click, phone_click, email_click, outbound_click, add_to_cart, purchase, …) by paid keyword (utm_term) + source + referrer. Generalizes get_stats.cart_events_breakdown to non-cart events. Returns rows of {keyword, source, referrer, event_type, events, unique_sessions, unique_visitors}.',
                    'inputSchema' => [
                        'type'       => 'object',
                        'required'   => ['site_id'],
                        'properties' => [
                            'site_id'     => ['type' => 'string', 'description' => 'Site identifier from list_sites.'],
                            'range'       => self::rangeSchema('30d'),
                            'event_types' => [
                                'type'        => 'array',
                                'description' => 'Optional list of event types to include. Omit or empty for ALL types. Items must be alphanumeric/underscore, max 64 chars.',
                                'items'       => ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_]+$', 'maxLength' => 64],
                            ],
                            'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 200],
                        ],
                    ],
                ],
                [
                    'name'        => 'get_visitor_events',
                    'title'       => 'Visitor timeline (cross-session)',
                    'description' => 'Full event timeline for a single visitor across all their sessions. Use to answer "did this purchaser ever come from paid?" — pass a visitor_token from get_events / get_purchase_journey and get every event that visitor fired in the time range. Events ordered chronologically (oldest first).',
                    'inputSchema' => [
                        'type'       => 'object',
                        'required'   => ['site_id', 'visitor_token'],
                        'properties' => [
                            'site_id'       => ['type' => 'string', 'description' => 'Site identifier from list_sites.'],
                            'visitor_token' => ['type' => 'string', 'description' => 'visitor_token from get_events or get_purchase_journey.'],
                            'range'         => self::rangeSchema('all'),
                            'limit'         => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 500],
                        ],
                    ],
                ],
                [
                    'name'        => 'get_purchase_journey',
                    'title'       => 'Purchase + buyer journey',
                    'description' => 'For a given checkout order, return the order metadata, the buyer\'s visitor_token, and their complete event timeline. One-shot tool for "what brought this purchase about" analysis.',
                    'inputSchema' => [
                        'type'       => 'object',
                        'required'   => ['site_id', 'order_id'],
                        'properties' => [
                            'site_id'  => ['type' => 'string', 'description' => 'Site identifier from list_sites.'],
                            'order_id' => ['type' => 'string', 'description' => 'order_id from a checkout_orders row (also visible in events.metadata.order_id on purchase events).'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @param array<string,mixed> $params */
    private function toolsCall(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $payload = match ($name) {
            'list_sites'           => $this->callListSites(),
            'get_stats'            => $this->callGetStats($args),
            'get_events'           => $this->callGetEvents($args),
            'events_by_keyword'    => $this->callEventsByKeyword($args),
            'get_visitor_events'   => $this->callGetVisitorEvents($args),
            'get_purchase_journey' => $this->callGetPurchaseJourney($args),
            default                => throw new McpException(-32602, "Unknown tool: {$name}"),
        };

        // MCP tool result shape: {content: [{type: text, text: ...}], structuredContent: ..., isError: bool}.
        // Serialize the payload as pretty JSON for clients that only read `content`, and also expose
        // it as structuredContent for clients that can consume typed data directly.
        return [
            'content'           => [[
                'type' => 'text',
                'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            ]],
            'structuredContent' => $payload,
        ];
    }

    private function callListSites(): array
    {
        $rows = $this->sites->listForUser($this->context->userId(), all: $this->context->isSuperAdmin);

        // Site-scoped PAT: hide every site except the one the token is bound to.
        // Otherwise the token would leak the existence of sibling sites the
        // owner has access to via cookie.
        if ($this->context->tokenSiteId !== null) {
            $allowed = $this->context->tokenSiteId;
            $rows = array_values(array_filter($rows, static fn(array $r): bool => $r['id'] === $allowed));
        }

        return [
            'sites' => array_map(static fn(array $r): array => [
                'id'         => $r['id'],
                'guid'       => $r['guid'],
                'domain'     => $r['domain'],
                'name'       => $r['name'],
                'created_at' => $r['created_at'],
            ], $rows),
        ];
    }

    /** @param array<string,mixed> $args */
    private function callGetStats(array $args): array
    {
        $siteId = $this->requireStringArg($args, 'site_id');
        $range  = $this->pickRange($args);
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:stats');
        $userId = $this->context->userId();
        // A program that goes page by page needs every page, not the top 20 a human glance needs.
        $pagesLimit = isset($args['pages_limit']) ? (int) $args['pages_limit'] : 20;
        $pagesLimit = max(1, min(500, $pagesLimit));
        $sourcesLimit = isset($args['sources_limit']) ? (int) $args['sources_limit'] : 20;
        $sourcesLimit = max(1, min(500, $sourcesLimit));

        return [
            'site'                    => $siteId,
            'range'                   => $range,
            'generated_at'            => gmdate('c'),
            'headline'                => $this->dashboard->stats($userId, $range, $siteId),
            'top_events'              => $this->dashboard->topEvents($userId, $range, 50, $siteId),
            'top_sources'             => $this->dashboard->topSources($userId, $range, $sourcesLimit, $siteId),
            'top_pages'               => $this->dashboard->topPages($userId, $range, $pagesLimit, $siteId),
            'keywords'                => $this->dashboard->keywords($userId, $range, 50, $siteId),
            'conversions_by_keyword'  => $this->dashboard->conversionsByKeyword($userId, $range, ['purchase'], 50, $siteId),
            'cart_events'             => $this->dashboard->cartEvents($userId, $range, 200, $siteId),
            'cart_events_breakdown'   => $this->dashboard->cartEventsBreakdown($userId, $range, 200, $siteId),
        ];
    }

    /** @param array<string,mixed> $args */
    private function callGetEvents(array $args): array
    {
        $siteId = $this->requireStringArg($args, 'site_id');
        $range  = $this->pickRange($args);
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:events');

        $type  = isset($args['type']) && is_string($args['type']) && $args['type'] !== ''
            ? substr($args['type'], 0, 64)
            : null;
        $limit = isset($args['limit']) ? (int) $args['limit'] : 100;
        $limit = max(1, min(1000, $limit));

        $rows = $this->dashboard->recentEvents($this->context->userId(), $range, $type, $limit, $siteId);
        return [
            'site'   => $siteId,
            'range'  => $range,
            'type'   => $type,
            'events' => $rows,
        ];
    }

    /** @param array<string,mixed> $args */
    private function callEventsByKeyword(array $args): array
    {
        $siteId = $this->requireStringArg($args, 'site_id');
        $range  = $this->pickRange($args, '30d');
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:stats');

        $eventTypes = null;
        if (isset($args['event_types']) && is_array($args['event_types']) && count($args['event_types']) > 0) {
            $eventTypes = array_values(array_filter(
                $args['event_types'],
                static fn($t): bool => is_string($t) && $t !== ''
            ));
            if (count($eventTypes) === 0) $eventTypes = null;
        }

        $limit = isset($args['limit']) ? (int) $args['limit'] : 200;
        $limit = max(1, min(500, $limit));

        $rows = $this->dashboard->eventsByKeyword(
            $this->context->userId(),
            $range,
            $eventTypes,
            $limit,
            $siteId,
        );

        return [
            'site'         => $siteId,
            'range'        => $range,
            'event_types'  => $eventTypes,
            'rows'         => $rows,
        ];
    }

    /** @param array<string,mixed> $args */
    private function callGetVisitorEvents(array $args): array
    {
        $siteId       = $this->requireStringArg($args, 'site_id');
        $visitorToken = $this->requireStringArg($args, 'visitor_token');
        $range        = $this->pickRange($args, 'all');
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:events');

        // Defensive: visitor_token format mirrors what the collector writes
        // (alnum + dash + underscore, max 64 chars per the visitors.visitor_token column).
        if (strlen($visitorToken) > 64 || !preg_match('/^[a-zA-Z0-9_\-]+$/', $visitorToken)) {
            throw new McpException(-32602, 'visitor_token must be alphanumeric/dash/underscore, max 64 chars');
        }

        $limit = isset($args['limit']) ? (int) $args['limit'] : 500;
        $limit = max(1, min(500, $limit));

        $rows = $this->dashboard->visitorEvents(
            $this->context->userId(),
            $siteId,
            $visitorToken,
            $range,
            $limit,
        );

        return [
            'site'          => $siteId,
            'visitor_token' => $visitorToken,
            'range'         => $range,
            'events'        => $rows,
        ];
    }

    /** @param array<string,mixed> $args */
    private function callGetPurchaseJourney(array $args): array
    {
        $siteId  = $this->requireStringArg($args, 'site_id');
        $orderId = $this->requireStringArg($args, 'order_id');
        $this->requireSiteAccess($siteId);
        $this->requireScope('read:events');

        if (strlen($orderId) > 128) {
            throw new McpException(-32602, 'order_id must be at most 128 characters');
        }

        $journey = $this->dashboard->purchaseJourney(
            $this->context->userId(),
            $siteId,
            $orderId,
        );

        if ($journey === null) {
            return [
                'site'     => $siteId,
                'order_id' => $orderId,
                'found'    => false,
            ];
        }

        return [
            'site'          => $siteId,
            'order_id'      => $orderId,
            'found'         => true,
            'order'         => $journey['order'],
            'visitor_token' => $journey['visitor_token'],
            'events'        => $journey['events'],
        ];
    }

    private function requireSiteAccess(string $siteId): void
    {
        // Site-scoped PAT can only address the one site it was bound to,
        // even if the underlying user has access to more.
        if (!$this->context->tokenAllowsSite($siteId)) {
            throw new McpException(-32002, "Token is scoped to a different site and cannot access: {$siteId}");
        }
        if ($this->context->isSuperAdmin) return;
        if (!$this->sites->userHasAccess($this->context->userId(), $siteId)) {
            throw new McpException(-32002, "Site not found or access denied: {$siteId}");
        }
    }

    private function requireScope(string $scope): void
    {
        if (!$this->context->tokenHasScope($scope)) {
            throw new McpException(-32002, "Token lacks required scope: {$scope}");
        }
    }

    /** @param array<string,mixed> $args */
    private function requireStringArg(array $args, string $key): string
    {
        if (!isset($args[$key]) || !is_string($args[$key]) || $args[$key] === '') {
            throw new McpException(-32602, "Missing or invalid argument: {$key}");
        }
        return $args[$key];
    }

    /**
     * Validate the `range` argument. Accepts either a preset string
     * ("24h"|"7d"|"30d"|"all") or an explicit window {from, to} as YYYY-MM-DD
     * (both inclusive). Defaults to "7d" when omitted.
     *
     * @param array<string,mixed> $args
     * @return string|array{from:string,to:string}
     */
    private function pickRange(array $args, string $default = '7d'): string|array
    {
        $raw = $args['range'] ?? $default;
        try {
            return DashboardService::validateRange($raw);
        } catch (\InvalidArgumentException $e) {
            throw new McpException(-32602, $e->getMessage());
        }
    }

    /**
     * JSON Schema fragment for the `range` argument shared across tools.
     * @return array<string,mixed>
     */
    private static function rangeSchema(string $default): array
    {
        return [
            'description' => 'Time window. Either a preset string ("24h", "7d", "30d", "all") or an explicit object {"from":"YYYY-MM-DD","to":"YYYY-MM-DD"} where both endpoints are inclusive. For a single day use from=to. Default: "' . $default . '".',
            'default'     => $default,
            'oneOf'       => [
                [
                    'type' => 'string',
                    'enum' => ['24h', '7d', '30d', 'all'],
                ],
                [
                    'type'                 => 'object',
                    'required'             => ['from', 'to'],
                    'additionalProperties' => false,
                    'properties'           => [
                        'from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'Inclusive start date (YYYY-MM-DD).'],
                        'to'   => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'Inclusive end date (YYYY-MM-DD).'],
                    ],
                ],
            ],
        ];
    }

    private function sendJson(array $payload): void
    {
        header('Content-Type: application/json');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function sendError(?int $id, int $code, string $message): void
    {
        header('Content-Type: application/json');
        echo json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ]);
    }
}

final class McpException extends \RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
