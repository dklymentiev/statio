<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Support\Csv;

#[CoversClass(Csv::class)]
final class CsvTest extends TestCase
{
    public function testACellNeverStartsAFormula(): void
    {
        foreach (['=1+1', '@x', '-1+cmd', 'hello;=1+1'] as $bad) self::assertSame("'" . $bad, Csv::cell($bad));
        foreach (['+1 312 555 0100', 'a = b; c', 'x@example.com', ''] as $good) self::assertSame($good, Csv::cell($good));
    }
}
