<?php

namespace CoreIntegration\LaravelApi\Auth;

use Carbon\CarbonInterface;

final readonly class QuotaStatus
{
    public function __construct(
        public ?int $limit,
        public int $used,
        public ?CarbonInterface $resetAt = null,
    ) {}

    public function remaining(): ?int
    {
        return $this->limit === null ? null : max(0, $this->limit - $this->used);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit,
            'used' => $this->used,
            'remaining' => $this->remaining(),
            'resetAt' => $this->limit === null ? null : $this->resetAt?->toIso8601ZuluString(),
        ];
    }
}
