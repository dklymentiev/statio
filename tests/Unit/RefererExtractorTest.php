<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\RefererExtractor;

final class RefererExtractorTest extends TestCase
{
    private RefererExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new RefererExtractor();
    }

    public function testStripsWwwPrefix(): void
    {
        $this->assertSame('google.com', $this->extractor->extractDomain('https://www.google.com/search'));
    }

    public function testKeepsSubdomain(): void
    {
        $this->assertSame('news.ycombinator.com', $this->extractor->extractDomain('https://news.ycombinator.com/item?id=1'));
    }

    public function testLowercasesHost(): void
    {
        $this->assertSame('example.com', $this->extractor->extractDomain('https://EXAMPLE.com/page'));
    }

    public function testNullForEmpty(): void
    {
        $this->assertNull($this->extractor->extractDomain(null));
        $this->assertNull($this->extractor->extractDomain(''));
        $this->assertNull($this->extractor->extractDomain('-'));
    }

    public function testNullForGarbage(): void
    {
        $this->assertNull($this->extractor->extractDomain('not-a-url'));
    }
}
