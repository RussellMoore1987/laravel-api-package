<?php

namespace CoreIntegration\LaravelApi\Request;

final readonly class OrderBy
{
    public function __construct(
        public string $field,
        public string $direction = 'asc',
    ) {}
}
