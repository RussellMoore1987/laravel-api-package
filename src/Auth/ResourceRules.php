<?php

namespace CoreIntegration\LaravelApi\Auth;

/**
 * Narrowing rules for one resource, as stored in a permission group or token restriction.
 * A null list means "no narrowing" (everything the previous layer allows).
 */
final readonly class ResourceRules
{
    /**
     * @param  list<string>|null  $actions
     * @param  list<string>|null  $readable
     * @param  list<string>|null  $writable
     * @param  list<string>|null  $relationships
     * @param  list<string>|null  $methodCalls
     * @param  list<string>|null  $customActions
     * @param  array<string, mixed>  $constraints  shorthand filter that is always applied
     */
    public function __construct(
        public ?array $actions = null,
        public ?array $readable = null,
        public ?array $writable = null,
        public ?array $relationships = null,
        public ?array $methodCalls = null,
        public ?array $customActions = null,
        public array $constraints = [],
        public ?int $maxRelationshipDepth = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $fields = (array) ($data['fields'] ?? []);

        return new self(
            actions: self::list($data['actions'] ?? null),
            readable: self::list($data['readable'] ?? $fields['read'] ?? null),
            writable: self::list($data['writable'] ?? $fields['write'] ?? null),
            relationships: self::list($data['relationships'] ?? null),
            methodCalls: self::list($data['methodCalls'] ?? null),
            // Custom actions are RPC-style and may write: a listed resource grants none unless they are named (or "*").
            customActions: array_key_exists('customActions', $data) ? self::list($data['customActions']) : [],
            constraints: (array) ($data['constraints'] ?? []),
            maxRelationshipDepth: isset($data['maxRelationshipDepth']) ? (int) $data['maxRelationshipDepth'] : null,
        );
    }

    /** @return list<string>|null */
    private static function list(mixed $value): ?array
    {
        if ($value === null || $value === '*' || $value === ['*']) {
            return null;
        }

        return array_values(array_map('strval', (array) $value));
    }
}
