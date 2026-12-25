<?php

declare(strict_types=1);

/**
 * Global view helpers. Included once from public/index.php before dispatch.
 * Kept as plain functions rather than classes so templates can call them
 * without imports.
 */

if (!function_exists('csrf_field')) {
    /**
     * Render a hidden input containing the current CSRF token. Put it inside
     * every <form method="post"> in dashboard and auth views.
     */
    function csrf_field(): string
    {
        $t = $GLOBALS['csrf_token'] ?? '';
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars((string) $t, ENT_QUOTES) . '">';
    }
}
