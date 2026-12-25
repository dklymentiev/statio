<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\TokenGenerator;

final class TokenGeneratorTest extends TestCase
{
    public function testTokensAreUrlSafeBase64(): void
    {
        $g = new TokenGenerator();
        for ($i = 0; $i < 50; $i++) {
            $t = $g->generate();
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-]+$/', $t);
            $this->assertGreaterThanOrEqual(20, strlen($t));
        }
    }

    public function testTokensAreUnique(): void
    {
        $g = new TokenGenerator();
        $set = [];
        for ($i = 0; $i < 1000; $i++) {
            $set[$g->generate()] = true;
        }
        $this->assertCount(1000, $set);
    }

    public function testSiteGuidHasPrefix(): void
    {
        $g = new TokenGenerator();
        for ($i = 0; $i < 10; $i++) {
            $guid = $g->generateSiteGuid();
            $this->assertStringStartsWith('st_', $guid);
            $this->assertMatchesRegularExpression('/^st_[A-Za-z0-9_\-]+$/', $guid);
        }
    }
}
