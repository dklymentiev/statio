<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * The address of the visitor. A header is only as good as whoever wrote it, so the first question is
 * who connected to us from outside:
 *
 *   - our own proxy (loopback, docker, a private network) appends the address it saw to
 *     X-Forwarded-For, so that is the rightmost public one there; what stands to the left of it, the
 *     visitor may have sent;
 *   - CF-Connecting-IP counts only when the one who connected is Cloudflare. Sent past Cloudflare,
 *     straight to the server, it is whatever the sender likes.
 *
 * Reads $_SERVER directly, so that index.php and t.php can both call it.
 */
final class ClientIp
{
    private const OWN = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7'];

    /** https://www.cloudflare.com/ips-v4 and ips-v6, read on 2026-12-25. */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
        '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** '0.0.0.0' when nobody connected, as in the command line. */
    public static function resolve(): string
    {
        $peer = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($peer === '') return '0.0.0.0';

        $cloudflare = self::address($_SERVER['HTTP_CF_CONNECTING_IP'] ?? null);
        if (self::isIn($peer, self::OWN)) {
            $seen = null;
            foreach (array_reverse(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))) as $hop) {
                $hop = self::address($hop);
                if ($hop !== null && !self::isIn($hop, self::OWN)) {
                    $seen = $hop;
                    break;
                }
            }
            $seen ??= self::address($_SERVER['HTTP_X_REAL_IP'] ?? null);
            if ($seen === null) return $cloudflare ?? $peer;
            $peer = $seen;
        }

        return $cloudflare !== null && self::isIn($peer, self::CLOUDFLARE) ? $cloudflare : $peer;
    }

    private static function address(mixed $value): ?string
    {
        return filter_var(trim((string) $value), FILTER_VALIDATE_IP) ?: null;
    }

    /** @param list<string> $networks */
    private static function isIn(string $address, array $networks): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) return false;
        foreach ($networks as $network) {
            [$base, $bits] = explode('/', $network);
            $base = (string) inet_pton($base);
            if (strlen($base) !== strlen($packed)) continue;
            $whole = intdiv((int) $bits, 8);
            $mask = chr(0xFF << (8 - (int) $bits % 8) & 0xFF);
            if (strncmp($packed, $base, $whole) === 0 && ((int) $bits % 8 === 0 || ($packed[$whole] & $mask) === ($base[$whole] & $mask))) return true;
        }
        return false;
    }
}
