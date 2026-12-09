<?php

namespace CoreIntegration\LaravelApi\Request\Filter;

final readonly class FilterGroup implements FilterNode
{
    public const AND = 'and';

    public const OR = 'or';

    /** @param list<FilterNode> $nodes */
    public function __construct(
        public string $boolean = self::AND,
        public array $nodes = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    public function and(FilterNode ...$nodes): self
    {
        return new self(self::AND, [...($this->boolean === self::AND ? $this->nodes : [$this]), ...$nodes]);
    }

    /** Number of conditions, groups and relationship filters in the tree. */
    public function count(): int
    {
        $total = 0;

        foreach ($this->nodes as $node) {
            $total += 1 + match (true) {
                $node instanceof self => $node->count(),
                $node instanceof RelationshipFilter => $node->where->count(),
                default => 0,
            };
        }

        return $total;
    }
}
