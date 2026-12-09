<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnumsTest extends TestCase
{
    public function test_string_fields_support_pattern_operators_but_not_comparisons(): void
    {
        $operators = Operator::forType(FieldType::String);

        $this->assertContains(Operator::Contains, $operators);
        $this->assertContains(Operator::StartsWith, $operators);
        $this->assertContains(Operator::Like, $operators);
        $this->assertNotContains(Operator::Gt, $operators);
    }

    public function test_numeric_fields_support_comparisons_but_not_patterns(): void
    {
        foreach ([FieldType::Integer, FieldType::Numeric] as $type) {
            $operators = Operator::forType($type);

            $this->assertContains(Operator::Gte, $operators);
            $this->assertContains(Operator::Between, $operators);
            $this->assertNotContains(Operator::Contains, $operators);
        }
    }

    public function test_boolean_and_json_fields_are_restricted(): void
    {
        $this->assertSame([Operator::Eq, Operator::Neq, Operator::Null, Operator::NotNull], Operator::forType(FieldType::Boolean));
        $this->assertSame([Operator::Null, Operator::NotNull], Operator::forType(FieldType::Json));
    }

    public function test_date_fields_support_ranges_but_not_lists(): void
    {
        $operators = Operator::forType(FieldType::DateTime);

        $this->assertContains(Operator::Between, $operators);
        $this->assertNotContains(Operator::In, $operators);
        $this->assertTrue(Operator::Gte->appliesTo(FieldType::Date));
        $this->assertFalse(Operator::Contains->appliesTo(FieldType::Date));
    }

    #[DataProvider('operatorNames')]
    public function test_operator_names_are_exact_and_case_sensitive(string $name, ?Operator $expected): void
    {
        $this->assertSame($expected, Operator::tryFromInput($name));
    }

    /** @return array<string, array{string, ?Operator}> */
    public static function operatorNames(): array
    {
        return [
            'eq' => ['eq', Operator::Eq],
            'notIn' => ['notIn', Operator::NotIn],
            'startsWith' => ['startsWith', Operator::StartsWith],
            'wrong case' => ['NOTIN', null],
            'snake case' => ['not_in', null],
            'unknown' => ['regexp', null],
            'empty' => ['', null],
        ];
    }

    public function test_list_and_value_semantics(): void
    {
        $this->assertTrue(Operator::In->isList());
        $this->assertTrue(Operator::Between->isList());
        $this->assertFalse(Operator::Eq->isList());
        $this->assertFalse(Operator::Null->takesValue());
        $this->assertFalse(Operator::NotNull->takesValue());
        $this->assertTrue(Operator::Like->takesValue());
    }

    public function test_sql_comparison_only_exists_for_scalar_comparisons(): void
    {
        $this->assertSame('>=', Operator::Gte->sqlComparison());
        $this->assertSame('!=', Operator::Neq->sqlComparison());
        $this->assertNull(Operator::In->sqlComparison());
        $this->assertNull(Operator::Contains->sqlComparison());
    }

    public function test_actions_accept_get_as_an_alias_for_read(): void
    {
        $this->assertSame(Action::Read, Action::fromInput('get'));
        $this->assertSame(Action::Read, Action::fromInput(' READ '));
        $this->assertSame(Action::Create, Action::fromInput('create'));
        $this->assertNull(Action::fromInput('drop'));
        $this->assertFalse(Action::Read->isWrite());
        $this->assertTrue(Action::Delete->isWrite());
    }

    public function test_metadata_only_modes_do_not_return_records(): void
    {
        $this->assertFalse(ResponseMode::ColumnData->returnsRecords());
        $this->assertFalse(ResponseMode::FormData->returnsRecords());
        $this->assertTrue(ResponseMode::FullInfo->returnsRecords());
        $this->assertFalse(ResponseMode::DataOnlySlim->includesRootInfo());
        $this->assertTrue(ResponseMode::DataOnly->includesRootInfo());
        $this->assertSame(['form', 'endpoint', 'columns', 'defaultParameters'], ResponseMode::FullInfo->metaSections());
        $this->assertSame([], ResponseMode::DataOnlySlim->metaSections());
    }

    public function test_field_type_helpers(): void
    {
        $this->assertTrue(FieldType::Text->isTextual());
        $this->assertTrue(FieldType::Numeric->isNumber());
        $this->assertTrue(FieldType::DateTime->isTemporal());
        $this->assertFalse(FieldType::Boolean->isNumber());
    }
}
