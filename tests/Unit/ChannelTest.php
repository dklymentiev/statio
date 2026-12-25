<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\Channel;

final class ChannelTest extends TestCase
{
    /** @return iterable<array{0:string, 1:?string, 2:?string, 3:string}> source, medium, ad platform, "channel name" */
    public static function visits(): iterable
    {
        yield ['(direct)', null, null, 'direct Direct'];
        yield ['google.com', null, null, 'search Google'];
        yield ['www.google.co.uk', null, null, 'search Google'];
        yield ['google.com.hk', null, null, 'search Google'];
        yield ['com.google.android.googlequicksearchbox', null, null, 'search Google'];
        yield ['cn.bing.com', null, null, 'search Bing'];
        yield ['uk.search.yahoo.com', null, null, 'search Yahoo'];
        yield ['yandex.com.tr', null, null, 'search Yandex'];
        yield ['google', 'cpc', 'google_ads', 'ads Google'];
        yield ['facebook', 'paid', null, 'ads Facebook'];
        yield ['facebook', 'social', null, 'social Facebook'];
        yield ['l.instagram.com', null, null, 'social Instagram'];
        yield ['IG', 'social', null, 'social Instagram'];
        yield ['gemini.google.com', null, null, 'ai Gemini'];   // not Google search
        yield ['mail.google.com', null, null, 'email Gmail'];
        yield ['www.perplexity.ai', null, null, 'ai Perplexity'];
        yield ['l.meta.ai', null, null, 'ai Meta AI'];
        yield ['news', 'email', null, 'email news'];
        yield ['news', 'newsletter', null, 'email news'];
        yield ['krain', 'marketplace', null, 'referral krain'];
        yield ['www.example.org', null, null, 'referral example.org'];
        yield ['notgoogle.com', null, null, 'referral notgoogle.com'];
        yield ['google.com.evil.example', null, null, 'referral google.com.evil.example'];
        yield ['blog', 'loads', null, 'referral blog'];
    }

    #[DataProvider('visits')]
    public function testChannelAndName(string $source, ?string $medium, ?string $ad, string $expected): void
    {
        self::assertSame($expected, implode(' ', Channel::of($source, $medium, $ad)));
    }
}
