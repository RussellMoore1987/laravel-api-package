<?php

namespace CoreIntegration\LaravelApi\Enums;

enum FieldType: string
{
    case String = 'string';
    case Text = 'text';
    case Integer = 'integer';
    case Numeric = 'numeric';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'datetime';
    case Json = 'json';

    public function isTextual(): bool
    {
        return $this === self::String || $this === self::Text;
    }

    public function isNumber(): bool
    {
        return $this === self::Integer || $this === self::Numeric;
    }

    public function isTemporal(): bool
    {
        return $this === self::Date || $this === self::DateTime;
    }
}
