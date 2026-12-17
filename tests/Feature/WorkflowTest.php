<?php

namespace CoreIntegration\LaravelApi\Tests\Feature;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\TestCase;

class WorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actAsClient();
    }

    public function test_a_customer_goes_through_its_whole_lifecycle_over_rest(): void
    {
        // create
        $created = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'state' => 'UT',
        ])->assertCreated();
        $id = $created->json('results.customers.record.id');

        // read back, listed and filtered
        $this->getJson("/api/v1/customers/{$id}?responseMode=dataOnlySlim")->assertOk()->assertJsonPath('results.customers.record.email', 'ada@example.com');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&email=ada@example.com')->assertJsonCount(1, 'results.customers.records');

        // partial update
        $this->patchJson("/api/v1/customers/{$id}?responseMode=dataOnlySlim", ['state' => 'ID'])->assertOk()->assertJsonPath('results.customers.record.state', 'ID');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&state=UT')->assertJsonCount(0, 'results.customers.records');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&state=ID')->assertJsonCount(1, 'results.customers.records');

        // full replacement clears optional fields but keeps hidden ones
        Customer::query()->whereKey($id)->update(['password' => 'hash', 'is_admin' => true]);
        $this->putJson("/api/v1/customers/{$id}?responseMode=dataOnlySlim", ['first_name' => 'Augusta', 'last_name' => 'King'])
            ->assertOk()->assertJsonPath('results.customers.record.email', null)->assertJsonPath('results.customers.record.first_name', 'Augusta');
        $this->assertDatabaseHas('customers', ['id' => $id, 'password' => 'hash', 'is_admin' => 1]);

        // delete hides the record everywhere
        $this->deleteJson("/api/v1/customers/{$id}")->assertNoContent();
        $this->getJson("/api/v1/customers/{$id}")->assertNotFound();
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->assertJsonCount(0, 'results.customers.records');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&trashed=only')->assertJsonCount(1, 'results.customers.records');

        // restore brings it back unchanged
        $this->postJson("/api/v1/customers/{$id}/restore?responseMode=dataOnlySlim")->assertOk()->assertJsonPath('results.customers.record.first_name', 'Augusta');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->assertJsonCount(1, 'results.customers.records');
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_a_checkout_runs_atomically_and_stays_consistent(): void
    {
        $shirt = $this->makeProduct(['name' => 'Shirt', 'price' => 20, 'sku' => 'SHIRT-1']);
        $hat = $this->makeProduct(['name' => 'Hat', 'price' => 10, 'sku' => 'HAT-1']);

        $checkout = $this->postJson('/api/v1/context', ['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'John', 'last_name' => 'Smith', 'email' => 'john@example.com']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open', 'total' => 40]],
            'shirts' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.record.id', 'product_id' => $shirt->id, 'quantity' => 1, 'price' => 20]],
            'hats' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.record.id', 'product_id' => $hat->id, 'quantity' => 2, 'price' => 10]],
        ]])->assertCreated();

        $customerId = $checkout->json('results.customer.record.id');
        $orderId = $checkout->json('results.order.record.id');
        $this->assertSame(2, OrderItem::query()->where('order_id', $orderId)->count());

        // the same data is reachable through relationships in one call
        $view = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'order' => ['resource' => 'orders', 'id' => $orderId, 'include' => ['customer' => ['fields' => 'id,email'], 'items' => ['include' => 'product']]],
        ]])->assertOk();

        $this->assertSame('john@example.com', $view->json('results.order.record.customer.email'));
        $this->assertEqualsCanonicalizing(['Shirt', 'Hat'], array_column(array_column($view->json('results.order.record.items'), 'product'), 'name'));
        $this->assertSame($customerId, $view->json('results.order.record.customer.id'));

        // a failing second checkout leaves the first untouched
        $this->postJson('/api/v1/context', ['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => $customerId, 'status' => 'open']],
            'bad' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.record.id', 'product_id' => 999999, 'quantity' => 1]],
        ]])->assertStatus(409);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, OrderItem::query()->count());

        // ship it, then cancel it through a custom filter update
        $this->patchJson("/api/v1/orders/{$orderId}?responseMode=dataOnlySlim", ['status' => 'shipped'])->assertOk();
        $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'cancel' => ['resource' => 'customers', 'action' => 'update', 'email' => 'john@example.com', 'data' => ['status' => 'inactive']],
            'customer' => ['resource' => 'customers', 'id' => $customerId],
        ]])->assertOk()->assertJsonPath('results.customer.record.status', 'inactive');

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=shipped')->assertJsonCount(1, 'results.customers.records');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open')->assertJsonCount(0, 'results.customers.records');
    }

    public function test_rest_and_context_see_each_others_changes(): void
    {
        $this->postJson('/api/v1/customers', ['first_name' => 'Via', 'last_name' => 'Rest'])->assertCreated();
        $this->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'Via', 'last_name' => 'Context']]]])->assertCreated();

        $rest = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&orderBy=last_name');
        $context = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['orderBy' => 'last_name']]]);

        $this->assertSame(['Context', 'Rest'], array_column($rest->json('results.customers.records'), 'last_name'));
        $this->assertSame($rest->json('results.customers.records'), $context->json('results.customers.records'));

        $id = $rest->json('results.customers.records.1.id');
        $this->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'delete', 'id' => $id]]])->assertOk();
        $this->getJson("/api/v1/customers/{$id}")->assertNotFound();
    }

    public function test_walking_every_page_returns_each_record_exactly_once(): void
    {
        foreach (range(1, 23) as $i) {
            $this->makeCustomer(['last_name' => sprintf('Last%02d', $i)]);
        }

        $seen = [];
        $url = '/api/v1/customers?responseMode=dataOnly&perPage=5&orderBy=last_name';
        $pages = 0;

        while ($url !== null) {
            $response = $this->getJson($url)->assertOk();
            $seen = [...$seen, ...array_column($response->json('results.customers.records'), 'last_name')];
            $url = $response->json('results.customers.info.pagination.links.next');
            $pages++;
        }

        $this->assertSame(5, $pages);
        $this->assertCount(23, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)));
        $this->assertSame('Last01', $seen[0]);
        $this->assertSame('Last23', $seen[22]);
    }

    public function test_context_pagination_instructions_can_be_followed(): void
    {
        foreach (range(1, 7) as $i) {
            $this->makeCustomer(['last_name' => sprintf('L%d', $i)]);
        }

        $page = ['page' => 1, 'perPage' => 3];
        $seen = [];

        do {
            $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => $page + ['orderBy' => 'last_name']]])->assertOk();
            $seen = [...$seen, ...array_column($response->json('results.customers.records'), 'last_name')];
            $page = $response->json('results.customers.info.pagination.links.next');
        } while ($page !== null);

        $this->assertSame(['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7'], $seen);
    }

    public function test_a_generic_client_can_discover_and_use_the_api_without_documentation(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'state' => 'UT']);
        $this->makeCustomer(['first_name' => 'Bob', 'last_name' => 'Brown', 'state' => 'ID']);

        // discover columns and operators
        $columns = $this->getJson('/api/v1/customers?responseMode=columnData')->assertOk()->json('results.customers.info.columns');
        $this->assertContains('contains', $columns['last_name']['operators']);
        $this->assertNotContains('contains', $columns['id']['operators']);

        // use a discovered operator
        $operator = in_array('contains', $columns['last_name']['operators'], true) ? 'contains' : 'eq';
        $this->getJson("/api/v1/customers?responseMode=dataOnlySlim&last_name=brow::{$operator}")->assertJsonCount(1, 'results.customers.records');

        // discover the form and build a valid payload from it
        $form = $this->getJson('/api/v1/customers?responseMode=formData')->assertOk()->json('results.customers.info.form');
        $payload = [];
        foreach ($form as $field => $definition) {
            if ($definition['required']) {
                $payload[$field] = 'Generated';
            }
        }
        $this->assertEqualsCanonicalizing(['first_name', 'last_name'], array_keys($payload));
        $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', $payload)->assertCreated();
    }

    public function test_changing_a_permission_group_takes_effect_on_the_next_request(): void
    {
        [$client, $token] = $this->createClient();
        $this->useToken($token);
        $customer = $this->makeCustomer();

        $this->deleteJson('/api/v1/customers/'.$this->makeCustomer()->id)->assertNoContent();

        $client->permissionGroup->update(['rules' => ['resources' => ['customers' => ['actions' => ['read']]]]]);
        $this->app['auth']->forgetGuards(); // a real client sends a fresh request; the in-process guard would cache the old group

        $this->deleteJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk();

        $client->permissionGroup->update(['rules' => ['resources' => ['orders' => []]]]);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->getJson('/api/v1/orders')->assertOk();
    }

    public function test_bulk_workflow_with_partial_failures_is_recoverable(): void
    {
        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['allOrNothing' => false, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One', 'email' => 'dup@example.com'],
            ['first_name' => 'B', 'last_name' => 'Two', 'email' => 'dup@example.com'],
            ['first_name' => 'C', 'last_name' => 'Three'],
        ]])->assertOk();

        $this->assertSame([true, false, true], array_column($response->json('results.customers.records'), 'success'));
        $this->assertSame(2, Customer::query()->count());

        $retry = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [['first_name' => 'B', 'last_name' => 'Two', 'email' => 'fixed@example.com']]])->assertCreated();
        $this->assertSame(1, $retry->json('results.customers.info.successful'));
        $this->assertSame(3, Customer::query()->count());
    }
}
