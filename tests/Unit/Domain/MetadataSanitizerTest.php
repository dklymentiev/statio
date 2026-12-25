<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use Statio\Domain\MetadataSanitizer;

final class MetadataSanitizerTest extends TestCase
{
    private MetadataSanitizer $s;

    protected function setUp(): void
    {
        $this->s = new MetadataSanitizer();
    }

    public function testEmptyInputReturnsEmptyAndNoWarnings(): void
    {
        $r = $this->s->sanitize([]);
        $this->assertSame([], $r['cleaned']);
        $this->assertSame([], $r['warnings']);
    }

    public function testCleanInputIsIdentity(): void
    {
        $in = [
            'category' => 'signup',
            'value'    => 49.99,
            'count'    => 3,
            'flag'     => true,
            'maybe'    => null,
        ];
        $r = $this->s->sanitize($in);
        $this->assertSame($in, $r['cleaned']);
        $this->assertSame([], $r['warnings']);
    }

    public function testPiiKeysDroppedAtRoot(): void
    {
        $r = $this->s->sanitize([
            'email'    => 'user@example.com',
            'phone'    => '+1-555-1212',
            'category' => 'signup',
        ]);
        $this->assertArrayNotHasKey('email', $r['cleaned']);
        $this->assertArrayNotHasKey('phone', $r['cleaned']);
        $this->assertSame('signup', $r['cleaned']['category']);
        $this->assertContains('pii_dropped:email', $r['warnings']);
        $this->assertContains('pii_dropped:phone', $r['warnings']);
    }

    public function testPiiKeysCaseInsensitive(): void
    {
        $r = $this->s->sanitize([
            'Email'   => 'a@b.c',
            'NAME'    => 'Alice',
            'Address' => '1 Main St',
        ]);
        $this->assertSame([], $r['cleaned']);
        $this->assertContains('pii_dropped:Email', $r['warnings']);
        $this->assertContains('pii_dropped:NAME', $r['warnings']);
        $this->assertContains('pii_dropped:Address', $r['warnings']);
    }

    public function testPiiKeysDroppedAtNestedLevel(): void
    {
        $r = $this->s->sanitize([
            'user' => [
                'id'    => 42,
                'email' => 'user@example.com',
                'meta'  => ['name' => 'Bob'],
            ],
        ]);
        $this->assertArrayNotHasKey('email', $r['cleaned']['user']);
        $this->assertArrayNotHasKey('name', $r['cleaned']['user']['meta']);
        $this->assertSame(42, $r['cleaned']['user']['id']);
        $this->assertContains('pii_dropped:user.email', $r['warnings']);
        $this->assertContains('pii_dropped:user.meta.name', $r['warnings']);
    }

    public function testLongStringTruncated(): void
    {
        $long = str_repeat('a', MetadataSanitizer::MAX_STRING_LEN + 100);
        $r = $this->s->sanitize(['note' => $long]);
        $this->assertSame(MetadataSanitizer::MAX_STRING_LEN, mb_strlen($r['cleaned']['note']));
        $this->assertContains('truncated:note', $r['warnings']);
    }

    public function testShortStringNotTruncated(): void
    {
        $r = $this->s->sanitize(['note' => 'hi']);
        $this->assertSame('hi', $r['cleaned']['note']);
        $this->assertSame([], $r['warnings']);
    }

    public function testNanFloatDropped(): void
    {
        $r = $this->s->sanitize(['ratio' => NAN, 'good' => 1.5]);
        $this->assertArrayNotHasKey('ratio', $r['cleaned']);
        $this->assertSame(1.5, $r['cleaned']['good']);
        $this->assertContains('nonfinite:ratio', $r['warnings']);
    }

    public function testInfFloatDropped(): void
    {
        $r = $this->s->sanitize(['x' => INF, 'y' => -INF]);
        $this->assertSame([], $r['cleaned']);
        $this->assertContains('nonfinite:x', $r['warnings']);
        $this->assertContains('nonfinite:y', $r['warnings']);
    }

    public function testKeyOverflowKeepsFirstNAndWarns(): void
    {
        $in = [];
        for ($i = 0; $i < MetadataSanitizer::MAX_KEYS + 10; $i++) {
            $in["k$i"] = $i;
        }
        $r = $this->s->sanitize($in);
        $this->assertCount(MetadataSanitizer::MAX_KEYS, $r['cleaned']);
        $this->assertArrayHasKey('k0', $r['cleaned']);
        $this->assertArrayHasKey('k' . (MetadataSanitizer::MAX_KEYS - 1), $r['cleaned']);
        $this->assertArrayNotHasKey('k' . MetadataSanitizer::MAX_KEYS, $r['cleaned']);
        $this->assertContains('key_overflow:<root>', $r['warnings']);
    }

    public function testDepthCappedSubtreeReplaced(): void
    {
        // Build nested arrays exceeding MAX_DEPTH.
        $deep = 'leaf';
        for ($i = 0; $i < MetadataSanitizer::MAX_DEPTH + 3; $i++) {
            $deep = ['n' => $deep];
        }
        $r = $this->s->sanitize(['top' => $deep]);

        // Walk down to the cap level and assert the sentinel.
        $cur = $r['cleaned']['top'];
        for ($i = 0; $i < MetadataSanitizer::MAX_DEPTH - 1; $i++) {
            $this->assertIsArray($cur);
            $cur = $cur['n'];
        }
        $this->assertIsArray($cur);
        $this->assertSame(['[depth_capped]'], $cur);
        $this->assertNotEmpty(array_filter(
            $r['warnings'],
            static fn (string $w): bool => str_starts_with($w, 'depth_capped:'),
        ));
    }

    public function testIntsBoolsNullsPassThrough(): void
    {
        $in = ['i' => 7, 'b' => false, 'n' => null];
        $r = $this->s->sanitize($in);
        $this->assertSame($in, $r['cleaned']);
        $this->assertSame([], $r['warnings']);
    }

    public function testDeeplyNestedPiiAndTruncationCombined(): void
    {
        $r = $this->s->sanitize([
            'order' => [
                'id'       => 'A-1',
                'customer' => [
                    'email' => 'leak@example.com',
                    'note'  => str_repeat('x', MetadataSanitizer::MAX_STRING_LEN + 5),
                ],
            ],
        ]);
        $this->assertArrayNotHasKey('email', $r['cleaned']['order']['customer']);
        $this->assertSame(
            MetadataSanitizer::MAX_STRING_LEN,
            mb_strlen($r['cleaned']['order']['customer']['note']),
        );
        $this->assertContains('pii_dropped:order.customer.email', $r['warnings']);
        $this->assertContains('truncated:order.customer.note', $r['warnings']);
    }
}
