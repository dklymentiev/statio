<?php

declare(strict_types=1);

namespace Statio\Support;

/**
 * What a guest (an outsider with read-only access to one site) gets to see.
 *
 * Two independent locks. SiteRepository leaves guest sites out of every access
 * check unless a page asks for them, so data stays closed on any page that was
 * not opened on purpose. This class closes the addresses themselves.
 */
final class GuestAccess
{
    /** The only dashboard pages open to guests: totals, no single visitor or person. */
    public const PAGES = ['/dashboard', '/dashboard/pages', '/dashboard/sources', '/dashboard/audience',
        '/app', '/app/settings', ...self::DATA];
    private const DATA = ['/app/data/sites', '/app/data/overview', '/app/data/pages', '/app/data/pageDays', '/app/data/sources', '/app/data/countries'];
    private const RESULTS = ['order', 'signup', 'lead', 'contact', 'money'];

    private const CLOSED = ['/app', '/dashboard', '/sites', '/account/tokens', '/admin'];

    /** May a guest read this report of the admin? */
    public static function reads(string $report): bool
    {
        return in_array('/app/data/' . $report, self::DATA, true);
    }

    /** Leaves people, visits and pages in a report of the admin; every result and all money become nothing.
     *  A visit of unknown origin is an order or a lead a server reported, so it goes too. */
    public static function totals(array $data): array
    {
        foreach ($data as $key => &$value) {
            $value = match (true) {
                in_array($key, self::RESULTS, true) => is_array($value) ? [0, 0] : 0,
                $key === 'main' => null,
                $key === 'campaigns' => [],
                $key === 'got' => array_fill(0, count($value), 0),
                $key === 'changes' => array_values(array_filter($value, static fn(array $c): bool => $c['of'] === 'people' && $c['name'] !== 'Unknown')),
                $key === 'channels', $key === 'domains' => self::totals(array_values(array_filter($value, static fn(array $c): bool => $c['channel'] !== 'unknown'))),
                is_array($value) => self::totals($value),
                default => $value,
            };
        }
        return $data;
    }

    public static function blocks(string $path): bool
    {
        if (in_array($path, self::PAGES, true)) return false;
        foreach (self::CLOSED as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) return true;
        }
        return false;
    }

    /**
     * Drop events and conversions from the data itself: the views also print it
     * as JSON for the charts, so hiding a column would not be enough.
     *
     * @param array<string,mixed> $data what the page loader returned
     * @return array<string,mixed>
     */
    public static function strip(array $data): array
    {
        foreach ($data['rows'] ?? [] as $i => $row) {
            unset(
                $row['events'], $row['active_sessions'], $row['active_pct'],
                $row['conversions'], $row['converting_sessions'], $row['conversion_pct'],
            );
            $data['rows'][$i] = $row;
        }
        foreach ($data['pages']['rows'] ?? [] as $i => $row) {
            $data['pages']['rows'][$i]['events'] = [];
        }
        return $data;
    }
}
