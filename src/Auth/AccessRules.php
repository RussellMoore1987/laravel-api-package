<?php

namespace CoreIntegration\LaravelApi\Auth;

/**
 * One narrowing layer (permission group or token restriction).
 *
 * Schema:
 * {
 *   "resources": { "customers": { "actions": [...], "readable": [...], "writable": [...], "relationships": [...],
 *                                  "methodCalls": [...], "customActions": [...], "constraints": {...},
 *                                  "maxRelationshipDepth": 3 }, "*": {...} },
 *   "rateLimit": { "perMinute": 60 },
 *   "quota": { "daily": 1000, "monthly": 20000 }
 * }
 * When "resources" is absent the layer does not restrict resources; when present, unlisted resources are denied.
 */
final readonly class AccessRules
{
    /**
     * @param  array<string, ResourceRules>|null  $resources
     */
    public function __construct(
        public ?array $resources = null,
        public ?int $rateLimitPerMinute = null,
        public ?int $quotaDaily = null,
        public ?int $quotaMonthly = null,
    ) {}

    /** @param array<string, mixed>|null $data */
    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $resources = null;

        if (isset($data['resources']) && is_array($data['resources'])) {
            $resources = [];

            foreach ($data['resources'] as $name => $rules) {
                $resources[(string) $name] = ResourceRules::fromArray(is_array($rules) ? $rules : []);
            }
        }

        $rate = (array) ($data['rateLimit'] ?? []);
        $quota = (array) ($data['quota'] ?? []);

        return new self(
            $resources,
            isset($rate['perMinute']) ? (int) $rate['perMinute'] : null,
            isset($quota['daily']) ? (int) $quota['daily'] : null,
            isset($quota['monthly']) ? (int) $quota['monthly'] : null,
        );
    }

    public static function unrestricted(): self
    {
        return new self;
    }

    /** @return ResourceRules|null null when the resource is denied by this layer */
    public function forResource(string $resource): ?ResourceRules
    {
        if ($this->resources === null) {
            return new ResourceRules;
        }

        return $this->resources[$resource] ?? $this->resources['*'] ?? null;
    }
}
