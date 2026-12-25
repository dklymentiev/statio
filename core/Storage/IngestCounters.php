<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

/**
 * Per-site day/hour buckets of ingest events + revenue. Used to enforce
 * blast-radius caps: a leaked api_secret can only inflict limited damage
 * within 24h because both event count and revenue sum have ceilings.
 *
 * Bucket keys are fixed strings so a single query reads/writes each
 * bucket. Day/hour buckets are tracked separately; the service consults
 * both on every accept.
 */
final class IngestCounters
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Who the count is about. Anybody may send to the open endpoints, so what comes there must not
     * use up the day or the hour of an order or of a signed server event.
     */
    public const SIGNED = '';
    public const PIXEL  = 'pixel:';

    private static function dayKey(?int $ts = null): string
    {
        return 'day:' . gmdate('Y-m-d', $ts ?? time());
    }

    private static function hourKey(?int $ts = null): string
    {
        return 'hour:' . gmdate('Y-m-d\TH', $ts ?? time());
    }

    /**
     * Atomic increment + return new counts for the given site in today's
     * bucket AND this hour's bucket. Revenue is in integer cents; pass 0
     * for events that don't carry revenue.
     *
     * @return array{events_today:int, revenue_this_hour_cents:int}
     */
    public function bump(string $siteId, int $revenueCents, string $lane = self::SIGNED): array
    {
        $this->db->beginTransaction();
        try {
            $day = $lane . self::dayKey();
            $stmt = $this->db->prepare(
                'INSERT INTO statio.ingest_counters (site_id, bucket_key, events_count, revenue_cents)
                 VALUES (:s, :b, 1, 0)
                 ON CONFLICT (site_id, bucket_key)
                 DO UPDATE SET events_count = statio.ingest_counters.events_count + 1,
                               updated_at = NOW()
                 RETURNING events_count'
            );
            $stmt->execute(['s' => $siteId, 'b' => $day]);
            $eventsToday = (int) $stmt->fetchColumn();

            $hour = $lane . self::hourKey();
            $stmt = $this->db->prepare(
                'INSERT INTO statio.ingest_counters (site_id, bucket_key, events_count, revenue_cents)
                 VALUES (:s, :b, 0, :r)
                 ON CONFLICT (site_id, bucket_key)
                 DO UPDATE SET revenue_cents = statio.ingest_counters.revenue_cents + :r,
                               updated_at = NOW()
                 RETURNING revenue_cents'
            );
            $stmt->execute(['s' => $siteId, 'b' => $hour, 'r' => $revenueCents]);
            $revenueThisHour = (int) $stmt->fetchColumn();

            $this->db->commit();
            return [
                'events_today'           => $eventsToday,
                'revenue_this_hour_cents' => $revenueThisHour,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Read-only: what's the current count without incrementing? Used
     * by the service for a pre-check so we can reject BEFORE bumping
     * (so a reject doesn't eat budget from a legitimate caller later
     * the same minute).
     *
     * @return array{events_today:int, revenue_this_hour_cents:int}
     */
    public function peek(string $siteId, string $lane = self::SIGNED): array
    {
        $stmt = $this->db->prepare(
            'SELECT bucket_key, events_count, revenue_cents
               FROM statio.ingest_counters
              WHERE site_id = :s
                AND bucket_key IN (:day, :hour)'
        );
        $stmt->execute([
            's'    => $siteId,
            'day'  => $lane . self::dayKey(),
            'hour' => $lane . self::hourKey(),
        ]);
        $events = 0;
        $revenue = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (str_starts_with($row['bucket_key'], $lane . 'day:'))   $events  = (int) $row['events_count'];
            if (str_starts_with($row['bucket_key'], $lane . 'hour:'))  $revenue = (int) $row['revenue_cents'];
        }
        return ['events_today' => $events, 'revenue_this_hour_cents' => $revenue];
    }

    /** Cron: prune rows older than N days. */
    public function cleanOlderThan(int $days = 45): int
    {
        $stmt = $this->db->prepare(
            "DELETE FROM statio.ingest_counters
              WHERE updated_at < NOW() - (:d || ' days')::interval"
        );
        $stmt->execute(['d' => $days]);
        return $stmt->rowCount();
    }
}
