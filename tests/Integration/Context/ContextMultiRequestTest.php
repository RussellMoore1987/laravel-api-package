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
            ->assertJsonPath('data.customers.info.pagination.currentPage', 1)
            ->assertJsonPath('data.customers.info.pagination.totalItems', 4)
            ->assertJsonPath('data.products.info.pagination.currentPage', 2)
            ->assertJsonPath('data.products.info.pagination.lastPage', 3)
            ->assertJsonPath('data.locations.info.pagination.totalItems', 1)
            ->assertJsonMissingPath('info');
    }

    public function test_rest_and_context_return_the_same_records_for_the_same_query(): void
    {
        foreach (['Cy', 'Al', 'Bo'] as $name) {
            $this->makeCustomer(['first_name' => $name, 'state' => 'UT']);
        }

        $rest = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&state=UT&columns=id,first_name&orderBy=first_name::desc&perPage=2');
        $context = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['state' => 'UT', 'columns' => 'id,first_name', 'orderBy' => 'first_name::desc', 'perPage' => 2]]]);

        $this->assertSame($rest->json('data.customers.data'), $context->json('data.customers.data'));
        $this->assertSame(
            array_diff_key($rest->json('data.customers.info.pagination'), ['links' => 1]),
            array_diff_key($context->json('data.customers.info.pagination'), ['links' => 1]),
        );
    }

    public function test_references_connect_requests(): void
    {
        $ada = $this->makeCustomer(['email' => 'john@example.com']);
        $this->makeOrder($ada, ['status' => 'open']);
        $this->makeOrder($this->makeCustomer(), ['status' => 'open']);

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'email' => 'john@example.com', 'single' => true],
            'orders' => ['customer_id' => '@customer.data.id'],
        ]]);

        $response->assertOk()
            ->assertJsonCount(1, 'data.orders.data')
            ->assertJsonPath('data.orders.data.0.customer_id', $ada->id);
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
            'orderItems' => ['order_id' => ['operator' => 'in', 'value' => '@orders.data.*.id']],
        ]]);

        $response->assertOk()->assertJsonCount(2, 'data.orderItems.data');
    }

    public function test_unresolvable_references_fail_the_request_not_the_call(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'email' => 'nobody@example.com', 'single' => true],
            'orders' => ['customer_id' => '@customer.data.id'],
            'products' => [],
        ]]);

        $response->assertOk()
            ->assertJsonPath('data.customer.success', true)
            ->assertJsonPath('data.orders.success', false)
            ->assertJsonStructure(['data' => ['orders' => ['errors' => ['references']]]])
            ->assertJsonPath('data.products.success', true);
    }

    public function test_circular_and_unknown_references_reject_the_whole_call(): void
    {
        $this->context(['requests' => [
            'a' => ['resource' => 'customers', 'last_name' => '@b.data.0.last_name'],
            'b' => ['resource' => 'customers', 'last_name' => '@a.data.0.last_name'],
        ]])->assertStatus(422)->assertExactJson(['errors' => ['requests' => ['Circular request dependency detected.']]]);

        $this->context(['requests' => ['a' => ['resource' => 'customers', 'last_name' => '@ghost.data.0.last_name']]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
    }

    public function test_chained_creates_in_one_call(): void
    {
        $product = $this->makeProduct();

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'John', 'last_name' => 'Smith']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.data.id', 'status' => 'open']],
            'line' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.data.id', 'product_id' => $product->id, 'quantity' => 2]],
        ]]);

        $response->assertCreated()
            ->assertJsonPath('data.customer.success', true)
            ->assertJsonPath('data.line.data.quantity', 2);
        $this->assertSame(1, Order::query()->where('customer_id', $response->json('data.customer.data.id'))->count());
    }

    public function test_atomic_calls_commit_or_roll_back_as_a_unit(): void
    {
        $ok = $this->context(['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.data.id', 'status' => 'open']],
        ]]);
        $ok->assertCreated();
        $this->assertSame(1, Customer::query()->count());

        $failed = $this->context(['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'C', 'last_name' => 'D']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.data.id', 'status' => 'teleported']],
        ]]);

        $failed->assertStatus(422)
            ->assertJsonPath('data.customer.success', false)
            ->assertJsonPath('data.customer.errors.transaction.0', 'Rolled back because another request in the atomic transaction failed.')
            ->assertJsonStructure(['data' => ['order' => ['errors' => ['status']]]]);
        $this->assertSame(1, Customer::query()->count(), 'only the committed call remains');
    }

    public function test_non_atomic_calls_report_partial_success(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'invoice' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.data.id', 'status' => 'teleported']],
        ]]);

        $response->assertOk()
            ->assertJsonPath('data.customer.success', true)
            ->assertJsonPath('data.invoice.success', false)
            ->assertJsonStructure(['data' => ['invoice' => ['errors' => ['status']]]]);
        $this->assertSame(1, Customer::query()->count());
    }
}
