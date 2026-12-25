<?php

declare(strict_types=1);

namespace Statio\Services;

use Statio\Domain\TokenGenerator;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * Create/list/delete sites for the current user, and render the script snippet
 * they embed on their own pages.
 */
final class SiteManagementService
{
    public function __construct(
        private readonly SiteRepository $sites,
        private readonly TokenGenerator $tokens,
        private readonly Logger $logger,
        private readonly string $appUrl,
    ) {
    }

    /** @return array<int,array<string,mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->sites->listForUser($userId);
    }

    /**
     * Create a site owned by the user. Returns the created row (with fresh guid).
     * Domain must be a plausible hostname.
     *
     * @return array<string,mixed>
     */
    public function create(int $userId, string $domain, ?string $name): array
    {
        $domain = strtolower(trim($domain));
        if ($domain === '' || !preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/', $domain)) {
            throw new \InvalidArgumentException('invalid domain');
        }

        // Slug = domain normalized. Collision-safe suffix if already taken.
        $base = preg_replace('/[^a-z0-9]+/', '-', $domain) ?? 'site';
        $base = trim((string) $base, '-');
        $id = $base;
        $suffix = 0;
        while ($this->sites->findById($id) !== null) {
            $suffix++;
            $id = $base . '-' . $suffix;
        }

        $guid = $this->tokens->generateSiteGuid();
        $this->sites->create($id, $guid, $domain, $name, $userId);

        $this->logger->info('site.created', ['user_id' => $userId, 'site_id' => $id, 'domain' => $domain]);

        return $this->sites->findById($id) ?? [];
    }

    public function deleteOwned(int $userId, string $siteId): bool
    {
        return $this->sites->deleteOwnedBy($userId, $siteId);
    }

    public function scriptSnippet(string $siteGuid): string
    {
        $src = rtrim($this->appUrl, '/') . '/pixel.js?s=' . rawurlencode($siteGuid);
        return '<script async src="' . htmlspecialchars($src, ENT_QUOTES) . '"></script>';
    }
}
