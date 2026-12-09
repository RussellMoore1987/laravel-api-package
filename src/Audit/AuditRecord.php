<?php

namespace CoreIntegration\LaravelApi\Audit;

use Carbon\CarbonInterface;

final readonly class AuditRecord
{
    /**
     * @param  list<string>  $resources
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>|null  $payload  already redacted
     */
    public function __construct(
        public string $httpMethod,
        public string $path,
        public int $responseStatus,
        public CarbonInterface $requestedAt,
        public int $durationMs,
        public ?int $apiClientId = null,
        public int|string|null $userId = null,
        public ?int $tokenId = null,
        public ?string $tokenName = null,
        public ?int $permissionGroupId = null,
        public ?string $version = null,
        public array $resources = [],
        public array $operations = [],
        public ?string $ipAddress = null,
        public ?int $rateLimitRemaining = null,
        public ?int $quotaUsed = null,
        public ?array $payload = null,
    ) {}
}
