<?php

namespace CoreIntegration\LaravelApi\Audit;

/** Collects what a request did (per HTTP request, held by the ApiContext). */
class AuditCollector
{
    /** @var list<array<string, mixed>> */
    private array $operations = [];

    /** @param  list<int|string>  $ids */
    public function record(string $resource, string $action, array $ids = [], ?string $customAction = null, bool $success = true): void
    {
        $this->operations[] = array_filter([
            'resource' => $resource,
            'action' => $action,
            'custom_action' => $customAction,
            'ids' => $ids === [] ? null : array_slice($ids, 0, 200),
            'success' => $success,
        ], fn ($value) => $value !== null);
    }

    /** @return list<array<string, mixed>> */
    public function operations(): array
    {
        return $this->operations;
    }

    public function count(): int
    {
        return count($this->operations);
    }

    /** Marks operations recorded since $offset as failed (e.g. rolled back). */
    public function markFailedFrom(int $offset): void
    {
        foreach ($this->operations as $index => $operation) {
            if ($index >= $offset) {
                $this->operations[$index]['success'] = false;
            }
        }
    }

    /** @return list<string> */
    public function resources(): array
    {
        return array_values(array_unique(array_map(fn (array $op) => (string) $op['resource'], $this->operations)));
    }
}
