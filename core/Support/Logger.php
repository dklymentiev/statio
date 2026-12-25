<?php

declare(strict_types=1);

namespace Statio\Support;

/**
 * Minimal structured JSON logger.
 *
 * Writes one JSON object per line to STDERR (captured by the container runtime)
 * or to a file path. No levels filtering -- production can pipe through the
 * container's log driver.
 */
final class Logger
{
    public function __construct(
        private readonly string $sink = 'php://stderr',
    ) {
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->write('warn', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * Short SHA-256 fingerprint of an email (or any PII string), for log
     * context fields. Keeps events correlatable across lines without
     * leaking the raw identifier into stdout/stderr sinks that might be
     * shipped to an external log aggregator.
     *
     * Returns first 16 hex chars -- 64 bits of entropy, collision-safe
     * at realistic user scales while keeping log lines readable.
     */
    public static function hashPii(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return substr(hash('sha256', strtolower(trim($value))), 0, 16);
    }

    private function write(string $level, string $message, array $context): void
    {
        $payload = [
            'ts'      => (new \DateTimeImmutable())->format('c'),
            'level'   => $level,
            'message' => $message,
        ];
        if ($context !== []) {
            $payload['context'] = $context;
        }

        $line = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        $h = @fopen($this->sink, 'a');
        if ($h) {
            @fwrite($h, $line);
            @fclose($h);
        } else {
            error_log(rtrim($line, "\n"));
        }
    }
}
