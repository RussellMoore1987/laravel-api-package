<?php

namespace CoreIntegration\LaravelApi\Request\Filter;

use CoreIntegration\LaravelApi\Enums\Operator;

/** "Parents having related records matching $where", optionally with a related-count requirement. */
final readonly class RelationshipFilter implements FilterNode
{
    public function __construct(
        public string $relationship,
        public FilterGroup $where = new FilterGroup,
        public ?Operator $countOperator = null,
        public ?int $count = null,
    ) {}
}
