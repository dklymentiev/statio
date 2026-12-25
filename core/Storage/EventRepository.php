<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class EventRepository
{
    public function __construct(private readonly PDO $db) {}

    /**
     * @param array<string,mixed> $e  Keys: session_id, pageview_id?, site_id,
     *   event_type, event_category?, event_action?, event_label?, event_value?, metadata?.
     */
    public function create(array $e): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.events (
                session_id, pageview_id, site_id,
                event_type, event_category, event_action, event_label, event_value, metadata
             ) VALUES (
                :session_id, :pageview_id, :site_id,
                :event_type, :event_category, :event_action, :event_label, :event_value, :metadata
             )
             RETURNING id'
        );
        $stmt->execute([
            'session_id'     => $e['session_id'],
            'pageview_id'    => $e['pageview_id']    ?? null,
            'site_id'        => $e['site_id'],
            'event_type'     => $e['event_type'],
            'event_category' => $e['event_category'] ?? null,
            'event_action'   => $e['event_action']   ?? null,
            'event_label'    => $e['event_label']    ?? null,
            'event_value'    => $e['event_value']    ?? null,
            'metadata'       => isset($e['metadata']) ? json_encode($e['metadata']) : null,
        ]);
        return (int) $stmt->fetchColumn();
    }
}
