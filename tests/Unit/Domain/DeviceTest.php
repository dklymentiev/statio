<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\Device;

/** The user agents are common ones, plus the in-app browsers. */
#[CoversClass(Device::class)]
final class DeviceTest extends TestCase
{
    /** @return iterable<string, array{0:string, 1:string}> "device/os/browser/app", user agent */
    public static function agents(): iterable
    {
        $ios = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) ';
        $win = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) ';
        $mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/';
        $droid = 'Mozilla/5.0 (Linux; Android 16; SM-S711U Build/BP4A.251205.006; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/158.0.8127.85 Mobile Safari/537.36';
        foreach ([
            ['phone/iOS/Safari/-', $ios . 'Version/27.2 Mobile/15E148 Safari/604.1'],
            ['phone/iOS/Chrome/-', $ios . 'CriOS/159.0.8154.57 Mobile/15E148 Safari/604.1'],
            ['phone/iOS/Firefox/-', $ios . 'FxiOS/162.0 Mobile/15E148 Safari/605.1.15'],
            ['phone/iOS/DuckDuckGo/-', $ios . 'Version/27.2 Mobile/15E148 Safari/604.1 Ddg/27.2'],
            ['phone/iOS/-/-', $ios . 'Mobile/15E148'],
            ['phone/iOS/-/Google', $ios . 'GSA/451.3.1037362368 Mobile/15E148 Safari/604.1'],
            ['phone/iOS/-/Instagram', $ios . 'Mobile/24B156 Instagram 457.0.0.34.70 (iPhone19,2; iOS 27_2_1; en_US) Safari/604.1'],
            ['phone/iOS/-/Facebook', $ios . 'Mobile/22H390 Safari/604.1 [FBAN/FBIOS;FBAV/588.1.0.66.71;FBDV/iPhone11,8;FBSN/iOS]'],
            ['phone/iOS/-/LinkedIn', $ios . 'Mobile/15E148 [LinkedInApp]/9.32.5910'],
            ['phone/iOS/-/X', $ios . 'Mobile/24C5049f Twitter for iPhone/12.46.1'],
            ['phone/iOS/-/Line', $ios . 'Mobile/15E148 Safari Line/26.19.0'],
            ['phone/iOS/-/Snapchat', $ios . 'Version/26.5 Mobile/15E148 Snapchat/14.25.0.48 (like Safari/8624.2.5.10.4, panda)', 'Safari'],
            ['tablet/iOS/Safari/-', 'Mozilla/5.0 (iPad; CPU OS 16_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.6 Mobile/15E148 Safari/604.1'],
            ['computer/Windows/Chrome/-', $win . 'Chrome/158.0.0.0 Safari/537.36'],
            ['computer/Windows/Edge/-', $win . 'Chrome/158.0.0.0 Safari/537.36 Edg/158.0.0.0'],
            ['computer/Windows/Opera/-', $win . 'Chrome/158.0.0.0 Safari/537.36 OPR/142.0.0.0'],
            ['computer/Windows/Firefox/-', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:160.0) Gecko/20100101 Firefox/160.0'],
            ['computer/macOS/Safari/-', $mac . '605.1.15 (KHTML, like Gecko) Version/27.2 Safari/605.1.15'],
            ['computer/macOS/Chrome/-', $mac . '537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36'],
            ['computer/Linux/Chrome/-', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36'],
            ['computer/ChromeOS/Chrome/-', 'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36'],
            ['phone/Android/Chrome/-', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36'],
            ['tablet/Android/Chrome/-', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36'],
            ['phone/Android/Samsung/-', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/30.0 Chrome/143.0.0.0 Mobile Safari/537.36'],
            ['phone/Android/Chrome/Facebook', $droid . ' [FB_IAB/FB4A;FBAV/589.0.0.103.55;IABMV/1;]'],
            ['phone/Android/Chrome/Douyin', $droid . '  aweme_230400 JsSdk/1.0 NetType/WIFI AppName/aweme'],
            ['phone/Android/-/Facebook', '[FBAN/FB4A;FBAV/588.0.0.42.55;FBMF/samsung;FBPN/com.facebook.katana;FBDV/SM-S942U]'],
            ['-/-/-/-', 'curl/8.5.0'],
            ['-/-/-/-', ''],
        ] as $case) {
            [$expected, $ua] = $case;
            // Snapchat keeps Safari's own words in its user agent.
            yield $expected . ' ' . substr($ua, -40) => [isset($case[2]) ? str_replace('/-/', "/{$case[2]}/", $expected) : $expected, $ua];
        }
    }

    #[DataProvider('agents')]
    public function testParse(string $expected, string $ua): void
    {
        self::assertSame($expected, implode('/', array_map(fn(?string $v): string => $v ?? '-', Device::parse($ua))));
    }
}
