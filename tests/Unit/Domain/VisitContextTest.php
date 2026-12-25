<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\VisitContext;

#[CoversClass(VisitContext::class)]
final class VisitContextTest extends TestCase
{
    /** @return iterable<string, array{0:array<string,mixed>, 1:array{0:?string,1:?string,2:?string}}> */
    public static function payloads(): iterable
    {
        yield 'phone' => [['language' => 'en-US', 'timezone' => 'America/Chicago', 'screen_width' => 390], ['en-US', 'America/Chicago', 'small']];
        yield 'old name of a zone, script in a language' => [['language' => 'zh-hans-cn', 'timezone' => 'Asia/Calcutta', 'screen_width' => 768], ['zh-Hans-CN', 'Asia/Calcutta', 'medium']];
        yield 'laptop' => [['language' => 'UK', 'timezone' => 'UTC', 'screen_width' => 1280], ['uk', 'UTC', 'large']];
        yield 'big screen' => [['language' => 'es-419', 'screen_width' => 1920], ['es-419', null, 'wide']];
        yield 'nothing sent' => [[], [null, null, null]];
        yield 'nulls' => [['language' => null, 'timezone' => null, 'screen_width' => null], [null, null, null]];
        yield 'rubbish' => [['language' => '<script>', 'timezone' => 'Mars/Base', 'screen_width' => -5], [null, null, null]];
        yield 'wrong types' => [['language' => ['en'], 'timezone' => 7, 'screen_width' => '390'], [null, null, null]];
        yield 'too long' => [['language' => 'en-' . str_repeat('x', 300), 'timezone' => str_repeat('A', 300), 'screen_width' => 0], [null, null, null]];
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('payloads')]
    public function testFromPayload(array $payload, array $expected): void
    {
        self::assertSame($expected, array_values(VisitContext::fromPayload($payload)));
    }
}
