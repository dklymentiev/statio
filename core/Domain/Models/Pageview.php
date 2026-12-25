<?php

declare(strict_types=1);

namespace Statio\Domain\Models;

final class Pageview
{
    public function __construct(
        public readonly int $id,
        public readonly int $sessionId,
        public readonly string $siteId,
        public readonly string $url,
        public readonly ?string $urlPath,
        public readonly ?string $urlQuery,
        public readonly ?string $title,
        public readonly ?int $timeOnPageMs,
        public readonly bool $isBounce,
        public readonly \DateTimeImmutable $timestamp,
    ) {
    }
}
