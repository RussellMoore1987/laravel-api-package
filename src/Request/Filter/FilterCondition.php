<?php

namespace CoreIntegration\LaravelApi\Request\Filter;

use CoreIntegration\LaravelApi\Enums\Operator;

final readonly class FilterCondition implements FilterNode
{
    public function __construct(
        public string $field,
        public Operator $operator,
        public mixed $value = null,
    ) {}
}
