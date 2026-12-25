<?php

declare(strict_types=1);

namespace Statio\Domain\Models;

final class Site
{
    public function __construct(
        public readonly string $id,           // internal slug
        public readonly string $guid,         // public tracker id
        public readonly string $domain,
        public readonly ?string $name,
        public readonly ?int $ownerId,
        public readonly bool $trackEvents,
        public readonly bool $trackBehavior,
        public readonly int $sessionTimeoutMinutes,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
