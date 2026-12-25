<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Cryptographically secure random-token generator. Used for:
 *   - magic-link tokens (email-borne, one-time)
 *   - auth session tokens (cookie-bound)
 *   - site GUIDs (publicly embedded in pixel.js)
 *
 * All tokens are URL-safe base64 (no padding, a-z A-Z 0-9 - _).
 */
final class TokenGenerator
{
    /** Default 32 bytes -> 43 chars after base64url. */
    public function generate(int $bytes = 32): string
    {
        $raw = random_bytes($bytes);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Site GUID: prefixed + shorter, easier to paste in HTML.
     * "st_" prefix makes them recognizable in logs.
     */
    public function generateSiteGuid(): string
    {
        return 'st_' . $this->generate(12);
    }
}
