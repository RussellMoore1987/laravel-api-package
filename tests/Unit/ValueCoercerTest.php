<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Query\ValueCoercer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValueCoercerTest extends TestCase
{
    #[DataProvider('valid')]
    public function test_it_casts_valid_operands(FieldType $type, Operator $operator, mixed $input, mixed $expected): void
    {
        $this->assertSame($expected, (new ValueCoercer)->coerce($type, $operator, $input, 'field'));
    }

    /** @return array<string, array{FieldType, Operator, mixed, mixed}> */
    public static function valid(): array
    {
        return [
            'integer from string' => [FieldType::Integer, Operator::Eq, '42', 42],
            'negative integer' => [FieldType::Integer, Operator::Gt, '-7', -7],
            'integer list' => [FieldType::Integer, Operator::In, ['1', 2, '3'], [1, 2, 3]],
            'numeric string stays exact' => [FieldType::Numeric, Operator::Gte, '10.50', '10.50'],
            'numeric float' => [FieldType::Numeric, Operator::Lt, 1.5, 1.5],
            'boolean true' => [FieldType::Boolean, Operator::Eq, 'true', 1],
            'boolean false' => [FieldType::Boolean, Operator::Eq, '0', 0],
            'boolean native' => [FieldType::Boolean, Operator::Eq, false, 0],
            'date is normalised' => [FieldType::Date, Operator::Gte, '2026-10-01 13:00:00', '2026-10-01'],
            'datetime is normalised' => [FieldType::DateTime, Operator::Lt, '2026-10-01', '2026-10-01 00:00:00'],
            'date between' => [FieldType::Date, Operator::Between, ['2026-10-01', '2026-10-31'], ['2026-10-01', '2026-10-31']],
            'string' => [FieldType::String, Operator::Contains, 'smith', 'smith'],
            'int into string field' => [FieldType::String, Operator::Eq, 5, '5'],
            'empty in list' => [FieldType::String, Operator::In, [], []],
            'null operators ignore operand' => [FieldType::Integer, Operator::Null, 'junk', null],
            'not null operator' => [FieldType::Json, Operator::NotNull, null, null],
        ];
    }

    #[DataProvider('invalid')]
    public function test_it_rejects_invalid_operands(FieldType $type, Operator $operator, mixed $input): void
    {
        try {
            (new ValueCoercer)->coerce($type, $operator, $input, 'price');
            $this->fail('Expected a validation failure');
        } catch (ValidationFailedException $e) {
            $this->assertArrayHasKey('price', $e->errors());
        }
    }

    /** @return array<string, array{FieldType, Operator, mixed}> */
    public static function invalid(): array
    {
        return [
            'integer with trailing text' => [FieldType::Integer, Operator::Eq, '12abc'],
            'integer from float text' => [FieldType::Integer, Operator::Eq, '1.5'],
            'integer sql' => [FieldType::Integer, Operator::Eq, '1 OR 1=1'],
            'numeric scientific' => [FieldType::Numeric, Operator::Eq, '1e5'],
            'numeric text' => [FieldType::Numeric, Operator::Eq, 'abc'],
            'numeric padded' => [FieldType::Numeric, Operator::Eq, ' 5'],
            'boolean junk' => [FieldType::Boolean, Operator::Eq, 'maybe'],
            'date junk' => [FieldType::Date, Operator::Eq, 'not a date'],
            'date non string' => [FieldType::Date, Operator::Eq, 20261001],
            'array for scalar operator' => [FieldType::String, Operator::Eq, ['a']],
            'scalar for list operator' => [FieldType::String, Operator::In, 'a'],
            'assoc array for list operator' => [FieldType::String, Operator::In, ['a' => 'b']],
            'nested list item' => [FieldType::String, Operator::In, [['x']]],
            'between with one value' => [FieldType::Integer, Operator::Between, [1]],
            'between with three values' => [FieldType::Integer, Operator::Between, [1, 2, 3]],
            'json equality' => [FieldType::Json, Operator::Eq, 'x'],
            'oversized string' => [FieldType::String, Operator::Eq, str_repeat('a', 2001)],
            'oversized list' => [FieldType::Integer, Operator::In, range(1, 1001)],
        ];
    }
}
