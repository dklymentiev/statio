<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Immutable outcome of BotScorer. Score is 0-100.
 * Signals are kept for debugging, not for visitor identity.
 */
final class BotScore
{
    public function __construct(
        public readonly int $score,
        /** @var array<string,int> Individual signal -> points contributed */
        public readonly array $signals,
    ) {
    }

    public function isBot(int $threshold): bool
    {
        return $this->score >= $threshold;
    }

}
