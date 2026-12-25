<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Strips and truncates user-supplied JSONB metadata coming from the
 * anonymous pixel path (CollectService::recordEvent).
 *
 * IngestService rejects on violation -- it's the authenticated server-
 * to-server endpoint where the customer controls the schema and a 400
 * is correct feedback. The pixel path is anonymous public; a strict
 * reject would silently break customer sites mid-prod (the pixel
 * doesn't surface response errors). Strategy here is strip + warn:
 * the bad shape never reaches the DB, but the request still records
 * the event minus offending fields.
 *
 * Limits mirror IngestService::MAX_* so both code paths converge on the
 * same taxonomy of "what we will and won't store."
 */
final class MetadataSanitizer
{
    public const MAX_DEPTH       = 5;
    public const MAX_KEYS        = 50;
    public const MAX_STRING_LEN  = 1024;

    private const RESERVED_PII_KEYS = ['email', 'name', 'phone', 'address'];

    private const DEPTH_SENTINEL = '[depth_capped]';

    /**
     * @param array<mixed,mixed> $metadata
     * @return array{cleaned: array<mixed,mixed>, warnings: list<string>}
     */
    public function sanitize(array $metadata): array
    {
        $warnings = [];
        $cleaned  = $this->walk($metadata, '', 0, $warnings);
        return ['cleaned' => $cleaned, 'warnings' => $warnings];
    }

    /**
     * @param array<mixed,mixed>   $node
     * @param list<string>         $warnings  by-ref
     * @return array<mixed,mixed>
     */
    private function walk(array $node, string $path, int $depth, array &$warnings): array
    {
        if ($depth >= self::MAX_DEPTH) {
            $warnings[] = 'depth_capped:' . ($path === '' ? '<root>' : $path);
            return [self::DEPTH_SENTINEL];
        }

        $out  = [];
        $kept = 0;
        $overflowed = false;

        foreach ($node as $key => $value) {
            $childPath = $this->joinPath($path, $key);

            if (is_string($key) && in_array(strtolower($key), self::RESERVED_PII_KEYS, true)) {
                $warnings[] = 'pii_dropped:' . $childPath;
                continue;
            }

            if ($kept >= self::MAX_KEYS) {
                $overflowed = true;
                continue;
            }

            if (is_string($value)) {
                if (mb_strlen($value) > self::MAX_STRING_LEN) {
                    $warnings[] = 'truncated:' . $childPath;
                    $value = mb_substr($value, 0, self::MAX_STRING_LEN);
                }
                $out[$key] = $value;
                $kept++;
            } elseif (is_float($value)) {
                if (!is_finite($value)) {
                    $warnings[] = 'nonfinite:' . $childPath;
                    continue;
                }
                $out[$key] = $value;
                $kept++;
            } elseif (is_array($value)) {
                $out[$key] = $this->walk($value, $childPath, $depth + 1, $warnings);
                $kept++;
            } else {
                // int, bool, null -- pass through unchanged.
                $out[$key] = $value;
                $kept++;
            }
        }

        if ($overflowed) {
            $warnings[] = 'key_overflow:' . ($path === '' ? '<root>' : $path);
        }

        return $out;
    }

    private function joinPath(string $parent, mixed $key): string
    {
        $segment = is_string($key) ? $key : (string) $key;
        return $parent === '' ? $segment : $parent . '.' . $segment;
    }
}
