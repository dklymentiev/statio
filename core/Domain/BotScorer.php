<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Server-side bot scoring. Never trusts a client-supplied score blindly —
 * the client signals are inputs, and the server re-computes the verdict
 * plus its own independent heuristics (UA, IP rate, impossible viewports).
 *
 * Returns 0-100, where higher = more likely bot.
 * Pure function, no I/O. Deterministic for given inputs.
 */
final class BotScorer
{
    /**
     * User-agent substrings by which a client says it is not a person.
     * Case-insensitive match on the full UA string. A match alone is the
     * verdict (100 points): at 50 with a threshold of 70 every polite crawler
     * was counted as a visitor.
     * '+http' is the crawler convention of linking to its own info page;
     * browsers never send it.
     */
    private const BOT_UA_PATTERNS = [
        '+http', 'bot', 'crawl', 'spider', 'scrape', 'wget', 'curl/',
        'python-requests', 'python-urllib', 'go-http-client',
        'java/', 'httpclient', 'headless', 'phantomjs',
        'puppeteer', 'playwright', 'selenium', 'webdriver',
        'lighthouse', 'chrome-lighthouse', 'pagespeed',
        'googlebot', 'bingbot', 'yandexbot', 'duckduckbot',
        'ahrefsbot', 'semrushbot', 'mj12bot', 'dotbot',
        'gpt-user', 'claude-user', 'anthropic-ai', 'perplexitybot',
    ];

    /**
     * HTTP library names. Suspicious, not a verdict: the Facebook Android app
     * puts OkHttp3 into the user agent of real people.
     */
    private const LIBRARY_UA_PATTERNS = ['okhttp'];

    /**
     * Client-side signals the browser may have reported.
     * We DO NOT trust these alone -- they only contribute points.
     */
    private const CLIENT_SIGNAL_POINTS = [
        'webdriver'           => 40,
        'phantom'             => 50,
        'selenium'            => 50,
        'chrome_automation'   => 40,
        'no_plugins'          => 5,
        'no_languages'        => 10,
        'zero_screen'         => 30,
        'impossible_screen'   => 25,
        'headless_ua'         => 35,
        'missing_canvas'      => 10,
    ];

    public function __construct(
        private readonly int $rateSuspicious = 60,
        private readonly int $rateBlock = 120,
    ) {
    }

    public function getRateBlock(): int { return $this->rateBlock; }

    /**
     * @param string|null $userAgent         Raw User-Agent header.
     * @param array<string,bool> $clientSignals Client-reported markers.
     * @param int $requestsLastMinute        Request count for this IP in the last minute.
     * @param array<string,mixed> $context   Optional extras: screen_width, screen_height, etc.
     */
    public function score(
        ?string $userAgent,
        array $clientSignals,
        int $requestsLastMinute,
        array $context = [],
    ): BotScore {
        $points = 0;
        $breakdown = [];

        // 1. User-agent heuristics ------------------------------------------
        $uaLower = strtolower($userAgent ?? '');
        if ($uaLower === '') {
            $points += 30;
            $breakdown['empty_ua'] = 30;
        } elseif ($this->containsAny($uaLower, self::BOT_UA_PATTERNS)) {
            $points += 100;
            $breakdown['ua_bot_pattern'] = 100;
        } elseif ($this->containsAny($uaLower, self::LIBRARY_UA_PATTERNS)) {
            $points += 50;
            $breakdown['ua_bot_pattern'] = 50;
        } elseif (strlen($uaLower) < 20) {
            $points += 20;
            $breakdown['tiny_ua'] = 20;
        }

        // 2. Client signals (cannot reach 100 alone -- inputs, not verdict) -
        foreach ($clientSignals as $signal => $flag) {
            if ($flag === true && isset(self::CLIENT_SIGNAL_POINTS[$signal])) {
                $contribution = self::CLIENT_SIGNAL_POINTS[$signal];
                $points += $contribution;
                $breakdown['client_' . $signal] = $contribution;
            }
        }

        // 3. Request rate from the same IP ----------------------------------
        if ($requestsLastMinute >= $this->rateBlock) {
            $points += 40;
            $breakdown['rate_block'] = 40;
        } elseif ($requestsLastMinute >= $this->rateSuspicious) {
            $points += 20;
            $breakdown['rate_suspicious'] = 20;
        }

        // 4. Impossible viewport --------------------------------------------
        $screenW = (int) ($context['screen_width'] ?? 0);
        $screenH = (int) ($context['screen_height'] ?? 0);
        if ($screenW > 0 && $screenH > 0) {
            if ($screenW < 200 || $screenH < 200) {
                $points += 25;
                $breakdown['screen_tiny'] = 25;
            } elseif ($screenW > 10000 || $screenH > 10000) {
                $points += 20;
                $breakdown['screen_huge'] = 20;
            }
        }

        // Clamp ---------------------------------------------------------------
        $final = max(0, min(100, $points));

        return new BotScore($final, $breakdown);
    }

    /**
     * Server-only scoring for noscript (1x1 GIF) hits where no client
     * signals are available. Uses only UA + request rate.
     */
    public function scoreServerOnly(?string $userAgent, int $requestsLastMinute): int
    {
        $score = $this->score($userAgent, [], $requestsLastMinute);
        return $score->score;
    }

    /** @param list<string> $needles */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }
}
