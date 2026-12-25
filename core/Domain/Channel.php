<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * The channel a visit came through and the name of its origin as a person would write it:
 * "google.com", "google.de" and utm_source=google are all Google.
 */
final class Channel
{
    /** Host or tag, matched as a whole or as the end of a longer host => [channel, name]. */
    private const KNOWN = [
        'chatgpt.com' => ['ai', 'ChatGPT'], 'chat.openai.com' => ['ai', 'ChatGPT'], 'openai' => ['ai', 'ChatGPT'], 'chatgpt' => ['ai', 'ChatGPT'],
        'gemini.google.com' => ['ai', 'Gemini'], 'aistudio.google.com' => ['ai', 'Gemini'], 'notebook.google.com' => ['ai', 'NotebookLM'], 'notebooklm.google.com' => ['ai', 'NotebookLM'],
        'claude.ai' => ['ai', 'Claude'], 'perplexity.ai' => ['ai', 'Perplexity'], 'perplexity' => ['ai', 'Perplexity'],
        'copilot.com' => ['ai', 'Copilot'], 'copilot.microsoft.com' => ['ai', 'Copilot'], 'duck.ai' => ['ai', 'Duck.ai'], 'meta.ai' => ['ai', 'Meta AI'],
        'chat.qwen.ai' => ['ai', 'Qwen'], 'chat.deepseek.com' => ['ai', 'DeepSeek'], 'doubao.com' => ['ai', 'Doubao'], 'grok.com' => ['ai', 'Grok'], 'you.com' => ['ai', 'You.com'],
        'chat.mistral.ai' => ['ai', 'Mistral'], 'alice.yandex.ru' => ['ai', 'Alice'], 'poe.com' => ['ai', 'Poe'], 'kimi.com' => ['ai', 'Kimi'],

        'mail.google.com' => ['email', 'Gmail'], 'com.google.android.gm' => ['email', 'Gmail'], 'mail.yahoo.com' => ['email', 'Yahoo Mail'],
        'outlook.live.com' => ['email', 'Outlook'], 'outlook.office.com' => ['email', 'Outlook'], 'shopify_email' => ['email', 'Shopify Email'],

        'google' => ['search', 'Google'], 'com.google.android.googlequicksearchbox' => ['search', 'Google'], 'bing.com' => ['search', 'Bing'], 'bing' => ['search', 'Bing'],
        'duckduckgo.com' => ['search', 'DuckDuckGo'], 'ecosia.org' => ['search', 'Ecosia'], 'search.brave.com' => ['search', 'Brave'], 'kagi.com' => ['search', 'Kagi'],
        'qwant.com' => ['search', 'Qwant'], 'startpage.com' => ['search', 'Startpage'], 'baidu.com' => ['search', 'Baidu'], 'sogou.com' => ['search', 'Sogou'], 'search.naver.com' => ['search', 'Naver'],

        'facebook.com' => ['social', 'Facebook'], 'facebook' => ['social', 'Facebook'], 'fb' => ['social', 'Facebook'], 'instagram.com' => ['social', 'Instagram'], 'instagram' => ['social', 'Instagram'], 'ig' => ['social', 'Instagram'],
        'linktr.ee' => ['social', 'Linktree'], 'linkedin.com' => ['social', 'LinkedIn'], 'linkedin' => ['social', 'LinkedIn'], 'lnkd.in' => ['social', 'LinkedIn'],
        't.co' => ['social', 'X'], 'x.com' => ['social', 'X'], 'twitter.com' => ['social', 'X'], 'twitter' => ['social', 'X'], 'reddit.com' => ['social', 'Reddit'], 'reddit' => ['social', 'Reddit'],
        'pinterest.com' => ['social', 'Pinterest'], 'com.pinterest' => ['social', 'Pinterest'], 'pinterest' => ['social', 'Pinterest'], 'youtube.com' => ['social', 'YouTube'], 'youtube' => ['social', 'YouTube'],
        'tiktok.com' => ['social', 'TikTok'], 'tiktok' => ['social', 'TikTok'], 'threads.net' => ['social', 'Threads'], 'threads.com' => ['social', 'Threads'], 'threads' => ['social', 'Threads'], 'snapchat.com' => ['social', 'Snapchat'], 'snapchat' => ['social', 'Snapchat'],
        't.me' => ['social', 'Telegram'], 'telegram' => ['social', 'Telegram'], 'whatsapp.com' => ['social', 'WhatsApp'], 'whatsapp' => ['social', 'WhatsApp'], 'line' => ['social', 'Line'], 'wechat' => ['social', 'WeChat'], 'com.slack' => ['social', 'Slack'],
    ];

    /** @return array{channel:string, origin:string} */
    public static function of(string $source, ?string $medium, ?string $adPlatform): array
    {
        $source = strtolower(trim($source));
        if ($source === '' || $source === '(direct)') {
            return ['channel' => 'direct', 'origin' => 'Direct'];
        }
        [$channel, $origin] = self::known($source) ?? ['referral', preg_replace('/^www\./', '', $source)];
        $medium = strtolower((string) $medium);
        if ((string) $adPlatform !== '' || preg_match('/paid|cpc|cpm|ppc|\bads?\b/', $medium)) {
            $channel = 'ads';
        } elseif (preg_match('/^e?-?mail$|newsletter/', $medium)) {
            $channel = 'email';
        }
        return ['channel' => $channel, 'origin' => mb_substr($origin, 0, 255)];
    }

    /** @return ?array{0:string, 1:string} */
    private static function known(string $source): ?array
    {
        for ($host = $source; $host !== ''; $host = (string) substr((string) strstr($host, '.'), 1)) {
            if (isset(self::KNOWN[$host])) {
                return self::KNOWN[$host];
            }
        }
        // Every country has its own Google, Yahoo search and Yandex.
        return match (1) {
            preg_match('/(^|\.)google\.(com?\.)?[a-z]{2,3}$/', $source) => ['search', 'Google'],
            preg_match('/(^|\.)search\.yahoo\.(com?\.)?[a-z]{2,3}$/', $source) => ['search', 'Yahoo'],
            preg_match('/(^|\.)yandex\.(com?\.)?[a-z]{2,3}$/', $source) => ['search', 'Yandex'],
            default => null,
        };
    }
}
