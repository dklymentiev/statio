<?php

declare(strict_types=1);

namespace Statio\Domain;

use MaxMind\Db\Reader;

/**
 * Country, region and city for a network address, read from a local MMDB file.
 *
 * Two things about this class are deliberate and load-bearing.
 *
 * It is fed the TRUNCATED address, never the visitor's own. `IpMasker` has
 * already zeroed the last octet of a v4 address and kept only the /48 of a v6
 * one, and that is what `sessions.ip_truncated` stores. A /24 and a /48 both
 * resolve to a city in practice, so nothing is gained by looking at the full
 * address and the privacy claim in the README stays literally true. What comes
 * back is therefore the network's city, not the visitor's, and the column
 * comments in migration 016 say so.
 *
 * It never throws. A missing, unreadable or corrupt database leaves every field
 * null and the caller carries on. Geo is decoration on a session row; losing it
 * must never be able to cost a pageview, and the resolver runs in a background
 * job precisely so that a bad file cannot reach the ingest path at all.
 */
final class GeoResolver
{
    private ?Reader $reader = null;

    /** Open is attempted once; a failure is remembered so we do not retry per row. */
    private bool $attempted = false;

    private ?string $failure = null;

    public function __construct(private readonly string $dbPath)
    {
    }

    /**
     * True when the database opened and lookups can be expected to work.
     * Callers use this to decide whether a run is worth starting at all.
     */
    public function isAvailable(): bool
    {
        $this->open();
        return $this->reader !== null;
    }

    /** Why the database is unavailable, for logging. Null when it is fine. */
    public function failure(): ?string
    {
        $this->open();
        return $this->failure;
    }

    /**
     * Age of the database file, for staleness reporting. DB-IP publishes
     * monthly, so anything past ~40 days means the refresh has stopped.
     */
    public function ageInDays(): ?int
    {
        $mtime = @filemtime($this->dbPath);
        if ($mtime === false) {
            return null;
        }
        return (int) floor((time() - $mtime) / 86400);
    }

    /**
     * @return array{country: ?string, region: ?string, city: ?string}
     */
    public function lookup(?string $network): array
    {
        $empty = ['country' => null, 'region' => null, 'city' => null];

        if ($network === null || $network === '') {
            return $empty;
        }

        $this->open();
        if ($this->reader === null) {
            return $empty;
        }

        try {
            $record = $this->reader->get($network);
        } catch (\Throwable) {
            // Malformed address, or a database that disagrees with the address
            // family. Neither is worth a log line per row.
            return $empty;
        }

        if (!is_array($record)) {
            return $empty;
        }

        return [
            'country' => $this->str($record['country']['iso_code'] ?? null, 2),
            'region'  => $this->str($record['subdivisions'][0]['names']['en'] ?? null, 128),
            'city'    => $this->str($record['city']['names']['en'] ?? null, 128),
        ];
    }

    private function open(): void
    {
        if ($this->attempted) {
            return;
        }
        $this->attempted = true;

        if (!is_file($this->dbPath) || !is_readable($this->dbPath)) {
            $this->failure = "database not found at {$this->dbPath}";
            return;
        }

        try {
            $this->reader = new Reader($this->dbPath);
        } catch (\Throwable $e) {
            $this->reader  = null;
            $this->failure = 'database unreadable: ' . $e->getMessage();
        }
    }

    /** Trim, bound, and turn an empty result into null so the column stays NULL. */
    private function str(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        return mb_substr($value, 0, $max);
    }
}
