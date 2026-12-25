<?php

declare(strict_types=1);

namespace Statio\Support;

final class Csv
{
    /** Anyone can fill in a form, and a spreadsheet runs a cell that begins like a formula. A phone number may keep its plus. Some countries part cells with a semicolon. */
    public static function cell(mixed $v): string
    {
        return preg_match('/(?:^|;)[=+\-@\t\r]/', (string) $v) && !preg_match('/^\+?[\d\s().\-]+$/', (string) $v) ? "'" . $v : (string) $v;
    }
}
