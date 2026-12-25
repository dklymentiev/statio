<?php

declare(strict_types=1);

namespace Statio\Domain\Models;

final class Visitor
{
    public function __construct(
        public readonly int $id,
        public readonly string $siteId,
        public readonly string $visitorToken,
        public readonly \DateTimeImmutable $firstSeenAt,
        public readonly \DateTimeImmutable $lastSeenAt,
        public readonly int $totalSessions,
        public readonly int $totalPageviews,
    ) {
    }
}
