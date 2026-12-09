<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\OrderBy;

/** A validated include: what to select, filter and nest for one relationship level. */
final readonly class IncludePlan
{
    /**
     * @param  list<string>  $columns  output columns
     * @param  list<string>  $select  columns to select (output + keys needed to match records)
     * @param  list<string>  $parentKeys  columns the parent must select
     * @param  list<OrderBy>  $orderBy
     * @param  list<IncludePlan>  $children
     */
    public function __construct(
        public string $name,
        public ResourceContext $related,
        public array $columns,
        public array $select,
        public array $parentKeys,
        public FilterGroup $filters,
        public array $orderBy,
        public array $children = [],
    ) {}
}
