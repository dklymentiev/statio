<?php

declare(strict_types=1);

namespace Statio\Domain\Models;

final class Event
{
    public function __construct(
        public readonly int $id,
        public readonly int $sessionId,
        public readonly ?int $pageviewId,
        public readonly string $siteId,
        public readonly string $eventType,
        public readonly ?string $eventCategory,
        public readonly ?string $eventAction,
        public readonly ?string $eventLabel,
        public readonly ?float $eventValue,
        public readonly ?array $metadata,
        public readonly \DateTimeImmutable $timestamp,
    ) {
    }
}
