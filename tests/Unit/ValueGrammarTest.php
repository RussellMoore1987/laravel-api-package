<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Parsing\ValueGrammar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValueGrammarTest extends TestCase
{
    #[DataProvider('shorthand')]
    public function test_it_parses_shorthand_values(mixed $raw, Operator $operator, mixed $value): void
    {
        [$parsedOperator, $parsedValue] = (new ValueGrammar)->parse($raw, 'field');

        $this->assertSame($operator, $parsedOperator);
        $this->assertSame($value, $parsedValue);
    }

    /** @return array<string, array{mixed, Operator, mixed}> */
    public static function shorthand(): array
    {
        return [
            'plain string is eq' => ['open', Operator::Eq, 'open'],
            'comparison' => ['100::gte', Operator::Gte, '100'],
            'in list' => ['a,b,c::in', Operator::In, ['a', 'b', 'c']],
            'not in list' => ['blocked,deleted::notIn', Operator::NotIn, ['blocked', 'deleted']],
            'escaped comma in list' => ['a\\,b,c::in', Operator::In, ['a,b', 'c']],
            'between' => ['2026-10-01,2026-10-31::between', Operator::Between, ['2026-10-01', '2026-10-31']],
            'null check' => ['::null', Operator::Null, null],
            'not null check' => ['::notNull', Operator::NotNull, null],
            'null ignores value' => ['ignored::null', Operator::Null, null],
            'unknown suffix is literal' => ['value::bogus', Operator::Eq, 'value::bogus'],
            'only last separator counts' => ['a::b::eq', Operator::Eq, 'a::b'],
            'json list is in' => [['a', 'b'], Operator::In, ['a', 'b']],
            'json null is a null check' => [null, Operator::Null, null],
            'int is eq' => [5, Operator::Eq, 5],
            'bool is eq' => [true, Operator::Eq, true],
            'float is eq' => [1.5, Operator::Eq, 1.5],
            'explicit operator' => [['operator' => 'gte', 'value' => 5], Operator::Gte, 5],
            'explicit list from string' => [['operator' => 'in', 'value' => 'a,b'], Operator::In, ['a', 'b']],
            'explicit list from array' => [['operator' => 'notIn', 'value' => ['a']], Operator::NotIn, ['a']],
            'explicit null takes no value' => [['operator' => 'null', 'value' => 'x'], Operator::Null, null],
        ];
    }

    #[DataProvider('invalid')]
    public function test_it_rejects_invalid_values(mixed $raw): void
    {
        $this->expectException(ValidationFailedException::class);

        (new ValueGrammar)->parse($raw, 'field');
    }

    /** @return array<string, array{mixed}> */
    public static function invalid(): array
    {
        return [
            'unknown explicit operator' => [['operator' => 'regexp', 'value' => 'x']],
            'non string operator' => [['operator' => 5, 'value' => 'x']],
            'object without operator' => [['foo' => 'bar']],
            'extra keys' => [['operator' => 'eq', 'value' => 1, 'extra' => true]],
            'object value' => [new \stdClass],
        ];
    }

    public function test_error_messages_are_keyed_by_the_field(): void
    {
        try {
            (new ValueGrammar)->parse(['operator' => 'nope'], 'status');
            $this->fail('Expected exception');
        } catch (ValidationFailedException $e) {
            $this->assertArrayHasKey('status', $e->errors());
            $this->assertSame(422, $e->status());
        }
    }
}
