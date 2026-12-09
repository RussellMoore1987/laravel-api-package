<?php

namespace CoreIntegration\LaravelApi\Request;

use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;

final readonly class IncludeSpec
{
    /**
     * @param  list<string>|null  $columns
     * @param  list<OrderBy>  $orderBy
     * @param  list<IncludeSpec>  $children
     */
    public function __construct(
        public string $name,
        public ?array $columns = null,
        public FilterGroup $filters = new FilterGroup,
        public array $orderBy = [],
        public array $children = [],
    ) {}

    /** Number of relationship levels below and including this one. */
    public function depth(): int
    {
        $deepest = 0;

        foreach ($this->children as $child) {
            $deepest = max($deepest, $child->depth());
        }

        return 1 + $deepest;
    }

    public function count(): int
    {
        return 1 + array_sum(array_map(fn (self $c) => $c->count(), $this->children));
    }
}
