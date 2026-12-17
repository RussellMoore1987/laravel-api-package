<?php

namespace CoreIntegration\LaravelApi\Execution;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;

/**
 * Cross-request references: "@request.record.id" or "@request.records.*.id".
 * A literal string starting with "@" is written "@@...".
 */
class ReferenceResolver
{
    public const PATTERN = '/^@([A-Za-z][A-Za-z0-9_]*)((?:\.[A-Za-z0-9_*]+)+)$/';

    /** Request controls whose values are data, never filter operands. */
    private const PLAIN_KEYS = [
        'resource', 'action', 'id', 'data', 'page', 'perPage', 'limit', 'offset', 'single', 'bulk', 'allOrNothing',
        'ids', 'customAction', 'trashed', 'replace', 'columns', 'fields', 'orderBy', 'sort', 'methodCalls',
    ];

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string> names of the requests this request depends on
     */
    public function dependencies(array $raw): array
    {
        $names = [];
        $this->collect($raw, $names);

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, ResourceResult>  $results
     * @return array<string, mixed>
     */
    public function resolve(array $raw, array $results): array
    {
        $resolved = [];

        foreach ($raw as $key => $value) {
            $resolved[$key] = $this->walk($value, $results, ! in_array($key, self::PLAIN_KEYS, true));
        }

        return $resolved;
    }

    /** @param  list<string>  $names */
    private function collect(mixed $value, array &$names): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collect($item, $names);
            }

            return;
        }

        if (is_string($value) && preg_match(self::PATTERN, $value, $matches) === 1) {
            $names[] = $matches[1];
        }
    }

    /** @param  array<string, ResourceResult>  $results */
    private function walk(mixed $value, array $results, bool $filterContext): mixed
    {
        if (is_array($value)) {
            $operandKeys = isset($value['operator']) || isset($value['field']);
            $resolved = [];

            foreach ($value as $key => $item) {
                $resolved[$key] = $this->walk($item, $results, $filterContext && ! ($operandKeys && $key === 'value'));
            }

            return $resolved;
        }

        if (! is_string($value) || ! str_starts_with($value, '@')) {
            return $value;
        }

        if (str_starts_with($value, '@@')) {
            return substr($value, 1);
        }

        if (preg_match(self::PATTERN, $value, $matches) !== 1) {
            return $value;
        }

        $result = $results[$matches[1]] ?? null;
        $resolved = $result === null ? null : data_get($result->toReference(), ltrim($matches[2], '.'));

        if ($resolved === null) {
            throw ValidationFailedException::because('references', "The reference '{$value}' could not be resolved.");
        }

        // Resolved text must never be re-interpreted as "value::operator" shorthand.
        if ($filterContext && is_string($resolved) && str_contains($resolved, '::')) {
            return ['operator' => 'eq', 'value' => $resolved];
        }

        return $resolved;
    }
}
