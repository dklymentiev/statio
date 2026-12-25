<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Extracts the domain (host) from a referer URL, stripping leading `www.`.
 * Returns null for empty, internal, or unparseable referers.
 */
final class RefererExtractor
{
    public function extractDomain(?string $referer): ?string
    {
        if ($referer === null || $referer === '' || $referer === '-') {
            return null;
        }

        $host = parse_url($referer, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host);
        return preg_replace('/^www\./', '', $host);
    }
}
