<?php

namespace CoreIntegration\LaravelApi\Support;

use CoreIntegration\LaravelApi\Enums\FieldType;

final readonly class ColumnInfo
{
    /** @param list<string> $options enum options when known */
    public function __construct(
        public string $name,
        public FieldType $type,
        public bool $nullable,
        public bool $hasDefault,
        public bool $autoIncrement,
        public ?int $length = null,
        public array $options = [],
    ) {}
}
