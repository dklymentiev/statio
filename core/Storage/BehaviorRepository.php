<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class BehaviorRepository
{
    /** Totals that only grow while the page is open: beacons may arrive out of order. */
    private const TOTALS = [
        'scroll_depth', 'scroll_direction_changes', 'mouse_distance_px', 'mouse_direction_changes',
        'clicks', 'keystrokes', 'touches', 'synthetic_events', 'engaged_time_ms', 'time_on_page_ms',
    ];
    /** Known once and for all, or a plain latest value. */
    private const VALUES = [
        'mouse_straight_line_ratio', 'time_to_first_move_ms', 'time_to_first_click_ms', 'time_to_first_scroll_ms', 'load_ms',
    ];

    public function __construct(private readonly PDO $db) {}

    /**
     * One row per page load. A beacon without a page_key comes from a pixel older than 0.19.0,
     * which reports once, and is simply stored.
     *
     * @param array<string,mixed> $b session_id, pageview_id, site_id, page_key, and the numbers
     */
    public function save(array $b): void
    {
        $b['engaged_time_ms'] = $b['active_ms'] ?? null;
        $numbers = array_intersect_key($b, array_flip([...self::TOTALS, ...self::VALUES]));

        $this->db->beginTransaction();
        try {
            if ($b['page_key'] === null || !$this->update($b, $numbers)) {
                $row = $numbers + ['session_id' => $b['session_id'], 'pageview_id' => $b['pageview_id'], 'site_id' => $b['site_id'], 'page_key' => $b['page_key']];
                $this->db->prepare(
                    'INSERT INTO statio.behavior (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')'
                )->execute($row);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @param array<string,?int> $numbers */
    private function update(array $b, array $numbers): bool
    {
        // Leaving a page fires two events at once; the partitioned table cannot hold a unique key
        // without its timestamp, so the lock is what keeps the pair from making two rows.
        $this->db->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))')->execute(['k' => $b['session_id'] . '/' . $b['page_key']]);
        $set = [];
        foreach (array_keys($numbers) as $column) {
            $set[] = in_array($column, self::TOTALS, true) ? "{$column} = GREATEST({$column}, :{$column})" : "{$column} = COALESCE(:{$column}, {$column})";
        }
        $stmt = $this->db->prepare('UPDATE statio.behavior SET ' . implode(', ', $set) . ' WHERE session_id = :session_id AND page_key = :page_key');
        $stmt->execute($numbers + ['session_id' => $b['session_id'], 'page_key' => $b['page_key']]);
        return $stmt->rowCount() > 0;
    }
}
