<?php

declare(strict_types=1);

namespace Statio\Server\Middleware;

use Statio\Server\RequestContext;
use Statio\Services\AuthService;

/**
 * Reads the session cookie, resolves the user, attaches it to the context.
 * Does not require auth by itself -- guards on specific routes call
 * requireAuth() or requireSuperAdmin() explicitly.
 */
final class AuthMiddleware
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly RequestContext $context,
        private readonly ?string $superAdminEmail = null,
    ) {
    }

    public function handle(): void
    {
        $token = $_COOKIE[AuthService::COOKIE_NAME] ?? null;
        $user = $this->auth->currentUser($token);
        if ($user !== null) {
            $this->context->user = $user;
            if ($this->superAdminEmail !== null && strtolower($user['email']) === strtolower($this->superAdminEmail)) {
                $this->context->isSuperAdmin = true;
            }
        }
    }

    public function requireAuth(): void
    {
        if (!$this->context->isLoggedIn()) {
            header('Location: /login');
            exit;
        }
    }

    public function requireSuperAdmin(): void
    {
        $this->requireAuth();
        if (!$this->context->isSuperAdmin) {
            http_response_code(403);
            echo 'forbidden';
            exit;
        }
    }
}
