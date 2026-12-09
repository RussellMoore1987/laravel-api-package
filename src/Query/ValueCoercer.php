<?php

namespace CoreIntegration\LaravelApi\Query;

use Carbon\Carbon;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use Throwable;

/** Validates and casts filter operands according to the field type. */
class ValueCoercer
{
    private const MAX_LIST_ITEMS = 1000;

    private const MAX_STRING_LENGTH = 2000;

    public function coerce(FieldType $type, Operator $operator, mixed $value, string $field): mixed
    {
        if (! $operator->takesValue()) {
            return null;
        }

        if ($operator->isList()) {
            return $this->coerceList($type, $operator, $value, $field);
        }

        if (! is_scalar($value)) {
            throw $this->invalid($field, 'a single value');
        }

        return $this->coerceScalar($type, $value, $field);
    }

    /** @return list<mixed> */
    private function coerceList(FieldType $type, Operator $operator, mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalid($field, 'a list of values');
        }

        if (count($value) > self::MAX_LIST_ITEMS) {
            throw ValidationFailedException::because($field, "The list for '{$field}' contains too many values.");
        }

        if ($operator === Operator::Between && count($value) !== 2) {
            throw ValidationFailedException::because($field, "The 'between' operator for '{$field}' requires exactly two values.");
        }

        return array_map(function ($item) use ($type, $field) {
            if (! is_scalar($item)) {
                throw $this->invalid($field, 'a list of scalar values');
            }

            return $this->coerceScalar($type, $item, $field);
        }, $value);
    }

    private function coerceScalar(FieldType $type, int|float|string|bool $value, string $field): mixed
    {
        switch ($type) {
            case FieldType::Integer:
                if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1)) {
                    return (int) $value;
                }
                throw $this->invalid($field, 'an integer');
            case FieldType::Numeric:
                if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && ! str_contains(strtolower($value), 'e') && trim($value) === $value)) {
                    return $value;
                }
                throw $this->invalid($field, 'a number');
            case FieldType::Boolean:
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    throw $this->invalid($field, 'a boolean');
                }

                return $bool ? 1 : 0;

            case FieldType::Date:
            case FieldType::DateTime:
                if (! is_string($value) || $value === '') {
                    throw $this->invalid($field, 'a date');
                }
                try {
                    $date = Carbon::parse($value);
                } catch (Throwable) {
                    throw $this->invalid($field, 'a valid date');
                }

                return $type === FieldType::Date ? $date->format('Y-m-d') : $date->format('Y-m-d H:i:s');

            case FieldType::String:
            case FieldType::Text:
                $string = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                if (strlen($string) > self::MAX_STRING_LENGTH) {
                    throw ValidationFailedException::because($field, "The value for '{$field}' is too long.");
                }

                return $string;

            case FieldType::Json:
                throw $this->invalid($field, 'null or notNull for json columns');
        }
    }

    private function invalid(string $field, string $expected): ValidationFailedException
    {
        return ValidationFailedException::because($field, "The filter value for '{$field}' must be {$expected}.");
    }
}
