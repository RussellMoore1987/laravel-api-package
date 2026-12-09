<?php

namespace CoreIntegration\LaravelApi\Parsing;

use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\Filter\FilterNode;
use CoreIntegration\LaravelApi\Request\Filter\RelationshipFilter;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Support\ListSplitter;

/** Parses shorthand and verbose filter structures into one filter tree. Shared by REST and Context. */
class FilterParser
{
    public const FIELD_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(
        private readonly ValueGrammar $grammar,
        private readonly ApiConfig $config,
    ) {}

    /** @param  mixed  $raw  a shorthand map, a verbose list, or a boolean group */
    public function parse(mixed $raw): FilterGroup
    {
        if ($raw === null || $raw === []) {
            return new FilterGroup;
        }

        $count = 0;
        $node = $this->node($raw, 1, $count);

        return $node instanceof FilterGroup ? $node : new FilterGroup(FilterGroup::AND, [$node]);
    }

    /**
     * Parses "whereHas" maps: {orders: {status: "open", count: "2::gte"}}.
     *
     * @param  array<mixed>  $map
     * @return list<RelationshipFilter>
     */
    public function parseWhereHas(array $map): array
    {
        $filters = [];

        foreach ($map as $relationship => $spec) {
            if (! is_string($relationship) || preg_match(self::FIELD_PATTERN, $relationship) !== 1) {
                throw BadRequestException::because('whereHas', 'Relationship names must be strings.');
            }

            if (! is_array($spec)) {
                $spec = [];
            }

            $count = $spec['count'] ?? null;
            unset($spec['count']);

            $filters[] = $this->relationshipFilter($relationship, $this->parse($spec), $count);
        }

        return $filters;
    }

    private function node(mixed $raw, int $depth, int &$count): FilterNode
    {
        if ($depth > $this->config->int('limits.max_filter_depth', 8)) {
            throw ValidationFailedException::because('filters', 'The filter is nested too deeply.');
        }

        $this->assertNodeBudget(++$count);

        if (! is_array($raw)) {
            throw BadRequestException::because('filters', 'Filters must be an object or a list.');
        }

        if ($raw === []) {
            return new FilterGroup;
        }

        if (array_is_list($raw)) {
            return new FilterGroup(FilterGroup::AND, $this->children($raw, $depth, $count));
        }

        if ($this->isVerboseCondition($raw)) {
            return $this->verboseCondition($raw);
        }

        $nodes = [];

        foreach ($raw as $key => $value) {
            $key = (string) $key;

            if ($key === FilterGroup::AND || $key === FilterGroup::OR) {
                if (! is_array($value) || ! array_is_list($value)) {
                    throw BadRequestException::because('filters', "The '{$key}' group must be a list.");
                }

                $nodes[] = new FilterGroup($key, $this->children($value, $depth, $count));

                continue;
            }

            if ($key === 'relationship') {
                $nodes[] = $this->relationshipNode($value, $depth, $count);

                continue;
            }

            $count++;
            $this->assertNodeBudget($count);
            $this->assertFieldName($key);
            [$operator, $operand] = $this->grammar->parse($value, $key);
            $nodes[] = new FilterCondition($key, $operator, $operand);
        }

        return count($nodes) === 1 ? $nodes[0] : new FilterGroup(FilterGroup::AND, $nodes);
    }

    /**
     * @param  array<mixed>  $items
     * @return list<FilterNode>
     */
    private function children(array $items, int $depth, int &$count): array
    {
        $nodes = [];

        foreach ($items as $child) {
            $nodes[] = $this->node($child, $depth + 1, $count);
        }

        return $nodes;
    }

    /** @param array<mixed> $raw */
    private function isVerboseCondition(array $raw): bool
    {
        return isset($raw['field']) && is_string($raw['field'])
            && array_diff(array_keys($raw), ['field', 'operator', 'value']) === [];
    }

    /** @param array<mixed> $raw */
    private function verboseCondition(array $raw): FilterCondition
    {
        $field = $raw['field'];
        $this->assertFieldName($field);

        $operator = $this->grammar->parseOperator($raw['operator'] ?? 'eq', $field);
        $value = $raw['value'] ?? null;

        if ($operator->isList() && is_string($value)) {
            $value = ListSplitter::split($value);
        }

        return new FilterCondition($field, $operator, $operator->takesValue() ? $value : null);
    }

    private function relationshipNode(mixed $value, int $depth, int &$count): RelationshipFilter
    {
        if (! is_array($value) || ! isset($value['name']) || ! is_string($value['name'])
            || array_diff(array_keys($value), ['name', 'where', 'count']) !== []) {
            throw BadRequestException::because('filters', 'A relationship filter must be {name, where, count?}.');
        }

        $where = new FilterGroup;

        if (isset($value['where'])) {
            $node = $this->node($value['where'], $depth + 1, $count);
            $where = $node instanceof FilterGroup ? $node : new FilterGroup(FilterGroup::AND, [$node]);
        }

        return $this->relationshipFilter($value['name'], $where, $value['count'] ?? null);
    }

    private function relationshipFilter(string $name, FilterGroup $where, mixed $count): RelationshipFilter
    {
        if (preg_match(self::FIELD_PATTERN, $name) !== 1) {
            throw BadRequestException::because('filters', 'Invalid relationship name.');
        }

        if ($count === null) {
            return new RelationshipFilter($name, $where);
        }

        [$operator, $number] = $this->grammar->parse($count, 'count');

        if ($operator->sqlComparison() === null || ! is_numeric($number) || (int) $number < 0 || (string) (int) $number !== (string) $number) {
            throw ValidationFailedException::because('count', "The relationship count for '{$name}' must be a non-negative integer with a comparison operator.");
        }

        return new RelationshipFilter($name, $where, $operator, (int) $number);
    }

    private function assertNodeBudget(int $count): void
    {
        if ($count > $this->config->int('limits.max_filter_nodes', 100)) {
            throw ValidationFailedException::because('filters', 'The filter contains too many conditions.');
        }
    }

    private function assertFieldName(string $field): void
    {
        if (preg_match(self::FIELD_PATTERN, $field) !== 1) {
            throw BadRequestException::because('filters', 'Invalid field name in filter.');
        }
    }
}
