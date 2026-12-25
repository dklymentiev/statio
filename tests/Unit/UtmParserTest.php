<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\UtmParser;

final class UtmParserTest extends TestCase
{
    private UtmParser $parser;

    protected function setUp(): void
    {
        $this->parser = new UtmParser();
    }

    public function testParsesAllFiveUtmFields(): void
    {
        $url = 'https://example.com/?utm_source=twitter&utm_medium=social'
             . '&utm_campaign=spring&utm_term=kw&utm_content=banner';

        $result = $this->parser->parse($url);

        $this->assertSame('twitter', $result['source']);
        $this->assertSame('social',  $result['medium']);
        $this->assertSame('spring',  $result['campaign']);
        $this->assertSame('kw',      $result['term']);
        $this->assertSame('banner',  $result['content']);
    }

    public function testMissingParamsAreNull(): void
    {
        $result = $this->parser->parse('https://example.com/?utm_source=reddit');
        $this->assertSame('reddit', $result['source']);
        $this->assertNull($result['medium']);
        $this->assertNull($result['campaign']);
    }

    public function testNoQueryReturnsAllNull(): void
    {
        $result = $this->parser->parse('https://example.com/');
        foreach ($result as $v) {
            $this->assertNull($v);
        }
    }

    public function testNullInputReturnsAllNull(): void
    {
        $result = $this->parser->parse(null);
        foreach ($result as $v) {
            $this->assertNull($v);
        }
    }
}
