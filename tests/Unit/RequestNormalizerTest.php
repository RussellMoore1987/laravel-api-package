<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\RelationshipFilter;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Tests\Support\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestNormalizerTest extends TestCase
{
    /** @param array<string, mixed> $raw */
    private function normalize(array $raw, string $name = 'customers'): InternalRequest
    {
        return Factory::normalizer()->normalize($name, $raw);
    }

    public function test_an_empty_request_reads_the_resource_named_like_the_request(): void
    {
        $request = $this->normalize([]);

        $this->assertSame('customers', $request->resource);
        $this->assertSame(Action::Read, $request->action);
        $this->assertTrue($request->filters->isEmpty());
        $this->assertSame(InternalRequest::TRANSPORT_CONTEXT, $request->transport);
        $this->assertTrue($request->usesPaginator());
    }

    public function test_an_alias_requires_an_explicit_resource(): void
    {
        $request = $this->normalize(['resource' => 'customers', 'status' => 'active'], 'activeCustomers');

        $this->assertSame('activeCustomers', $request->name);
        $this->assertSame('customers', $request->resource);
    }

    public function test_the_engine_does_not_guess_singular_resource_names(): void
    {
        $request = $this->normalize(['id' => 5], 'customer');

        $this->assertSame('customer', $request->resource);
    }

    public function test_non_reserved_properties_are_shorthand_filters(): void
    {
        $request = $this->normalize(['status' => 'active', 'state' => 'UT', 'total' => '100::gte', 'page' => 2]);

        $this->assertCount(3, $request->filters->nodes);
        $this->assertEquals(new FilterCondition('total', Operator::Gte, '100'), $request->filters->nodes[2]);
        $this->assertSame(2, $request->page);
    }

    public function test_explicit_flat_filter_object_handles_reserved_column_names(): void
    {
        $request = $this->normalize(['filter' => ['page' => 'home', 'include' => 'x']]);

        $this->assertCount(2, $request->filters->nodes);
        $this->assertSame('page', $request->filters->nodes[0]->field);
        $this->assertNull($request->page);
        $this->assertSame([], $request->includes);
    }

    public function test_all_filter_sources_are_combined_with_and(): void
    {
        $request = $this->normalize([
            'status' => 'active',
            'filters' => [['field' => 'total', 'operator' => 'gt', 'value' => 5]],
            'or' => [['state' => 'UT'], ['state' => 'ID']],
            'whereHas' => ['orders' => ['status' => 'open']],
        ]);

        $this->assertSame('and', $request->filters->boolean);
        $this->assertCount(4, $request->filters->nodes);
        $this->assertInstanceOf(RelationshipFilter::class, $request->filters->nodes[3]);
    }

    public function test_get_is_an_alias_for_read(): void
    {
        $this->assertSame(Action::Read, $this->normalize(['action' => 'get'])->action);
        $this->assertSame(Action::Create, $this->normalize(['action' => 'create', 'data' => ['a' => 1]])->action);
    }

    public function test_unknown_actions_are_rejected(): void
    {
        $this->expectException(BadRequestException::class);

        $this->normalize(['action' => 'truncate']);
    }

    public function test_ids_must_be_scalar(): void
    {
        $this->expectException(BadRequestException::class);

        $this->normalize(['id' => [1, 2]]);
    }

    public function test_columns_accept_strings_lists_and_the_fields_alias(): void
    {
        $this->assertSame(['id', 'first_name'], $this->normalize(['columns' => 'id, first_name'])->columns);
        $this->assertSame(['id', 'email'], $this->normalize(['columns' => ['id', 'email']])->columns);
        $this->assertSame(['id', 'last_name'], $this->normalize(['fields' => 'id,last_name'])->columns);
        $this->assertSame(['id'], $this->normalize(['columns' => 'id,id'])->columns);
        $this->assertNull($this->normalize([])->columns);
    }

    #[DataProvider('invalidColumns')]
    public function test_invalid_columns_are_rejected(mixed $columns): void
    {
        $this->expectException(ApiException::class);

        $this->normalize(['columns' => $columns]);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidColumns(): array
    {
        return [
            'empty list' => [[]],
            'number' => [5],
            'sql fragment' => ['id; DROP TABLE users'],
            'dotted' => ['customers.password'],
            'nested' => [[['id']]],
            'assoc' => [['a' => 'b']],
        ];
    }

    public function test_order_by_accepts_all_documented_syntaxes(): void
    {
        $this->assertSame('desc', $this->normalize(['orderBy' => 'created_at::desc'])->orderBy[0]->direction);
        $this->assertSame('asc', $this->normalize(['orderBy' => 'last_name'])->orderBy[0]->direction);

        $multiple = $this->normalize(['orderBy' => 'last_name::asc,first_name::DESC'])->orderBy;
        $this->assertSame(['last_name', 'first_name'], [$multiple[0]->field, $multiple[1]->field]);
        $this->assertSame('desc', $multiple[1]->direction);

        $list = $this->normalize(['orderBy' => ['last_name::asc', 'first_name::asc']])->orderBy;
        $this->assertCount(2, $list);

        $sort = $this->normalize(['sort' => ['last_name', '-created_at']])->orderBy;
        $this->assertSame('desc', $sort[1]->direction);
        $this->assertSame('created_at', $sort[1]->field);
    }

    #[DataProvider('invalidOrder')]
    public function test_invalid_ordering_is_rejected(mixed $orderBy): void
    {
        $this->expectException(ApiException::class);

        $this->normalize(['orderBy' => $orderBy]);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidOrder(): array
    {
        return [
            'bad direction' => ['name::sideways'],
            'injection' => ['name; DROP'],
            'number' => [5],
            'assoc' => [['a' => 'asc']],
            'list with number' => [[5]],
        ];
    }

    public function test_pagination_values_are_parsed(): void
    {
        $request = $this->normalize(['page' => '2', 'perPage' => 50, 'limit' => 10, 'offset' => 0]);

        $this->assertSame([2, 50, 10, 0], [$request->page, $request->perPage, $request->limit, $request->offset]);
    }

    #[DataProvider('invalidNumbers')]
    public function test_invalid_pagination_values_are_rejected(string $key, mixed $value): void
    {
        try {
            $this->normalize([$key => $value]);
            $this->fail('Expected rejection');
        } catch (ValidationFailedException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidNumbers(): array
    {
        return [
            'zero page' => ['page', 0],
            'negative page' => ['page', -1],
            'text page' => ['page', 'abc'],
            'float perPage' => ['perPage', 1.5],
            'zero limit' => ['limit', 0],
            'negative offset' => ['offset', -5],
            'array page' => ['page', [1]],
            'huge number' => ['page', '99999999999999999999'],
        ];
    }

    public function test_paginator_mode_is_selected_unless_only_limit_or_offset_is_given(): void
    {
        $this->assertTrue($this->normalize([])->usesPaginator());
        $this->assertTrue($this->normalize(['page' => 1])->usesPaginator());
        $this->assertTrue($this->normalize(['perPage' => 5, 'limit' => 3])->usesPaginator());
        $this->assertFalse($this->normalize(['limit' => 3])->usesPaginator());
        $this->assertFalse($this->normalize(['offset' => 3])->usesPaginator());
    }

    public function test_simple_includes(): void
    {
        $includes = $this->normalize(['include' => 'addresses,orders'])->includes;

        $this->assertSame(['addresses', 'orders'], array_map(fn ($i) => $i->name, $includes));
        $this->assertCount(2, $this->normalize(['include' => ['addresses', 'orders']])->includes);
    }

    public function test_dotted_include_paths_build_a_tree(): void
    {
        $includes = $this->normalize(['include' => 'orders.items.product,addresses'])->includes;

        $this->assertCount(2, $includes);
        $this->assertSame('orders', $includes[0]->name);
        $this->assertSame('items', $includes[0]->children[0]->name);
        $this->assertSame('product', $includes[0]->children[0]->children[0]->name);
        $this->assertSame(3, $includes[0]->depth());
        $this->assertSame(3, $includes[0]->count());
        $this->assertSame(1, $includes[1]->depth());
    }

    public function test_include_options_support_columns_filters_ordering_and_nesting(): void
    {
        $includes = $this->normalize(['include' => [
            'orders' => [
                'columns' => ['id', 'status'],
                'status' => 'open',
                'total' => '10::gte',
                'orderBy' => 'created_at::desc',
                'include' => ['items' => ['fields' => 'id,quantity']],
            ],
            'addresses' => true,
        ]])->includes;

        $orders = $includes[0];
        $this->assertSame(['id', 'status'], $orders->columns);
        $this->assertCount(2, $orders->filters->nodes);
        $this->assertSame('desc', $orders->orderBy[0]->direction);
        $this->assertSame('items', $orders->children[0]->name);
        $this->assertSame(['id', 'quantity'], $orders->children[0]->columns);
        $this->assertNull($includes[1]->columns);
    }

    public function test_the_relationships_property_adds_options_to_includes(): void
    {
        $includes = $this->normalize([
            'include' => 'orders',
            'relationships' => ['orders' => ['columns' => 'id,status', 'status' => 'open', 'orderBy' => 'created_at::desc']],
        ])->includes;

        $this->assertCount(1, $includes);
        $this->assertSame(['id', 'status'], $includes[0]->columns);
        $this->assertSame('status', $includes[0]->filters->nodes[0]->field);
    }

    #[DataProvider('invalidIncludes')]
    public function test_invalid_includes_are_rejected(mixed $include): void
    {
        $this->expectException(ApiException::class);

        $this->normalize(['include' => $include]);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidIncludes(): array
    {
        return [
            'number' => [5],
            'bad name' => ['orders;drop'],
            'bad segment' => ['orders..items'],
            'scalar options' => [['orders' => 'yes']],
        ];
    }

    public function test_bulk_create(): void
    {
        $request = $this->normalize(['action' => 'create', 'bulk' => true, 'allOrNothing' => false, 'data' => [['a' => 1], ['a' => 2]]]);

        $this->assertTrue($request->bulk);
        $this->assertFalse($request->allOrNothing);
        $this->assertCount(2, $request->items);
        $this->assertSame(['a' => 2], $request->items[1]->data);
        $this->assertSame([], $request->data);
    }

    public function test_bulk_defaults_to_all_or_nothing(): void
    {
        $this->assertTrue($this->normalize(['action' => 'create', 'bulk' => true, 'data' => [['a' => 1]]])->allOrNothing);
    }

    public function test_bulk_update_and_delete_shapes(): void
    {
        $update = $this->normalize(['action' => 'update', 'bulk' => true, 'data' => [['id' => 5, 'data' => ['status' => 'x']]]]);
        $this->assertSame(5, $update->items[0]->id);
        $this->assertSame(['status' => 'x'], $update->items[0]->data);

        $delete = $this->normalize(['action' => 'delete', 'bulk' => true, 'ids' => [1, 2, 3]]);
        $this->assertSame([1, 2, 3], array_map(fn ($i) => $i->id, $delete->items));

        $deleteByData = $this->normalize(['action' => 'delete', 'bulk' => true, 'data' => [['id' => 9]]]);
        $this->assertSame(9, $deleteByData->items[0]->id);
    }

    #[DataProvider('invalidBulk')]
    public function test_invalid_bulk_requests_are_rejected(array $raw): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->normalize($raw);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidBulk(): array
    {
        return [
            'bulk read' => [['bulk' => true, 'data' => [['a' => 1]]]],
            'empty list' => [['action' => 'create', 'bulk' => true, 'data' => []]],
            'not a list' => [['action' => 'create', 'bulk' => true, 'data' => ['a' => 1]]],
            'item not an object' => [['action' => 'create', 'bulk' => true, 'data' => ['text']]],
            'update item without id' => [['action' => 'update', 'bulk' => true, 'data' => [['data' => ['a' => 1]]]]],
            'update item without data' => [['action' => 'update', 'bulk' => true, 'data' => [['id' => 1]]]],
            'delete item not scalar' => [['action' => 'delete', 'bulk' => true, 'ids' => [[1]]]],
            'list without bulk flag' => [['action' => 'create', 'data' => [['a' => 1]]]],
        ];
    }

    public function test_bulk_size_is_limited(): void
    {
        $normalizer = Factory::normalizer(['limits' => ['max_filter_depth' => 8, 'max_filter_nodes' => 100, 'max_bulk_items' => 2]]);

        $this->expectException(ValidationFailedException::class);

        $normalizer->normalize('customers', ['action' => 'create', 'bulk' => true, 'data' => [['a' => 1], ['a' => 2], ['a' => 3]]]);
    }

    public function test_custom_actions_need_a_valid_name(): void
    {
        $request = $this->normalize(['action' => 'custom', 'customAction' => 'archiveCustomer', 'id' => 5]);
        $this->assertSame('archiveCustomer', $request->customAction);

        $this->expectException(ValidationFailedException::class);
        $this->normalize(['action' => 'custom']);
    }

    public function test_trashed_option_is_validated(): void
    {
        $this->assertSame('only', $this->normalize(['trashed' => 'only'])->trashed);

        $this->expectException(ValidationFailedException::class);
        $this->normalize(['trashed' => 'everything']);
    }

    public function test_method_calls(): void
    {
        $this->assertSame(['fullName', 'lifetime'], $this->normalize(['methodCalls' => 'fullName, lifetime'])->methodCalls);
        $this->assertSame(['a'], $this->normalize(['methodCalls' => ['a', 'a']])->methodCalls);

        $this->expectException(ValidationFailedException::class);
        $this->normalize(['methodCalls' => 'getAttribute(x)']);
    }

    public function test_boolean_controls_are_validated(): void
    {
        $this->assertTrue($this->normalize(['single' => 'true'])->single);
        $this->assertTrue($this->normalize(['single' => 1])->single);
        $this->assertFalse($this->normalize(['single' => false])->single);
        $this->assertTrue($this->normalize(['action' => 'update', 'replace' => true, 'id' => 1])->replace);

        $this->expectException(BadRequestException::class);
        $this->normalize(['single' => 'maybe']);
    }

    public function test_data_must_be_an_object(): void
    {
        $this->expectException(BadRequestException::class);

        $this->normalize(['action' => 'create', 'data' => 'text']);
    }

    public function test_mass_update_is_an_update_without_an_id(): void
    {
        $this->assertTrue($this->normalize(['action' => 'update', 'status' => 'x', 'data' => ['a' => 1]])->isMassUpdate());
        $this->assertFalse($this->normalize(['action' => 'update', 'id' => 5, 'data' => ['a' => 1]])->isMassUpdate());
    }

    public function test_the_resource_name_is_validated(): void
    {
        $this->expectException(BadRequestException::class);

        $this->normalize(['resource' => '../etc/passwd']);
    }
}
