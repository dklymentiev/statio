<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class PageviewRepository
{
    public function __construct(private readonly PDO $db) {}

    /**
     * @param array<string,mixed> $pv  Keys: session_id, site_id, url, url_path, url_query, title.
     */
    public function create(array $pv): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO statio.pageviews (
                session_id, site_id, url, url_path, url_query, title
             ) VALUES (
                :session_id, :site_id, :url, :url_path, :url_query, :title
             )
             RETURNING id'
        );
        $stmt->execute([
            'session_id' => $pv['session_id'],
            'site_id'    => $pv['site_id'],
            'url'        => $pv['url'],
            'url_path'   => $pv['url_path']  ?? null,
            'url_query'  => $pv['url_query'] ?? null,
            'title'      => $pv['title']     ?? null,
        ]);
        return (int) $stmt->fetchColumn();
    }
}
