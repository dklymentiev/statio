<?php

declare(strict_types=1);

namespace Statio\Server;

/**
 * Shared, request-scoped state. Set by middleware, read by controllers.
 */
final class RequestContext
{
    public ?array $user = null;
    public bool $isSuperAdmin = false;

    /** Account made by a guest invite, with no site of its own. See GuestAccess. */
    public bool $isGuestOnly = false;

    /**
     * Site this request is constrained to, if the caller authenticated with a
     * site-scoped PAT. NULL means the user's full site set applies (cookie
     * sessions and unscoped PATs).
     */
    public ?string $tokenSiteId = null;

    /**
     * Permission scopes granted by the PAT. Empty for cookie sessions, which
     * are full-access for the logged-in user.
     *
     * @var list<string>
     */
    public array $tokenScopes = [];

    public function isLoggedIn(): bool
    {
        return $this->user !== null;
    }

    public function userId(): ?int
    {
        return $this->user !== null ? (int) $this->user['id'] : null;
    }

    /**
     * True when the request is authenticated via a PAT (vs cookie session).
     */
    public function isTokenAuth(): bool
    {
        return $this->tokenScopes !== [];
    }

    /**
     * Reject the request if the PAT is scoped to a different site than $siteId.
     * Cookie sessions and unscoped tokens pass through.
     */
    public function tokenAllowsSite(string $siteId): bool
    {
        return $this->tokenSiteId === null || $this->tokenSiteId === $siteId;
    }

    /**
     * Check whether the PAT has a given scope. Cookie sessions return true
     * (full access). PATs without the explicit scope return false.
     */
    public function tokenHasScope(string $scope): bool
    {
        if (!$this->isTokenAuth()) return true;
        return in_array($scope, $this->tokenScopes, true);
    }
}
