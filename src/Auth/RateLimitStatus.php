<?php

namespace CoreIntegration\LaravelApi\Auth;

use Carbon\CarbonInterface;

final readonly class RateLimitStatus
{
    public function __construct(
        public int $limit,
        public int $remaining,
        public CarbonInterface $resetAt,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'resetAt' => $this->resetAt->toIso8601ZuluString(),
        ];
    }
}
