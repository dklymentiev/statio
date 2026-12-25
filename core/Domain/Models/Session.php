<?php

declare(strict_types=1);

namespace Statio\Domain\Models;

final class Session
{
    public function __construct(
        public readonly int $id,
        public readonly string $sessionToken,
        public readonly ?int $visitorId,
        public readonly string $siteId,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $lastActivityAt,
        public readonly ?string $landingPage,
        public readonly ?string $referrer,
        public readonly ?string $referrerDomain,
        public readonly ?string $utmSource,
        public readonly ?string $utmMedium,
        public readonly ?string $utmCampaign,
        public readonly ?string $ipTruncated,
        public readonly ?string $ipCountry,
        public readonly ?string $userAgent,
        public readonly int $botScore,
        public readonly bool $isBot,
    ) {
    }
}
