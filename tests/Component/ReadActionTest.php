<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use CoreIntegration\LaravelApi\Auth\Actor;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Tag;
use CoreIntegration\LaravelApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ReadActionTest extends TestCase
{
    /** @return list<string> */
    private function names(array $raw, ?string $column = 'last_name', array $rules = []): array
    {
        $result = $this->runRequest($raw, context: $this->apiContext($rules));
        $this->assertTrue($result->success, json_encode($result->errors));

        return array_map(fn ($row) => $row[$column], $result->data);
    }

    private function seedCustomers(): void
    {
        $this->makeCustomer(['first_name' => 'Ann', 'last_name' => 'Adams', 'state' => 'UT', 'status' => 'active', 'active' => true, 'orders_count' => 1, 'lifetime_value' => 100, 'email' => 'ann@example.com', 'last_order_at' => '2026-01-10 10:00:00']);
        $this->makeCustomer(['first_name' => 'Bob', 'last_name' => 'Brown', 'state' => 'ID', 'status' => 'inactive', 'active' => true, 'orders_count' => 5, 'lifetime_value' => 2500.50, 'email' => null, 'last_order_at' => '2026-02-10 10:00:00']);
        $this->makeCustomer(['first_name' => 'Cy', 'last_name' => 'Clark', 'state' => 'WY', 'customer_type' => 'commercial', 'status' => 'active', 'active' => false, 'orders_count' => 12, 'lifetime_value' => 15000, 'email' => 'cy@corp.test', 'last_order_at' => '2026-03-10 10:00:00']);
        $this->makeCustomer(['first_name' => 'Di', 'last_name' => 'Davis', 'state' => 'WY', 'customer_type' => 'residential', 'status' => 'archived', 'active' => true, 'orders_count' => 0, 'lifetime_value' => 0, 'email' => 'di@example.com']);
    }

    public function test_it_returns_a_paginated_collection_of_readable_columns_only(): void
    {
        $this->seedCustomers();

        $result = $this->runRequest([]);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->status);
        $this->assertCount(4, $result->data);
        $this->assertSame(4, $result->pagination['totalItems']);
        $this->assertSame(25, $result->pagination['perPage']);
        $this->assertEqualsCanonicalizing(
            ['id', 'first_name', 'last_name', 'email', 'status', 'state', 'customer_type', 'active', 'lifetime_value', 'orders_count', 'last_order_at', 'assigned_user_id', 'notes', 'created_at', 'updated_at', 'deleted_at'],
            array_keys($result->data[0]),
        );
    }

    public function test_hidden_restricted_and_unlisted_columns_are_never_returned(): void
    {
        $this->makeCustomer(['password' => 'secret-hash', 'internal_score' => 99, 'is_admin' => true]);

        $row = $this->runRequest([])->data[0];

        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('internal_score', $row);
        $this->assertArrayNotHasKey('is_admin', $row);
    }

    public function test_values_use_model_casts(): void
    {
        $this->makeCustomer(['active' => true, 'lifetime_value' => 12.5, 'last_order_at' => '2026-01-10 10:00:00']);

        $row = $this->runRequest([])->data[0];

        $this->assertTrue($row['active']);
        $this->assertSame('12.50', $row['lifetime_value']);
        $this->assertStringStartsWith('2026-01-10T10:00:00', $row['last_order_at']);
    }

    public function test_column_selection(): void
    {
        $this->seedCustomers();

        $row = $this->runRequest(['columns' => 'id,first_name'])->data[0];

        $this->assertSame(['id', 'first_name'], array_keys($row));
    }

    #[DataProvider('unavailableColumns')]
    public function test_unavailable_columns_are_rejected(string $column): void
    {
        $result = $this->runRequest(['columns' => $column]);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey('columns', $result->errors);
    }

    /** @return array<string, array{string}> */
    public static function unavailableColumns(): array
    {
        return [
            'never exposed' => ['password'],
            'restricted' => ['internal_score'],
            'not configured' => ['is_admin'],
            'not a column' => ['nonsense'],
        ];
    }

    /** @param array<string, mixed> $filter @param list<string> $expected */
    #[DataProvider('filters')]
    public function test_filter_operators(array $filter, array $expected): void
    {
        $this->seedCustomers();

        $this->assertEqualsCanonicalizing($expected, $this->names($filter));
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function filters(): array
    {
        return [
            'eq' => [['state' => 'UT'], ['Adams']],
            'eq explicit' => [['state' => 'UT::eq'], ['Adams']],
            'neq' => [['status' => 'active::neq'], ['Brown', 'Davis']],
            'gt' => [['orders_count' => '5::gt'], ['Clark']],
            'gte' => [['orders_count' => '5::gte'], ['Brown', 'Clark']],
            'lt' => [['orders_count' => '1::lt'], ['Davis']],
            'lte' => [['orders_count' => '1::lte'], ['Adams', 'Davis']],
            'decimal gte' => [['lifetime_value' => '2500.50::gte'], ['Brown', 'Clark']],
            'in shorthand' => [['state' => ['UT', 'ID']], ['Adams', 'Brown']],
            'in suffix' => [['state' => 'UT,ID::in'], ['Adams', 'Brown']],
            'notIn' => [['status' => 'inactive,archived::notIn'], ['Adams', 'Clark']],
            'empty in matches nothing' => [['state' => []], []],
            'contains' => [['last_name' => 'la::contains'], ['Clark']],
            'startsWith' => [['last_name' => 'D::startsWith'], ['Davis']],
            'endsWith' => [['last_name' => 'wn::endsWith'], ['Brown']],
            'like' => [['last_name' => '_r%::like'], ['Brown']],
            'between numbers' => [['orders_count' => '1,5::between'], ['Adams', 'Brown']],
            'between dates' => [['last_order_at' => '2026-01-01,2026-02-28::between'], ['Adams', 'Brown']],
            'date comparison' => [['last_order_at' => '2026-02-01::gte'], ['Brown', 'Clark']],
            'null' => [['email' => '::null'], ['Brown']],
            'notNull' => [['email' => '::notNull'], ['Adams', 'Clark', 'Davis']],
            'json null' => [['email' => null], ['Brown']],
            'boolean false' => [['active' => false], ['Clark']],
            'boolean string' => [['active' => 'true'], ['Adams', 'Brown', 'Davis']],
            'multiple conditions are anded' => [['state' => 'WY', 'status' => 'active'], ['Clark']],
            'contains on email' => [['email' => 'corp::contains'], ['Clark']],
        ];
    }

    public function test_like_wildcards_in_contains_are_escaped(): void
    {
        $this->makeCustomer(['last_name' => '100% sure']);
        $this->makeCustomer(['last_name' => 'a_b']);
        $this->makeCustomer(['last_name' => 'axb']);
        $this->makeCustomer(['last_name' => 'plain']);

        $this->assertSame(['100% sure'], $this->names(['last_name' => '%::contains']));
        $this->assertSame(['a_b'], $this->names(['last_name' => '_::contains']));
        $this->assertSame(['a_b'], $this->names(['last_name' => 'a_::startsWith']));
        $this->assertEqualsCanonicalizing([], $this->names(['last_name' => '|::contains']));
    }

    public function test_the_like_operator_keeps_wildcards_but_is_still_parameterised(): void
    {
        $this->makeCustomer(['last_name' => "O'Brien"]);

        $this->assertSame(["O'Brien"], $this->names(['last_name' => "O'%::like"]));
        $this->assertSame([], $this->names(['last_name' => "x' OR '1'='1::like"]));
    }

    public function test_boolean_groups_match_the_specification_example(): void
    {
        $this->seedCustomers();

        $names = $this->names(['and' => [
            ['status' => 'archived,inactive::notIn'],
            ['or' => [
                ['state' => 'UT'],
                ['state' => 'ID'],
                ['state' => 'WY', 'customer_type' => 'commercial'],
            ]],
            ['or' => [
                ['lifetime_value' => '10000::gte'],
                ['orders_count' => '1::gte', 'last_order_at' => '2026-01-01::gte'],
            ]],
        ]]);

        $this->assertEqualsCanonicalizing(['Adams', 'Clark'], $names);
    }

    public function test_or_at_the_top_level_does_not_escape_permission_constraints(): void
    {
        $actor = new Actor(Actor::TYPE_CLIENT, 7, 'Rep');
        $this->makeCustomer(['last_name' => 'Mine', 'assigned_user_id' => 7]);
        $this->makeCustomer(['last_name' => 'Theirs', 'assigned_user_id' => 8]);

        $rules = ['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]];
        $result = $this->runRequest(['or' => [['last_name' => 'Mine'], ['last_name' => 'Theirs']]], context: $this->apiContext($rules, actor: $actor));

        $this->assertSame(['Mine'], array_column($result->data, 'last_name'));
    }

    public function test_verbose_filters_work_the_same_as_shorthand(): void
    {
        $this->seedCustomers();

        $names = $this->names(['filters' => [
            ['field' => 'status', 'operator' => 'eq', 'value' => 'active'],
            ['field' => 'orders_count', 'operator' => 'gte', 'value' => 5],
        ]]);

        $this->assertSame(['Clark'], $names);
    }

    #[DataProvider('forbiddenFilters')]
    public function test_filters_on_unavailable_fields_or_operators_are_rejected(array $filter, string $errorKey): void
    {
        $result = $this->runRequest($filter);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey($errorKey, $result->errors);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function forbiddenFilters(): array
    {
        return [
            'never exposed field' => [['password' => 'x'], 'password'],
            'restricted field' => [['internal_score' => '1'], 'internal_score'],
            'unlisted field' => [['is_admin' => '1'], 'is_admin'],
            'unknown field' => [['nope' => '1'], 'nope'],
            'operator not allowed on field' => [['email' => 'x::startsWith'], 'email'],
            'comparison on string with limited operators' => [['status' => 'a::gt'], 'status'],
            'invalid integer' => [['orders_count' => 'abc'], 'orders_count'],
            'invalid date' => [['last_order_at' => 'not-a-date::gte'], 'last_order_at'],
            'invalid boolean' => [['active' => 'maybe'], 'active'],
            'between needs two values' => [['orders_count' => '1::between'], 'orders_count'],
        ];
    }

    public function test_ordering(): void
    {
        $this->seedCustomers();

        $this->assertSame(['Davis', 'Clark', 'Brown', 'Adams'], $this->names(['orderBy' => 'last_name::desc']));
        $this->assertSame(['Adams', 'Brown', 'Clark', 'Davis'], $this->names(['orderBy' => 'last_name']));
        $this->assertSame(['Clark', 'Brown', 'Adams', 'Davis'], $this->names(['orderBy' => 'orders_count::desc,last_name']));
        $this->assertSame(['Davis', 'Clark', 'Brown', 'Adams'], $this->names(['sort' => '-id']));
    }

    public function test_the_default_order_is_the_primary_key(): void
    {
        $this->seedCustomers();

        $ids = array_column($this->runRequest([])->data, 'id');
        $sorted = $ids;
        sort($sorted);

        $this->assertSame($sorted, $ids);
    }

    #[DataProvider('unorderableColumns')]
    public function test_ordering_by_unavailable_columns_is_rejected(string $column): void
    {
        $result = $this->runRequest(['orderBy' => $column]);

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('orderBy', $result->errors);
    }

    /** @return array<string, array{string}> */
    public static function unorderableColumns(): array
    {
        return ['never exposed' => ['password'], 'restricted' => ['internal_score'], 'unknown' => ['nope']];
    }

    public function test_non_sortable_fields_cannot_be_ordered(): void
    {
        $this->useResources(['customers' => ['model' => Customer::class, 'fields' => ['id::r', 'first_name' => ['sortable' => false]]]]);

        $result = $this->runRequest(['orderBy' => 'first_name']);

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('orderBy', $result->errors);
    }

    public function test_pagination(): void
    {
        foreach (range(1, 5) as $i) {
            $this->makeCustomer(['last_name' => "L{$i}"]);
        }

        $second = $this->runRequest(['perPage' => 2, 'page' => 2]);

        $this->assertSame(['L3', 'L4'], array_column($second->data, 'last_name'));
        $this->assertSame([2, 2, 5, 3, 1, 3], array_values([
            $second->pagination['currentPage'],
            $second->pagination['perPage'],
            $second->pagination['totalItems'],
            $second->pagination['lastPage'],
            $second->pagination['previousPage'],
            $second->pagination['nextPage'],
        ]));

        $beyond = $this->runRequest(['perPage' => 2, 'page' => 9]);
        $this->assertSame([], $beyond->data);
        $this->assertTrue($beyond->success);
    }

    public function test_limit_and_offset_do_not_return_pagination(): void
    {
        foreach (range(1, 5) as $i) {
            $this->makeCustomer(['last_name' => "L{$i}"]);
        }

        $result = $this->runRequest(['limit' => 2, 'offset' => 1]);

        $this->assertSame(['L2', 'L3'], array_column($result->data, 'last_name'));
        $this->assertNull($result->pagination);
    }

    public function test_page_size_is_capped(): void
    {
        $tooMany = $this->runRequest(['perPage' => 101]);
        $this->assertFalse($tooMany->success);
        $this->assertArrayHasKey('perPage', $tooMany->errors);

        $limit = $this->runRequest(['limit' => 101]);
        $this->assertArrayHasKey('limit', $limit->errors);

        $perResource = $this->runRequest(['perPage' => 51], 'products');
        $this->assertFalse($perResource->success);
        $this->assertStringContainsString('50', $perResource->errors['perPage'][0]);
    }

    public function test_single_returns_the_first_match_or_null(): void
    {
        $this->seedCustomers();

        $found = $this->runRequest(['state' => 'UT', 'single' => true]);
        $this->assertSame('Adams', $found->data['last_name']);
        $this->assertNull($found->pagination);

        $none = $this->runRequest(['state' => 'XX', 'single' => true]);
        $this->assertTrue($none->success);
        $this->assertNull($none->data);
    }

    public function test_lookup_by_id(): void
    {
        $customer = $this->makeCustomer(['last_name' => 'Solo']);

        $result = $this->runRequest(['id' => $customer->id]);

        $this->assertSame('Solo', $result->data['last_name']);
        $this->assertNull($result->pagination);
    }

    #[DataProvider('missingIds')]
    public function test_unknown_or_malformed_ids_are_not_found(mixed $id): void
    {
        $this->makeCustomer();

        $result = $this->runRequest(['id' => $id]);

        $this->assertFalse($result->success);
        $this->assertSame(404, $result->status);
    }

    /** @return array<string, array{mixed}> */
    public static function missingIds(): array
    {
        return [
            'missing' => [999999],
            'text' => ['abc'],
            'integer prefix (1abc must not match 1)' => ['1abc'],
            'sql' => ['1 OR 1=1'],
            'negative' => ['-1'],
        ];
    }

    public function test_the_id_lookup_still_honours_filters(): void
    {
        $customer = $this->makeCustomer(['state' => 'UT']);

        $this->assertTrue($this->runRequest(['id' => $customer->id, 'state' => 'UT'])->success);
        $this->assertSame(404, $this->runRequest(['id' => $customer->id, 'state' => 'ID'])->status);
    }

    public function test_soft_deleted_records_are_hidden_unless_requested(): void
    {
        $gone = $this->makeCustomer(['last_name' => 'Gone']);
        $this->makeCustomer(['last_name' => 'Here']);
        $gone->delete();

        $this->assertSame(['Here'], $this->names([]));
        $this->assertSame(['Gone'], $this->names(['trashed' => 'only']));
        $this->assertEqualsCanonicalizing(['Gone', 'Here'], $this->names(['trashed' => 'with']));
        $this->assertSame(404, $this->runRequest(['id' => $gone->id])->status);
        $this->assertTrue($this->runRequest(['id' => $gone->id, 'trashed' => 'with'])->success);
    }

    public function test_trashed_requires_soft_deletes_and_the_restore_permission(): void
    {
        $unsupported = $this->runRequest(['trashed' => 'only'], 'addresses');
        $this->assertSame(422, $unsupported->status);
        $this->assertArrayHasKey('trashed', $unsupported->errors);

        $context = $this->apiContext(['resources' => ['customers' => ['actions' => ['read']]]]);
        $denied = $this->runRequest(['trashed' => 'only'], context: $context);
        $this->assertSame(403, $denied->status);
    }

    public function test_has_many_includes(): void
    {
        $customer = $this->makeCustomer();
        Address::query()->create(['customer_id' => $customer->id, 'line1' => '1 Main', 'city' => 'Provo', 'state' => 'UT']);
        Address::query()->create(['customer_id' => $customer->id, 'line1' => '2 Main', 'city' => 'Orem', 'state' => 'UT']);
        $this->makeCustomer();

        $result = $this->runRequest(['include' => 'addresses', 'orderBy' => 'id']);

        $this->assertCount(2, $result->data[0]['addresses']);
        $this->assertSame([], $result->data[1]['addresses']);
        $this->assertEqualsCanonicalizing(['id', 'customer_id', 'line1', 'city', 'state', 'postal_code'], array_keys($result->data[0]['addresses'][0]));
    }

    public function test_relationship_column_selection_does_not_leak_matching_keys(): void
    {
        $customer = $this->makeCustomer();
        Address::query()->create(['customer_id' => $customer->id, 'line1' => '1 Main', 'city' => 'Provo', 'state' => 'UT']);

        $result = $this->runRequest(['include' => ['addresses' => ['fields' => ['city', 'state']]]]);

        $this->assertSame([['city' => 'Provo', 'state' => 'UT']], $result->data[0]['addresses']);
    }

    public function test_relationship_filters_ordering_and_nesting(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $open = $this->makeOrder($customer, ['status' => 'open', 'total' => 10]);
        $this->makeOrder($customer, ['status' => 'shipped', 'total' => 20]);
        $this->makeOrder($customer, ['status' => 'open', 'total' => 30]);
        OrderItem::query()->create(['order_id' => $open->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 5]);

        $result = $this->runRequest(['include' => ['orders' => [
            'status' => 'open',
            'orderBy' => 'total::desc',
            'columns' => 'id,total',
            'include' => ['items' => ['columns' => 'id,quantity']],
        ]]]);

        $orders = $result->data[0]['orders'];
        $this->assertSame(['30.00', '10.00'], array_column($orders, 'total'));
        $this->assertSame(['id', 'total', 'items'], array_keys($orders[0]));
        $this->assertSame([], $orders[0]['items']);
        $this->assertSame([['id' => (int) OrderItem::query()->min('id'), 'quantity' => 2]], $orders[1]['items']);
    }

    public function test_deep_dotted_paths_and_belongs_to_relationships(): void
    {
        $customer = $this->makeCustomer(['last_name' => 'Deep']);
        $product = $this->makeProduct(['name' => 'Gadget']);
        $order = $this->makeOrder($customer);
        OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 1]);

        $result = $this->runRequest(['include' => 'orders.items.product']);

        $this->assertSame('Gadget', $result->data[0]['orders'][0]['items'][0]['product']['name']);

        $inverse = $this->runRequest(['include' => 'customer'], 'orders');
        $this->assertSame('Deep', $inverse->data[0]['customer']['last_name']);
    }

    public function test_belongs_to_many_relationships(): void
    {
        $product = $this->makeProduct();
        $tag = Tag::query()->create(['name' => 'Sale']);
        $product->tags()->attach($tag->id);

        $result = $this->runRequest(['include' => ['tags' => ['columns' => 'name']]], 'products');

        $this->assertSame([['name' => 'Sale']], $result->data[0]['tags']);
    }

    public function test_unexposed_relationships_cannot_be_included(): void
    {
        $result = $this->runRequest(['include' => 'internalLogs']);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
        $this->assertStringContainsString('not exposed', $result->errors['include'][0]);
    }

    public function test_relationships_on_models_without_a_resource_are_not_exposed(): void
    {
        $resources = static::resources();
        unset($resources['orders']);
        $this->useResources($resources);

        $result = $this->runRequest(['include' => 'orders']);

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('include', $result->errors);
    }

    public function test_relationship_depth_is_limited_by_configuration_and_permissions(): void
    {
        config()->set('core-api.maxRelationshipDepth', 2);
        $this->assertSame(422, $this->runRequest(['include' => 'orders.items.product'])->status);
        $this->assertTrue($this->runRequest(['include' => 'orders.items'])->success);

        config()->set('core-api.maxRelationshipDepth', 6);
        $rules = ['resources' => ['*' => ['maxRelationshipDepth' => 1]]];
        $this->assertSame(422, $this->runRequest(['include' => 'orders.items'], context: $this->apiContext($rules))->status);
        $this->assertTrue($this->runRequest(['include' => 'orders'], context: $this->apiContext($rules))->success);
    }

    public function test_the_number_of_includes_is_limited(): void
    {
        config()->set('core-api.limits.max_includes', 2);

        $result = $this->runRequest(['include' => 'orders.items,addresses']);

        $this->assertSame(422, $result->status);
    }

    #[DataProvider('invalidIncludeOptions')]
    public function test_invalid_include_options_are_rejected(array $include): void
    {
        $result = $this->runRequest(['include' => $include]);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
    }

    /** @return array<string, array{array<mixed>}> */
    public static function invalidIncludeOptions(): array
    {
        return [
            'hidden column' => [['addresses' => ['columns' => 'line1,secret']]],
            'bad filter field' => [['addresses' => ['nope' => 'x']]],
            'bad order' => [['addresses' => ['orderBy' => 'nope']]],
            'unknown nested' => [['orders' => ['include' => 'nope']]],
        ];
    }

    public function test_where_has_filters_parents_by_related_records(): void
    {
        $withOpen = $this->makeCustomer(['last_name' => 'Open']);
        $withShipped = $this->makeCustomer(['last_name' => 'Shipped']);
        $this->makeCustomer(['last_name' => 'None']);
        $this->makeOrder($withOpen, ['status' => 'open']);
        $this->makeOrder($withOpen, ['status' => 'open']);
        $this->makeOrder($withShipped, ['status' => 'shipped']);

        $this->assertSame(['Open'], $this->names(['whereHas' => ['orders' => ['status' => 'open']]]));
        $this->assertSame(['Open'], $this->names(['whereHas' => ['orders' => ['status' => 'open', 'count' => '2::gte']]]));
        $this->assertEqualsCanonicalizing(['Open', 'Shipped'], $this->names(['whereHas' => ['orders' => []]]));
        $this->assertSame(['None'], $this->names(['whereHas' => ['orders' => ['count' => '0']]]));
        $this->assertSame(['Shipped'], $this->names(['filters' => ['relationship' => ['name' => 'orders', 'where' => ['status' => 'shipped']]]]));
    }

    public function test_where_has_inside_boolean_groups(): void
    {
        $a = $this->makeCustomer(['last_name' => 'A', 'state' => 'UT']);
        $this->makeCustomer(['last_name' => 'B', 'state' => 'ID']);
        $this->makeOrder($a, ['status' => 'open']);

        $names = $this->names(['or' => [['state' => 'ID'], ['relationship' => ['name' => 'orders', 'where' => ['status' => 'open']]]]]);

        $this->assertEqualsCanonicalizing(['A', 'B'], $names);
    }

    public function test_where_has_with_unexposed_relationships_or_fields_is_rejected(): void
    {
        $unexposed = $this->runRequest(['whereHas' => ['internalLogs' => []]]);
        $this->assertSame(422, $unexposed->status);
        $this->assertArrayHasKey('whereHas', $unexposed->errors);

        $badField = $this->runRequest(['whereHas' => ['orders' => ['nope' => 'x']]]);
        $this->assertSame(422, $badField->status);
    }

    public function test_where_has_applies_the_permission_constraints_of_the_related_resource(): void
    {
        $customer = $this->makeCustomer(['last_name' => 'Has']);
        $this->makeOrder($customer, ['status' => 'open']);

        $rules = ['resources' => ['*' => [], 'orders' => ['constraints' => ['status' => 'shipped']]]];

        $this->assertSame([], $this->names(['whereHas' => ['orders' => []]], rules: $rules));
        $this->assertSame([], $this->runRequest(['include' => 'orders'], context: $this->apiContext($rules))->data[0]['orders']);
    }

    public function test_method_calls(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'lifetime_value' => 42.5]);
        $this->makeOrder($customer);
        $this->makeOrder($customer);

        $row = $this->runRequest(['columns' => 'id', 'methodCalls' => 'fullName,lifetime,orderCount'])->data[0];

        $this->assertSame('Ada Lovelace', $row['fullName']);
        $this->assertSame(42.5, $row['lifetime']);
        $this->assertSame(2, $row['orderCount']);
    }

    public function test_only_declared_method_calls_can_be_requested(): void
    {
        $this->makeCustomer();

        foreach (['delete', 'orders', 'getAttribute', 'lifetimeValueTotal'] as $name) {
            $result = $this->runRequest(['methodCalls' => $name]);

            $this->assertFalse($result->success, $name);
            $this->assertArrayHasKey('methodCalls', $result->errors);
        }
    }

    public function test_permission_groups_can_narrow_method_calls(): void
    {
        $this->makeCustomer();
        $rules = ['resources' => ['customers' => ['methodCalls' => ['fullName']]]];

        $this->assertTrue($this->runRequest(['methodCalls' => 'fullName'], context: $this->apiContext($rules))->success);
        $this->assertFalse($this->runRequest(['methodCalls' => 'lifetime'], context: $this->apiContext($rules))->success);
    }

    public function test_groups_narrow_the_visible_columns(): void
    {
        $this->makeCustomer(['email' => 'a@b.c']);
        $rules = ['resources' => ['customers' => ['readable' => ['id', 'first_name']]]];

        $row = $this->runRequest([], context: $this->apiContext($rules))->data[0];
        $this->assertSame(['id', 'first_name'], array_keys($row));

        $denied = $this->runRequest(['columns' => 'email'], context: $this->apiContext($rules));
        $this->assertFalse($denied->success);

        $filtered = $this->runRequest(['email' => 'a@b.c'], context: $this->apiContext($rules));
        $this->assertFalse($filtered->success, 'filtering on a column the caller cannot read would leak its values');
    }

    public function test_restricted_fields_are_returned_only_when_granted_explicitly(): void
    {
        $this->makeCustomer(['internal_score' => 77]);
        $rules = ['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]];

        $granted = $this->runRequest([], context: $this->apiContext($rules))->data[0];
        $this->assertSame(77, $granted['internal_score']);

        $withToken = $this->runRequest([], context: $this->apiContext($rules, ['resources' => ['customers' => ['readable' => ['id']]]]))->data[0];
        $this->assertArrayNotHasKey('internal_score', $withToken);
    }

    public function test_permission_constraints_are_applied_and_cannot_be_overridden(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 7, 'Rep');
        $mine = $this->makeCustomer(['last_name' => 'Mine', 'assigned_user_id' => 7]);
        $theirs = $this->makeCustomer(['last_name' => 'Theirs', 'assigned_user_id' => 8]);
        $rules = ['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']], 'orders' => []]];
        $context = $this->apiContext($rules, actor: $actor);

        $this->assertSame(['Mine'], array_column($this->runRequest([], context: $context)->data, 'last_name'));
        $overridden = $this->runRequest(['assigned_user_id' => 8], context: $context);
        $this->assertTrue($overridden->success, json_encode($overridden->errors));
        $this->assertSame([], $overridden->data);
        $this->assertSame(404, $this->runRequest(['id' => $theirs->id], context: $context)->status);
        $this->assertTrue($this->runRequest(['id' => $mine->id], context: $context)->success);
        $this->assertSame([], $this->runRequest(['include' => 'orders', 'last_name' => 'Theirs'], context: $context)->data);
    }

    public function test_resources_and_actions_are_denied_by_the_permission_group(): void
    {
        $noOrders = $this->apiContext(['resources' => ['customers' => []]]);

        $denied = $this->runRequest([], 'orders', $noOrders);
        $this->assertSame(403, $denied->status);
        $this->assertArrayHasKey('authorization', $denied->errors);

        $noRead = $this->apiContext(['resources' => ['customers' => ['actions' => ['create']]]]);
        $this->assertSame(403, $this->runRequest([], context: $noRead)->status);
    }

    public function test_an_included_resource_the_caller_cannot_read_is_forbidden(): void
    {
        $context = $this->apiContext(['resources' => ['customers' => [], 'addresses' => []]]);

        $result = $this->runRequest(['include' => 'orders'], context: $context);

        $this->assertSame(403, $result->status);
    }

    public function test_unknown_resources_fail_with_not_found(): void
    {
        $result = $this->runRequest([], 'ghosts');

        $this->assertFalse($result->success);
        $this->assertSame(404, $result->status);
    }

    public function test_reads_are_audited(): void
    {
        $context = $this->apiContext();
        $customer = $this->makeCustomer();

        $this->runRequest([], context: $context);
        $this->runRequest(['id' => $customer->id], context: $context);

        $operations = $context->audit->operations();
        $this->assertSame('read', $operations[0]['action']);
        $this->assertSame([$customer->id], $operations[1]['ids']);
        $this->assertSame(['customers'], $context->audit->resources());
    }
}
