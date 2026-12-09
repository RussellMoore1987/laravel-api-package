<?php

namespace CoreIntegration\LaravelApi\Support;

use Illuminate\Contracts\Config\Repository;

/** Typed access to the "core-api" configuration. */
class ApiConfig
{
    public function __construct(private readonly Repository $config) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->config->get('core-api.'.$key, $default);
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function nullableInt(string $key): ?int
    {
        $value = $this->get($key);

        return is_numeric($value) ? (int) $value : null;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** @return array<mixed> */
    public function array(string $key): array
    {
        $value = $this->get($key);

        return is_array($value) ? $value : [];
    }

    public function maxRelationshipDepth(): int
    {
        return max(1, $this->int('maxRelationshipDepth', 6));
    }

    public function unsafeModeOn(): bool
    {
        return $this->bool('unsafeModeOn');
    }
}
