<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextReadTest extends ApiIntegrationTestCase
{
    public function test_a_named_request_matching_a_resource_needs_no_resource_property(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'state' => 'UT']);
        $this->makeCustomer(['first_name' => 'Bob', 'state' => 'ID']);

        $this->context(['requests' => ['customers' => ['state' => 'UT']]])
            ->assertOk()
            ->assertJsonCount(1, 'results.customers.records')
            ->assertJsonPath('results.customers.records.0.first_name', 'Ada')
            ->assertJsonPath('results.customers.info.pagination.totalItems', 1)
            ->assertJsonPath('info.requestCount', 1)
            ->assertJsonPath('info.responseMode', 'fullInfo');
    }

    public function test_aliases_and_single_record_lookups(): void
    {
        $ada = $this->makeCustomer(['first_name' => 'Ada', 'status' => 'active', 'email' => 'ada@example.com']);
        $this->makeCustomer(['status' => 'inactive']);

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'activeCustomers' => ['resource' => 'customers', 'status' => 'active'],
            'inactiveCustomers' => ['resource' => 'customers', 'status' => 'inactive'],
            'customer' => ['resource' => 'customers', 'id' => $ada->id],
            'byEmail' => ['resource' => 'customers', 'email' => 'ada@example.com', 'single' => true],
        ]]);

        $response->assertOk()
            ->assertJsonCount(1, 'results.activeCustomers.records')
            ->assertJsonCount(1, 'results.inactiveCustomers.records')
            ->assertJsonPath('results.customer.record.first_name', 'Ada')
            ->assertJsonPath('results.byEmail.record.id', $ada->id);
    }

    public function test_verbose_filters_and_boolean_groups_from_the_specification(): void
    {
        $this->makeCustomer(['last_name' => 'Adams', 'state' => 'UT', 'status' => 'active', 'active' => true, 'orders_count' => 12]);
        $this->makeCustomer(['last_name' => 'Brown', 'state' => 'WY', 'customer_type' => 'commercial', 'status' => 'active', 'active' => true, 'lifetime_value' => 20000]);
        $this->makeCustomer(['last_name' => 'Clark', 'state' => 'WY', 'customer_type' => 'residential', 'status' => 'active', 'active' => true, 'lifetime_value' => 20000]);
        $this->makeCustomer(['last_name' => 'Davis', 'state' => 'UT', 'status' => 'blocked', 'active' => true, 'orders_count' => 50]);

        $verbose = ['filters' => ['and' => [
            ['field' => 'active', 'operator' => 'eq', 'value' => true],
            ['or' => [
                ['field' => 'state', 'operator' => 'eq', 'value' => 'UT'],
                ['field' => 'state', 'operator' => 'eq', 'value' => 'ID'],
                ['and' => [['field' => 'state', 'operator' => 'eq', 'value' => 'WY'], ['field' => 'customer_type', 'operator' => 'eq', 'value' => 'commercial']]],
            ]],
            ['or' => [
                ['field' => 'lifetime_value', 'operator' => 'gte', 'value' => 10000],
                ['and' => [['field' => 'orders_count', 'operator' => 'gte', 'value' => 10], ['field' => 'last_order_at', 'operator' => 'gte', 'value' => '2026-01-01']]],
            ]],
            ['field' => 'status', 'operator' => 'notIn', 'value' => ['blocked', 'deleted']],
        ]]];

        $shorthand = ['and' => [
            ['active' => true],
            ['or' => [['state' => 'UT'], ['state' => 'ID'], ['state' => 'WY', 'customer_type' => 'commercial']]],
            ['or' => [['lifetime_value' => '10000::gte'], ['orders_count' => '10::gte', 'last_order_at' => '2026-01-01::gte']]],
            ['status' => 'blocked,deleted::notIn'],
        ]];

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['verbose' => $verbose + ['resource' => 'customers'], 'shorthand' => $shorthand + ['resource' => 'customers']]]);

        $verboseNames = array_column($response->json('results.verbose.records'), 'last_name');
        $shorthandNames = array_column($response->json('results.shorthand.records'), 'last_name');

        // Adams matches the value branch only when last_order_at is set, so only Brown qualifies here.
        $this->assertSame(['Brown'], $verboseNames);
        $this->assertSame($verboseNames, $shorthandNames, 'shorthand and verbose syntax normalise to the same query');
    }

    public function test_relationship_includes_and_parent_filters(): void
    {
        $with = $this->makeCustomer(['last_name' => 'With']);
        $this->makeCustomer(['last_name' => 'Without']);
        Address::query()->create(['customer_id' => $with->id, 'line1' => '1 Main', 'city' => 'Provo', 'state' => 'UT']);
        $this->makeOrder($with, ['status' => 'open', 'total' => 5]);
        $this->makeOrder($with, ['status' => 'shipped', 'total' => 9]);

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customers' => [
                'filters' => ['relationship' => ['name' => 'orders', 'where' => ['status' => 'open']]],
                'include' => [
                    'addresses' => ['fields' => ['city', 'state']],
                    'orders' => ['status' => 'open', 'orderBy' => 'total::desc', 'columns' => ['id', 'total']],
                ],
            ],
        ]]);

        $response->assertOk()
            ->assertJsonCount(1, 'results.customers.records')
            ->assertJsonPath('results.customers.records.0.last_name', 'With')
            ->assertJsonPath('results.customers.records.0.addresses', [['city' => 'Provo', 'state' => 'UT']])
            ->assertJsonCount(1, 'results.customers.records.0.orders');
    }
}
