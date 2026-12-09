<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\Filter\RelationshipFilter;
use CoreIntegration\LaravelApi\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class FilterParserTest extends TestCase
{
    public function test_empty_input_produces_an_empty_group(): void
    {
        $this->assertTrue(Factory::filterParser()->parse(null)->isEmpty());
        $this->assertTrue(Factory::filterParser()->parse([])->isEmpty());
    }

    public function test_shorthand_map_becomes_an_and_group(): void
    {
        $group = Factory::filterParser()->parse(['status' => 'open', 'total' => '100::gte']);

        $this->assertSame('and', $group->boolean);
        $this->assertCount(2, $group->nodes);
        $this->assertEquals(new FilterCondition('status', Operator::Eq, 'open'), $group->nodes[0]);
        $this->assertEquals(new FilterCondition('total', Operator::Gte, '100'), $group->nodes[1]);
    }

    public function test_a_single_condition_is_wrapped_in_a_group(): void
    {
        $group = Factory::filterParser()->parse(['status' => 'open']);

        $this->assertCount(1, $group->nodes);
        $this->assertInstanceOf(FilterCondition::class, $group->nodes[0]);
    }

    public function test_verbose_list_is_equivalent_to_shorthand(): void
    {
        $verbose = Factory::filterParser()->parse([
            ['field' => 'status', 'operator' => 'eq', 'value' => 'open'],
            ['field' => 'total', 'operator' => 'gte', 'value' => 100],
        ]);
        $shorthand = Factory::filterParser()->parse(['status' => 'open', 'total' => '100::gte']);

        $this->assertSame('and', $verbose->boolean);
        $this->assertEquals($shorthand->nodes[0], $verbose->nodes[0]);
        $this->assertSame(Operator::Gte, $verbose->nodes[1]->operator);
        $this->assertSame(100, $verbose->nodes[1]->value);
    }

    public function test_verbose_condition_defaults_to_eq_and_splits_list_strings(): void
    {
        $group = Factory::filterParser()->parse([
            ['field' => 'status', 'value' => 'open'],
            ['field' => 'state', 'operator' => 'in', 'value' => 'UT,ID'],
            ['field' => 'deleted_at', 'operator' => 'null'],
        ]);

        $this->assertSame(Operator::Eq, $group->nodes[0]->operator);
        $this->assertSame(['UT', 'ID'], $group->nodes[1]->value);
        $this->assertSame(Operator::Null, $group->nodes[2]->operator);
        $this->assertNull($group->nodes[2]->value);
    }

    public function test_or_group(): void
    {
        $group = Factory::filterParser()->parse(['or' => [['status' => 'pending'], ['total' => '5000::gte']]]);

        $this->assertSame('or', $group->boolean);
        $this->assertCount(2, $group->nodes);
    }

    public function test_complex_nested_shorthand_from_the_specification(): void
    {
        $group = Factory::filterParser()->parse(['and' => [
            ['active' => true],
            ['or' => [
                ['state' => 'UT'],
                ['state' => 'ID'],
                ['state' => 'WY', 'customer_type' => 'commercial'],
            ]],
            ['or' => [
                ['lifetime_value' => '10000::gte'],
                ['orders_count' => '10::gte', 'last_order_at' => '2026-01-01::gte'],
            ]],
            ['status' => 'blocked,deleted::notIn'],
        ]]);

        $this->assertSame('and', $group->boolean);
        $this->assertCount(4, $group->nodes);

        $states = $group->nodes[1];
        $this->assertSame('or', $states->boolean);
        $this->assertCount(3, $states->nodes);
        $this->assertSame('and', $states->nodes[2]->boolean);
        $this->assertCount(2, $states->nodes[2]->nodes);

        $value = $group->nodes[2];
        $this->assertSame('or', $value->boolean);
        $this->assertSame('and', $value->nodes[1]->boolean);

        $this->assertEquals(new FilterCondition('status', Operator::NotIn, ['blocked', 'deleted']), $group->nodes[3]);
    }

    public function test_relationship_filter_node(): void
    {
        $group = Factory::filterParser()->parse([
            'relationship' => ['name' => 'orders', 'where' => ['status' => 'open'], 'count' => '2::gte'],
        ]);

        $node = $group->nodes[0];
        $this->assertInstanceOf(RelationshipFilter::class, $node);
        $this->assertSame('orders', $node->relationship);
        $this->assertSame(Operator::Gte, $node->countOperator);
        $this->assertSame(2, $node->count);
        $this->assertSame(Operator::Eq, $node->where->nodes[0]->operator);
    }

    public function test_where_has_map(): void
    {
        $filters = Factory::filterParser()->parseWhereHas(['orders' => ['status' => 'open', 'count' => '2::gte'], 'addresses' => []]);

        $this->assertCount(2, $filters);
        $this->assertSame('orders', $filters[0]->relationship);
        $this->assertSame(2, $filters[0]->count);
        $this->assertCount(1, $filters[0]->where->nodes);
        $this->assertNull($filters[1]->countOperator);
        $this->assertTrue($filters[1]->where->isEmpty());
    }

    public function test_relationship_count_defaults_to_exact_equality_for_bare_numbers(): void
    {
        $filter = Factory::filterParser()->parseWhereHas(['orders' => ['count' => '0']])[0];

        $this->assertSame(Operator::Eq, $filter->countOperator);
        $this->assertSame(0, $filter->count);
    }

    public function test_invalid_relationship_counts_are_rejected(): void
    {
        foreach (['abc', '-1', '1.5', '1,2::between', '5::contains'] as $count) {
            try {
                Factory::filterParser()->parseWhereHas(['orders' => ['count' => $count]]);
                $this->fail("Expected '{$count}' to be rejected");
            } catch (ValidationFailedException $e) {
                $this->assertArrayHasKey('count', $e->errors());
            }
        }
    }

    public function test_group_must_be_a_list(): void
    {
        $this->expectException(BadRequestException::class);

        Factory::filterParser()->parse(['and' => ['status' => 'x']]);
    }

    public function test_scalar_filter_tree_is_rejected(): void
    {
        $this->expectException(BadRequestException::class);

        Factory::filterParser()->parse('status=open');
    }

    public function test_field_names_are_validated(): void
    {
        $this->expectException(BadRequestException::class);

        Factory::filterParser()->parse(['status; DROP TABLE users' => 'x']);
    }

    public function test_relationship_node_shape_is_validated(): void
    {
        $this->expectException(BadRequestException::class);

        Factory::filterParser()->parse(['relationship' => ['name' => 'orders', 'sql' => 'x']]);
    }

    public function test_nesting_depth_is_limited(): void
    {
        $tree = ['status' => 'x'];
        for ($i = 0; $i < 5; $i++) {
            $tree = ['and' => [$tree]];
        }

        $this->expectException(ValidationFailedException::class);

        Factory::filterParser(['limits' => ['max_filter_depth' => 3, 'max_filter_nodes' => 100]])->parse($tree);
    }

    public function test_node_count_is_limited(): void
    {
        $filters = [];
        for ($i = 0; $i < 20; $i++) {
            $filters['field'.$i] = 'x';
        }

        $this->expectException(ValidationFailedException::class);

        Factory::filterParser(['limits' => ['max_filter_depth' => 8, 'max_filter_nodes' => 10]])->parse($filters);
    }

    public function test_the_node_budget_is_shared_by_siblings(): void
    {
        $siblings = array_map(fn ($i) => ['f'.$i => 'x'], range(1, 80));

        $this->expectException(ValidationFailedException::class);

        Factory::filterParser(['limits' => ['max_filter_depth' => 8, 'max_filter_nodes' => 100]])->parse(['or' => $siblings]);
    }

    public function test_wide_but_small_trees_are_accepted(): void
    {
        $siblings = array_map(fn ($i) => ['f'.$i => 'x'], range(1, 40));

        $group = Factory::filterParser(['limits' => ['max_filter_depth' => 8, 'max_filter_nodes' => 100]])->parse(['or' => $siblings]);

        $this->assertCount(40, $group->nodes);
    }

    public function test_group_helpers(): void
    {
        $group = new FilterGroup('and', [
            new FilterCondition('a', Operator::Eq, 1),
            new FilterGroup('or', [new FilterCondition('b', Operator::Eq, 2), new RelationshipFilter('orders', new FilterGroup('and', [new FilterCondition('c', Operator::Eq, 3)]))]),
        ]);

        $this->assertFalse($group->isEmpty());
        $this->assertSame(5, $group->count());
        $this->assertCount(3, $group->and(new FilterCondition('d', Operator::Eq, 4))->nodes);
    }
}
