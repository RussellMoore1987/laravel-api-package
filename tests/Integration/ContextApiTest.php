<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Location;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Testing\TestResponse;

class ContextApiTest extends TestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->actAsClient();
    }

    /** @param array<string, mixed> $body */
    private function context(array $body): TestResponse
    {
        return $this->postJson('/api/v1/context', $body);
    }

    // ----------------------------------------------------------------- reads

    public function test_a_named_request_matching_a_resource_needs_no_resource_property(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'state' => 'UT']);
        $this->makeCustomer(['first_name' => 'Bob', 'state' => 'ID']);

        $this->context(['requests' => ['customers' => ['state' => 'UT']]])
            ->assertOk()
            ->assertJsonCount(1, 'data.customers.data')
            ->assertJsonPath('data.customers.data.0.first_name', 'Ada')
            ->assertJsonPath('data.customers.info.pagination.totalItems', 1)
            ->assertJsonPath('info.requestCount', 1)
            ->assertJsonPath('info.responseMode', 'fullInfo');
    }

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
            ->assertJsonCount(1, 'data.activeCustomers.data')
            ->assertJsonCount(1, 'data.inactiveCustomers.data')
            ->assertJsonPath('data.customer.data.first_name', 'Ada')
            ->assertJsonPath('data.byEmail.data.id', $ada->id);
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

        $verboseNames = array_column($response->json('data.verbose.data'), 'last_name');
        $shorthandNames = array_column($response->json('data.shorthand.data'), 'last_name');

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
            ->assertJsonCount(1, 'data.customers.data')
            ->assertJsonPath('data.customers.data.0.last_name', 'With')
            ->assertJsonPath('data.customers.data.0.addresses', [['city' => 'Provo', 'state' => 'UT']])
            ->assertJsonCount(1, 'data.customers.data.0.orders');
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

    // ------------------------------------------------------------ references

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

    // ---------------------------------------------------------------- writes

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

    public function test_the_resource_shorthand_also_works_for_creates(): void
    {
        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'John', 'last_name' => 'Smith']]]])
            ->assertCreated()->assertJsonPath('data.customers.data.first_name', 'John');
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

    public function test_updates_deletes_restores_and_custom_actions(): void
    {
        $customer = $this->makeCustomer(['status' => 'active']);
        $other = $this->makeCustomer(['status' => 'active', 'state' => 'UT']);
        $gone = $this->makeCustomer();
        $gone->delete();

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'update' => ['resource' => 'customers', 'action' => 'update', 'id' => $customer->id, 'data' => ['email' => 'new-email@example.com']],
            'massUpdate' => ['resource' => 'customers', 'action' => 'update', 'state' => 'UT', 'data' => ['status' => 'inactive']],
            'archive' => ['resource' => 'customers', 'action' => 'custom', 'customAction' => 'archive', 'id' => $customer->id, 'data' => ['reason' => 'test']],
            'restore' => ['resource' => 'customers', 'action' => 'restore', 'id' => $gone->id],
            'delete' => ['resource' => 'customers', 'action' => 'delete', 'id' => $other->id],
        ]]);

        $response->assertOk()
            ->assertJsonPath('data.update.data.email', 'new-email@example.com')
            ->assertJsonPath('data.massUpdate.data.affected', 1)
            ->assertJsonPath('data.archive.data.status', 'archived')
            ->assertJsonPath('data.restore.success', true)
            ->assertJsonPath('data.delete.data', ['id' => $other->id, 'deleted' => true]);
        $this->assertNull(Customer::query()->find($other->id), 'context deletes answer with JSON, never 204');
    }

    public function test_bulk_requests(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [
            'action' => 'create', 'bulk' => true, 'allOrNothing' => true,
            'data' => [['first_name' => 'John'], ['first_name' => 'Mary']],
        ]]]);

        $response->assertStatus(422)->assertJsonPath('data.customers.info.failed', 2);
        $this->assertSame(0, Customer::query()->count());

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [
            'action' => 'create', 'bulk' => true,
            'data' => [['first_name' => 'John', 'last_name' => 'A'], ['first_name' => 'Mary', 'last_name' => 'B']],
        ]]]);

        $response->assertCreated()->assertJsonPath('data.customers.info.successful', 2);
    }

    // ------------------------------------------------------- response modes

    public function test_response_modes_in_the_body(): void
    {
        $this->makeCustomer();

        $this->context(['responseMode' => 'columnData', 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonMissingPath('data.customers.data')->assertJsonPath('info.responseMode', 'columnData')
            ->assertJsonStructure(['data' => ['customers' => ['info' => ['endpoint', 'columns', 'defaultParameters']]]]);

        $this->context(['responseMode' => 'formData', 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonPath('data.customers.info.form.first_name.type', 'text');

        $combined = $this->context(['responseMode' => ['dataOnlySlim', 'formData'], 'requests' => ['customers' => []]]);
        $combined->assertOk()->assertJsonMissingPath('info')->assertJsonStructure(['data' => ['customers' => ['data', 'info' => ['pagination', 'form']]]]);

        $this->context(['responseMode' => 'dataOnly', 'responseMeta' => ['columns'], 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonStructure(['data' => ['customers' => ['info' => ['pagination', 'columns']]]]);
    }

    public function test_metadata_modes_do_not_perform_writes(): void
    {
        $this->context(['responseMode' => 'columnData', 'requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']]]])
            ->assertStatus(422)->assertJsonStructure(['data' => ['customers' => ['errors' => ['responseMode']]]]);

        $this->assertSame(0, Customer::query()->count());
    }

    // ---------------------------------------------------------------- errors

    public function test_malformed_calls(): void
    {
        $this->context([])->assertStatus(400)->assertJsonStructure(['errors' => ['requests']]);
        $this->context(['requests' => []])->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
        $this->context(['requests' => 'customers'])->assertStatus(400);
        $this->context(['requests' => [['resource' => 'customers']]])->assertStatus(400);
        $this->context(['requests' => ['bad name' => []]])->assertStatus(400);
        $this->context(['requests' => ['customers' => 'nope']])->assertStatus(400);
        $this->context(['atomic' => 'maybe', 'requests' => ['customers' => []]])->assertStatus(400)->assertJsonStructure(['errors' => ['atomic']]);
        $this->context(['responseMode' => 'bogus', 'requests' => ['customers' => []]])->assertStatus(422)->assertJsonStructure(['errors' => ['responseMode']]);

        $this->call('POST', '/api/v1/context', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token], '{"requests":')
            ->assertStatus(400)->assertJsonPath('errors.body.0', 'The request body must be valid JSON.');
    }

    public function test_the_number_of_requests_per_call_is_limited(): void
    {
        config()->set('core-api.limits.max_context_requests', 2);

        $this->context(['requests' => ['a' => ['resource' => 'customers'], 'b' => ['resource' => 'customers'], 'c' => ['resource' => 'customers']]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
    }

    public function test_failures_are_reported_per_request_and_the_status_reflects_them(): void
    {
        $this->makeCustomer();

        $mixed = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [], 'ghosts' => []]]);
        $mixed->assertOk()->assertJsonPath('data.customers.success', true)->assertJsonPath('data.ghosts.success', false)
            ->assertJsonPath('data.ghosts.errors.resource.0', "The resource 'ghosts' does not exist.");

        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['ghosts' => []]])->assertNotFound();
        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['nope' => 1]]])->assertStatus(422)
            ->assertJsonPath('data.customers.success', false)->assertJsonStructure(['data' => ['customers' => ['errors' => ['nope']]]]);
    }

    public function test_the_context_endpoint_only_accepts_post(): void
    {
        $this->getJson('/api/v1/context')->assertNotFound();
        $this->putJson('/api/v1/context', [])->assertStatus(405);
    }
}
