<?php

namespace CoreIntegration\LaravelApi\Request;

final readonly class BulkItem
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public int $index,
        public mixed $id = null,
        public array $data = [],
    ) {}
}
