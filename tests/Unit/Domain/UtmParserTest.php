<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\UtmParser;

#[CoversClass(UtmParser::class)]
final class UtmParserTest extends TestCase
{
    /** @return iterable<string, array{0:string, 1:string}> query, "source/medium/platform/click id type" */
    public static function links(): iterable
    {
        foreach ([
            ['fbclid=x', 'facebook/social/-/fbclid'],
            ['utm_source=ig&utm_medium=social&fbclid=x', 'ig/social/-/fbclid'],
            ['utm_source=facebook&utm_medium=paid&utm_campaign=c&fbclid=x', 'facebook/paid/meta_ads/fbclid'],
            ['utm_source=fb&utm_medium=Paid_Social&fbclid=x', 'fb/Paid_Social/meta_ads/fbclid'],
            ['utm_campaign=spring&fbclid=x', 'facebook/cpc/meta_ads/fbclid'],
            ['gclid=x', 'google/cpc/google_ads/gclid'],
            ['utm_source=mine&gclid=x', 'mine/cpc/google_ads/gclid'],
            ['gad_source=1', 'google/cpc/google_ads/-'],
            ['msclkid=x', 'bing/cpc/bing_ads/msclkid'],
            ['utm_source=news&utm_medium=email', 'news/email/-/-'],
            ['', '-/-/-/-'],
        ] as [$query, $expected]) {
            yield $query => [$query, $expected];
        }
    }

    #[DataProvider('links')]
    public function testSourceOfALink(string $query, string $expected): void
    {
        $r = (new UtmParser())->parse('https://shop.example/?' . $query);
        self::assertSame($expected, implode('/', array_map(fn(?string $v): string => $v ?? '-', [$r['source'], $r['medium'], $r['ad_platform'], $r['click_id_type']])));
    }
}
