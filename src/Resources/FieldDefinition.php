<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;

final readonly class FieldDefinition
{
    /**
     * @param  list<Operator>  $operators  operators allowed in filters (already limited to the field type)
     * @param  list<string>  $options  allowed values (enums); used for form metadata
     * @param  array<string, mixed>  $form  form metadata overrides (label, placeholder, ...)
     * @param  string|array<mixed>|null  $rules  validation rules overriding the schema-derived ones
     */
    public function __construct(
        public string $name,
        public FieldType $type,
        public bool $readable = true,
        public bool $writable = true,
        public bool $restricted = false,
        public bool $neverExposed = false,
        public array $operators = [],
        public bool $sortable = true,
        public bool $nullable = false,
        public bool $hasDefault = false,
        public bool $autoIncrement = false,
        public ?int $length = null,
        public array $options = [],
        public array $form = [],
        public string|array|null $rules = null,
    ) {}

    public function allows(Operator $operator): bool
    {
        return in_array($operator, $this->operators, true);
    }
}
