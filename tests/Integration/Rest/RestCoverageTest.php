<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;
use CoreIntegration\LaravelApi\Tests\Support\SeedsCoverageCustomers;

class RestCoverageTest extends ApiIntegrationTestCase
{
    use SeedsCoverageCustomers;

    public function test_coverage_combined_list_parameters(): void
    {
        $target = $this->seedCoverageCustomers();
        $query = http_build_query([
            'state' => 'UT',
            'orders_count' => '5::gte',
            'filter' => ['status' => 'active'],
            'filters' => json_encode(['customer_type' => 'commercial', 'active' => true]),
            'whereHas' => ['orders' => ['status' => 'open']],
            'include' => 'orders',
            'relationships' => ['orders' => ['status' => 'open', 'columns' => 'id,status']],
            'columns' => 'id,first_name,last_name',
            'orderBy' => 'first_name::desc',
            'methodCalls' => 'fullName',
            'trashed' => 'only',
            'page' => 1,
            'perPage' => 2,
            'responseMode' => 'dataOnly',
            'responseMeta' => 'columns',
        ]);

        $response = $this->getJson('/api/v1/customers?'.$query);
        $response->assertOk()->assertJsonCount(1, 'results.customers.records')
            ->assertJsonPath('results.customers.records.0.id', $target->id)
            ->assertJsonPath('results.customers.records.0.fullName', 'Ada Target')
            ->assertJsonCount(1, 'results.customers.records.0.orders')
            ->assertJsonPath('results.customers.records.0.orders.0.status', 'open')
            ->assertJsonPath('results.customers.info.pagination.totalItems', 1)
            ->assertJsonStructure(['results' => ['customers' => ['info' => ['columns']]]])
            ->assertJsonPath('info.responseMode', 'dataOnly');
        $this->assertSame(['id', 'status'], array_keys($response->json('results.customers.records.0.orders.0')));
        $this->assertArrayNotHasKey('state', $response->json('results.customers.records.0'));
    }

    public function test_coverage_list_aliases_and_offset(): void
    {
        foreach (['Al', 'Bo', 'Cy'] as $name) {
            $this->makeCustomer(['first_name' => $name]);
        }

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&fields=id,first_name&sort=-first_name&limit=1&offset=1');
        $response->assertOk()->assertJsonCount(1, 'results.customers.records')
            ->assertJsonPath('results.customers.records.0.first_name', 'Bo');
        $this->assertSame(['id', 'first_name'], array_keys($response->json('results.customers.records.0')));
    }

    public function test_coverage_single_with_nested_include_and_method_call(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Target']);
        $order = $this->makeOrder($customer);
        $product = $this->makeProduct(['name' => 'Nested']);
        OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 1]);

        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim&include=orders.items.product&methodCalls=fullName")
            ->assertOk()->assertJsonPath('results.customers.record.fullName', 'Ada Target')
            ->assertJsonPath('results.customers.record.orders.0.items.0.product.name', 'Nested');
    }

    public function test_coverage_rest_write_lifecycle(): void
    {
        $create = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => 'A', 'last_name' => 'One'])->assertCreated();
        $id = $create->json('results.customers.record.id');
        $duplicate = $this->makeCustomer();
        $this->getJson("/api/v1/customers/{$id}")->assertOk();
        $this->patchJson("/api/v1/customers/{$id}", ['first_name' => 'B'])->assertOk()->assertJsonPath('results.customers.record.first_name', 'B');
        $this->putJson("/api/v1/customers/{$id}", ['first_name' => 'C', 'last_name' => 'Three'])->assertOk()->assertJsonPath('results.customers.record.first_name', 'C');
        $this->postJson("/api/v1/customers/{$id}/actions/archive", ['reason' => 'coverage'])->assertOk()->assertJsonPath('results.customers.result.status', 'archived');
        $this->postJson('/api/v1/customers/actions/mergeDuplicates', ['primaryCustomerId' => $id, 'duplicateCustomerId' => $duplicate->id])->assertOk()->assertJsonPath('results.customers.result.merged', true);
        $this->deleteJson("/api/v1/customers/{$id}")->assertNoContent();
        $this->postJson("/api/v1/customers/{$id}/restore")->assertOk()->assertJsonPath('results.customers.record.id', $id);

        $bulk = $this->postJson('/api/v1/customers/bulk', ['data' => [
            ['first_name' => 'Bulk', 'last_name' => 'One'], ['first_name' => 'Bulk', 'last_name' => 'Two'],
        ]])->assertCreated();
        $ids = array_column(array_column($bulk->json('results.customers.records'), 'record'), 'id');
        $this->patchJson('/api/v1/customers/bulk', ['data' => [
            ['id' => $ids[0], 'data' => ['status' => 'inactive']], ['id' => $ids[1], 'data' => ['status' => 'inactive']],
        ]])->assertOk()->assertJsonPath('results.customers.info.successful', 2);
        $this->deleteJson('/api/v1/customers/bulk', ['ids' => $ids])->assertOk()->assertJsonPath('results.customers.info.successful', 2);
        $this->assertSoftDeleted('customers', ['id' => $ids[0]]);
        $this->assertSoftDeleted('customers', ['id' => $ids[1]]);
        $this->assertDatabaseHas('customers', ['id' => $id, 'deleted_at' => null]);
    }
}
