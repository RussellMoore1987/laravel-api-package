<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Location;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextMultiRequestTest extends ApiIntegrationTestCase
{
    public function test_multiple_independent_requests_have_independent_pagination(): void
    {
        foreach (range(1, 4) as $i) {
            $this->makeCustomer(['status' => 'active']);
        }
        foreach (range(1, 5) as $i) {
            $this->makeProduct();
        }
        Location::query()->create(['name' => 'Main Store', 'type' => 'store']);

        $response = $this->context([
            'responseMode' => 'dataOnlySlim',
            'requests' => [
                'customers' => ['status' => 'active', 'page' => 1, 'perPage' => 2],
                'products' => ['page' => 2, 'perPage' => 2],
                'locations' => [],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.customers.info.pagination.currentPage', 1)
            ->assertJsonPath('results.customers.info.pagination.totalItems', 4)
            ->assertJsonPath('results.products.info.pagination.currentPage', 2)
            ->assertJsonPath('results.products.info.pagination.lastPage', 3)
            ->assertJsonPath('results.locations.info.pagination.totalItems', 1)
            ->assertJsonMissingPath('info');
    }

    public function test_rest_and_context_return_the_same_records_for_the_same_query(): void
    {
        foreach (['Cy', 'Al', 'Bo'] as $name) {
            $this->makeCustomer(['first_name' => $name, 'state' => 'UT']);
        }

        $rest = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&state=UT&columns=id,first_name&orderBy=first_name::desc&perPage=2');
        $context = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['state' => 'UT', 'columns' => 'id,first_name', 'orderBy' => 'first_name::desc', 'perPage' => 2]]]);

        $this->assertSame($rest->json('results.customers.records'), $context->json('results.customers.records'));
        $this->assertSame(
            array_diff_key($rest->json('results.customers.info.pagination'), ['links' => 1]),
            array_diff_key($context->json('results.customers.info.pagination'), ['links' => 1]),
        );
    }

    public function test_references_connect_requests(): void
    {
        $ada = $this->makeCustomer(['email' => 'john@example.com']);
        $this->makeOrder($ada, ['status' => 'open']);
        $this->makeOrder($this->makeCustomer(), ['status' => 'open']);

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'email' => 'john@example.com', 'single' => true],
            'orders' => ['customer_id' => '@customer.record.id'],
        ]]);

        $response->assertOk()
            ->assertJsonCount(1, 'results.orders.records')
            ->assertJsonPath('results.orders.records.0.customer_id', $ada->id);
    }

    public function test_collection_references(): void
    {
        $customer = $this->makeCustomer();
        $orders = [$this->makeOrder($customer), $this->makeOrder($customer)];
        $product = $this->makeProduct();
        foreach ($orders as $order) {
            OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 1]);
        }
        OrderItem::query()->create(['order_id' => $this->makeOrder($this->makeCustomer())->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 1]);

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'orders' => ['customer_id' => $customer->id],
            'orderItems' => ['order_id' => ['operator' => 'in', 'value' => '@orders.records.*.id']],
        ]]);

        $response->assertOk()->assertJsonCount(2, 'results.orderItems.records');
    }

    public function test_unresolvable_references_fail_the_request_not_the_call(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'email' => 'nobody@example.com', 'single' => true],
            'orders' => ['customer_id' => '@customer.record.id'],
            'products' => [],
        ]]);

        $response->assertOk()
            ->assertJsonPath('results.customer.success', true)
            ->assertJsonPath('results.orders.success', false)
            ->assertJsonStructure(['results' => ['orders' => ['errors' => ['references']]]])
            ->assertJsonPath('results.products.success', true);
    }

    public function test_circular_and_unknown_references_reject_the_whole_call(): void
    {
        $this->context(['requests' => [
            'a' => ['resource' => 'customers', 'last_name' => '@b.records.0.last_name'],
            'b' => ['resource' => 'customers', 'last_name' => '@a.records.0.last_name'],
        ]])->assertStatus(422)->assertExactJson(['errors' => ['requests' => ['Circular request dependency detected.']]]);

        $this->context(['requests' => ['a' => ['resource' => 'customers', 'last_name' => '@ghost.records.0.last_name']]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
    }

    public function test_chained_creates_in_one_call(): void
    {
        $product = $this->makeProduct();

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'John', 'last_name' => 'Smith']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open']],
            'line' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.record.id', 'product_id' => $product->id, 'quantity' => 2]],
        ]]);

        $response->assertCreated()
            ->assertJsonPath('results.customer.success', true)
            ->assertJsonPath('results.line.record.quantity', 2);
        $this->assertSame(1, Order::query()->where('customer_id', $response->json('results.customer.record.id'))->count());
    }

    public function test_atomic_calls_commit_or_roll_back_as_a_unit(): void
    {
        $ok = $this->context(['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open']],
        ]]);
        $ok->assertCreated();
        $this->assertSame(1, Customer::query()->count());

        $failed = $this->context(['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'C', 'last_name' => 'D']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'teleported']],
        ]]);

        $failed->assertStatus(422)
            ->assertJsonPath('results.customer.success', false)
            ->assertJsonPath('results.customer.errors.transaction.0', 'Rolled back because another request in the atomic transaction failed.')
            ->assertJsonStructure(['results' => ['order' => ['errors' => ['status']]]]);
        $this->assertSame(1, Customer::query()->count(), 'only the committed call remains');
    }

    public function test_non_atomic_calls_report_partial_success(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'invoice' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'teleported']],
        ]]);

        $response->assertOk()
            ->assertJsonPath('results.customer.success', true)
            ->assertJsonPath('results.invoice.success', false)
            ->assertJsonStructure(['results' => ['invoice' => ['errors' => ['status']]]]);
        $this->assertSame(1, Customer::query()->count());
    }
}
