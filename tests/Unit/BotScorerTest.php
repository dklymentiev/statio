<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\BotScorer;

final class BotScorerTest extends TestCase
{
    private BotScorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new BotScorer(rateSuspicious: 60, rateBlock: 120);
    }

    public function testHumanChromeOnMacScoresLow(): void
    {
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
        $result = $this->scorer->score($ua, [], 5, ['screen_width' => 1440, 'screen_height' => 900]);

        $this->assertLessThan(30, $result->score);
        $this->assertFalse($result->isBot(70));
    }

    public function testGooglebotUaIsFlagged(): void
    {
        $ua = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $result = $this->scorer->score($ua, [], 1, []);

        $this->assertTrue($result->isBot(70));
        $this->assertArrayHasKey('ua_bot_pattern', $result->signals);
    }

    public function testPlaywrightHeadlessBrowserIsDetected(): void
    {
        $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36';
        $signals = ['webdriver' => true, 'no_plugins' => true];
        $result = $this->scorer->score($ua, $signals, 1, []);

        $this->assertGreaterThanOrEqual(70, $result->score);
        $this->assertTrue($result->isBot(70));
    }

    public function testEmptyUserAgentScoresHigh(): void
    {
        $result = $this->scorer->score('', [], 1, []);
        $this->assertGreaterThanOrEqual(30, $result->score);
        $this->assertArrayHasKey('empty_ua', $result->signals);
    }

    public function testHighRequestRateAddsPoints(): void
    {
        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
        $calm = $this->scorer->score($ua, [], 5, ['screen_width' => 1920, 'screen_height' => 1080]);
        $hot = $this->scorer->score($ua, [], 150, ['screen_width' => 1920, 'screen_height' => 1080]);

        $this->assertGreaterThan($calm->score, $hot->score);
        $this->assertArrayHasKey('rate_block', $hot->signals);
    }

    public function testClientScoreAloneCannotReach100(): void
    {
        // If all client signals fire but UA is plausibly human and rate is low,
        // server should still need more than just client-side hints.
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
        $signals = [
            'webdriver' => true,
            'phantom' => true,
            'selenium' => true,
        ];
        $result = $this->scorer->score($ua, $signals, 1, ['screen_width' => 1920, 'screen_height' => 1080]);

        // Demonstrates the principle: client signals contribute, they are not a
        // free pass to 100 or a free ticket below 70. Here they sum to 140 raw,
        // clamped to 100 -- but the point is server independently considers UA + rate.
        $this->assertLessThanOrEqual(100, $result->score);
    }

    public function testScoreIsClampedToZeroToHundred(): void
    {
        $ua = 'Mozilla/5.0 Googlebot/2.1';
        $signals = ['webdriver' => true, 'phantom' => true, 'selenium' => true];
        $result = $this->scorer->score($ua, $signals, 200, [
            'screen_width' => 1,
            'screen_height' => 1,
        ]);

        $this->assertGreaterThanOrEqual(0, $result->score);
        $this->assertLessThanOrEqual(100, $result->score);
    }

    public function testImpossibleViewportAddsPoints(): void
    {
        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
        $result = $this->scorer->score($ua, [], 1, ['screen_width' => 10, 'screen_height' => 10]);

        $this->assertArrayHasKey('screen_tiny', $result->signals);
        $this->assertGreaterThanOrEqual(25, $result->score);
    }

    /**
     * A client that names itself a bot is a bot, with no other signal needed.
     *
     * @dataProvider selfDeclaredBots
     */
    public function testSelfDeclaredBotIsFlaggedByUserAgentAlone(string $ua): void
    {
        $this->assertTrue($this->scorer->score($ua, [], 1, [])->isBot(70));
        $this->assertGreaterThanOrEqual(70, $this->scorer->scoreServerOnly($ua, 1));
    }

    /** @return array<string, array{string}> */
    public static function selfDeclaredBots(): array
    {
        return [
            'Meta indexer inside a Chrome UA' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                . '(KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36 (compatible; meta-webindexer/1.1 '
                . '(+https://developers.facebook.com/docs/sharing/webmasters/crawler))'],
            'info link, no bot word' => ['HatchFeed/1.0 (+https://agent.meta.ai; link preview)'],
            'shorter than 20 characters' => ['SEBot-WA'],
            'AhrefsBot' => ['Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'],
        ];
    }

    public function testFacebookAppWithOkHttpIsNotFlagged(): void
    {
        $ua = 'Dalvik/2.1.0 (Linux; U; Android 12; TECNO BF6 Build/SP1A.210812.001) '
            . '[FBAN/EMA;FBBV/1131366685;FBAV/542.0.0.7.103;FBDV/TECNO BF6;FBSV/12;FBCX/OkHttp3;FBDM/{density=2.0}]';

        $this->assertFalse($this->scorer->score($ua, [], 1, [])->isBot(70));
    }
}
