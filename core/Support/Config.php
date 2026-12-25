<?php

declare(strict_types=1);

namespace Statio\Support;

/**
 * Thin wrapper over $_ENV / getenv, with typed accessors and fail-fast for
 * required keys. Loaded once from .env at bootstrap.
 */
final class Config
{
    /** @var array<string,string> */
    private array $values;

    /** @param array<string,string> $values */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function fromEnv(?string $envFile = null): self
    {
        $values = [];
        if ($envFile !== null && is_readable($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) continue;
                $eq = strpos($line, '=');
                if ($eq === false) continue;
                $k = trim(substr($line, 0, $eq));
                $v = trim(substr($line, $eq + 1), " \t\n\r\0\x0B\"'");
                $values[$k] = $v;
            }
        }
        foreach ($_ENV as $k => $v) {
            if (is_string($v)) $values[$k] = $v;
        }
        return new self($values);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->values[$key] ?? $default;
    }

    public function required(string $key): string
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') {
            throw new \RuntimeException("Missing required config key: {$key}");
        }
        return $v;
    }

    /**
     * Returns APP_KEY with a hard floor of 32 bytes. Used as the pepper for
     * personal-access-token hashing and as the HMAC key for short-lived signed
     * cookies. A weak key compromises every token issued under it, so we fail
     * fast instead of falling back to a known literal.
     */
    public function appKey(): string
    {
        $v = $this->required('APP_KEY');
        if (strlen($v) < 32) {
            throw new \RuntimeException(
                'APP_KEY must be at least 32 bytes; generate one with `openssl rand -hex 32`'
            );
        }
        return $v;
    }

    public function int(string $key, int $default): int
    {
        $v = $this->values[$key] ?? null;
        return $v === null || $v === '' ? $default : (int) $v;
    }

    public function bool(string $key, bool $default): bool
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') return $default;
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }
}
