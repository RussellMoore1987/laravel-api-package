<?php

namespace CoreIntegration\LaravelApi\Parsing;

use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Support\ListSplitter;

/**
 * Parses shorthand filter values:
 *   "open"            => eq open
 *   "100::gte"        => gte 100
 *   "a,b::in"         => in [a, b]      (escape commas as "\,")
 *   "::null"          => null check
 *   ["a", "b"]        => in [a, b]
 *   {operator, value} => explicit
 *   null              => null check
 */
class ValueGrammar
{
    /** @return array{0: Operator, 1: mixed} */
    public function parse(mixed $raw, string $field): array
    {
        if ($raw === null) {
            return [Operator::Null, null];
        }

        if (is_array($raw)) {
            return $this->parseArray($raw, $field);
        }

        if (is_string($raw)) {
            return $this->parseString($raw);
        }

        if (is_scalar($raw)) {
            return [Operator::Eq, $raw];
        }

        throw ValidationFailedException::because($field, "The filter value for '{$field}' is invalid.");
    }

    public function parseOperator(mixed $operator, string $field): Operator
    {
        $parsed = is_string($operator) ? Operator::tryFromInput($operator) : null;

        return $parsed ?? throw ValidationFailedException::because($field, "Unknown filter operator for '{$field}'.");
    }

    /** @return array{0: Operator, 1: mixed} */
    private function parseArray(array $raw, string $field): array
    {
        if (array_is_list($raw)) {
            return [Operator::In, $raw];
        }

        if (! array_key_exists('operator', $raw) || array_diff(array_keys($raw), ['operator', 'value']) !== []) {
            throw ValidationFailedException::because($field, "The filter for '{$field}' must be a value, a list, or {operator, value}.");
        }

        $operator = $this->parseOperator($raw['operator'], $field);
        $value = $raw['value'] ?? null;

        if ($operator->isList() && is_string($value)) {
            $value = ListSplitter::split($value);
        }

        return [$operator, $operator->takesValue() ? $value : null];
    }

    /** @return array{0: Operator, 1: mixed} */
    private function parseString(string $raw): array
    {
        $position = strrpos($raw, '::');

        if ($position !== false) {
            $operator = Operator::tryFromInput(substr($raw, $position + 2));

            if ($operator !== null) {
                $value = substr($raw, 0, $position);

                if (! $operator->takesValue()) {
                    return [$operator, null];
                }

                return [$operator, $operator->isList() ? ListSplitter::split($value) : $value];
            }
        }

        return [Operator::Eq, $raw];
    }
}
