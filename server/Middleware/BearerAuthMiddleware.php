<?php

declare(strict_types=1);

namespace Statio\Server\Middleware;

use Statio\Server\RequestContext;
use Statio\Storage\TokenRepository;
use Statio\Storage\UserRepository;

/**
 * Resolves `Authorization: Bearer stk_...` into a request context user.
 * Used on /api/v1/* routes where cookie-auth is inappropriate (CLI, scripts,
 * MCP bridges).
 *
 * On a bad or missing header, require() emits 401 and exits. Cookie sessions
 * are NOT consulted here -- these are distinct auth channels.
 */
final class BearerAuthMiddleware
{
    public function __construct(
        private readonly TokenRepository $tokens,
        private readonly UserRepository $users,
        private readonly RequestContext $context,
    ) {}

    public function require(): void
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+(stk_[a-f0-9]{8}_[a-f0-9]{32})$/', $header, $m)) {
            $this->deny('missing or malformed Authorization header');
        }
        $resolved = $this->tokens->resolveToken($m[1]);
        if ($resolved === null) {
            $this->deny('token invalid or revoked');
        }
        $user = $this->users->findById($resolved['user_id']);
        if ($user === null) {
            $this->deny('token user gone');
        }
        $this->context->user        = $user;
        $this->context->tokenSiteId = $resolved['site_id'];
        $this->context->tokenScopes = $resolved['scopes'];
    }

    private function deny(string $reason): void
    {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'unauthorized', 'reason' => $reason]);
        exit;
    }
}
