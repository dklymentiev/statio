<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Truncates IPv4 to /24 (last octet zeroed) and IPv6 to /48.
 * Pure, no I/O. Used to comply with privacy-first principle: we bucket
 * visitors geographically without identifying them individually.
 */
final class IpMasker
{
    /** Alias for maskIp, used by server-side tracking endpoints. */
    public function truncate(?string $ip): ?string { return $this->maskIp($ip); }

    public function maskIp(?string $ip): ?string
    {
        if (!$ip) {
            return null;
        }

        // IPv4
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $parts[3] = '0';
            return implode('.', $parts);
        }

        // IPv6 — keep /48 prefix
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin === false) {
                return null;
            }
            $truncated = substr($bin, 0, 6) . str_repeat("\0", 10);
            return inet_ntop($truncated) ?: null;
        }

        return null;
    }
}
