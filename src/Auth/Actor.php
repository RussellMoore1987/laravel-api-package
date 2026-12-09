<?php

namespace CoreIntegration\LaravelApi\Auth;

/** The authenticated caller, used for audit trails, rate limiting and "@actor.*" constraint placeholders. */
final readonly class Actor
{
    public const TYPE_CLIENT = 'api_client';

    public const TYPE_USER = 'user';

    /** @param array<string, mixed> $attributes values available as "@actor.<key>" in automatic constraints */
    public function __construct(
        public string $type,
        public int|string|null $id,
        public string $name = '',
        public array $attributes = [],
    ) {}

    public function key(): string
    {
        return $this->type.':'.($this->id ?? 'anonymous');
    }

    /** Resolves an "@actor.path" placeholder value, or null when unavailable. */
    public function value(string $path): mixed
    {
        return match ($path) {
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            default => data_get($this->attributes, $path),
        };
    }
}
