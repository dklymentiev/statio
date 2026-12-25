<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Device, system, browser and in-app browser from a user agent. The one place with this rule.
 *
 * Known limits: an iPad presents itself as a Mac, and Brave as Chrome. Both stay what they say.
 */
final class Device
{
    /** Order matters: an app's browser also carries the names of Chrome or Safari. */
    private const APPS = [
        'Instagram' => '/Instagram/i',
        'Facebook'  => '/FBAN|FBAV|FB_IAB/',
        'LinkedIn'  => '/LinkedInApp/i',
        'TikTok'    => '/musical_ly|BytedanceWebview|TikTok/i',
        'Douyin'    => '/aweme/i',
        'Pinterest' => '/\[Pinterest|Pinterest for/i',
        'Snapchat'  => '/Snapchat/i',
        'X'         => '/Twitter for|TwitterAndroid/i',
        'WeChat'    => '/MicroMessenger/i',
        'Line'      => '#\bLine/#i',
        'Google'    => '#\bGSA/#',
    ];
    private const BROWSERS = [
        'Edge'       => '#\bEdg(e|A|iOS)?/#',
        'Opera'      => '#\b(OPR|OPT|OPX|Opera)/#',
        'Samsung'    => '#SamsungBrowser/#',
        'DuckDuckGo' => '#\bDdg/|DuckDuckGo/#',
        'Yandex'     => '#YaBrowser/#',
        'Firefox'    => '#Firefox/|FxiOS/#',
        'Chrome'     => '#Chrome/|CriOS/#',
        'Safari'     => '#Version/[\d.]+.*Safari/#',
    ];
    private const SYSTEMS = [
        'iOS'      => '/iPhone|iPad|iPod|FBSN\/iOS/',
        'Android'  => '/Android|FB4A/i',
        'Windows'  => '/Windows/',
        'macOS'    => '/Macintosh|Mac OS X/',
        'ChromeOS' => '/CrOS/',
        'Linux'    => '/Linux|X11/',
    ];

    /** @return array{device:?string, os:?string, browser:?string, app:?string} */
    public static function parse(?string $userAgent): array
    {
        $ua = (string) $userAgent;
        $os = self::first(self::SYSTEMS, $ua);
        return [
            'device'  => match (true) {
                $os === null                                                 => null,
                preg_match('/iPad|Tablet/i', $ua) === 1                      => 'tablet',
                $os === 'Android'                                            => preg_match('/Mobile|FB4A|Dalvik/', $ua) === 1 ? 'phone' : 'tablet',
                $os === 'iOS'                                                => 'phone',
                default                                                      => 'computer',
            },
            'os'      => $os,
            'browser' => self::first(self::BROWSERS, $ua),
            'app'     => self::first(self::APPS, $ua),
        ];
    }

    /** @param array<string,string> $rules */
    private static function first(array $rules, string $ua): ?string
    {
        foreach ($rules as $name => $pattern) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }
        return null;
    }
}
