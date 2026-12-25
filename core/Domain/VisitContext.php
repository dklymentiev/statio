<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * What the browser says about its surroundings, reduced to what a report needs.
 *
 * The screen becomes one of four sizes on purpose: exact pixels together with the language and the
 * time zone would come close to a fingerprint, which Statio promises not to take. Anything that is
 * not a real language tag or a real time zone is dropped, never stored as sent.
 */
final class VisitContext
{
    /** @return array{language:?string, timezone:?string, screen_class:?string} */
    public static function fromPayload(array $payload): array
    {
        return [
            'language'     => self::language($payload['language'] ?? null),
            'timezone'     => self::timezone($payload['timezone'] ?? null),
            'screen_class' => self::screenClass($payload['screen_width'] ?? null),
        ];
    }

    /** "en-us" and "EN-US" are one language: "en-US". */
    private static function language(mixed $tag): ?string
    {
        if (!is_string($tag) || !preg_match('/^([a-z]{2,3})(?:-([a-z]{4}))?(?:-([a-z]{2}|\d{3}))?$/i', $tag, $m)) {
            return null;
        }
        return implode('-', array_filter([strtolower($m[1]), ucfirst(strtolower($m[2] ?? '')), strtoupper($m[3] ?? '')]));
    }

    private static function timezone(mixed $name): ?string
    {
        // Browsers still report old names such as Asia/Calcutta, hence the list with them.
        return is_string($name) && in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $name : null;
    }

    private static function screenClass(mixed $width): ?string
    {
        if (!is_int($width) || $width <= 0) {
            return null;
        }
        return match (true) {
            $width < 768  => 'small',
            $width < 1280 => 'medium',
            $width < 1920 => 'large',
            default       => 'wide',
        };
    }
}
