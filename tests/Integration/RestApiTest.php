<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Tag;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

class RestApiTest extends TestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->actAsClient();
    }

    /** @return array<string, string> */
    private function jsonServer(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
    }

    // ------------------------------------------------------------------ read

    public function test_listing_uses_the_default_full_info_response(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        $response = $this->getJson('/api/v1/customers');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('data.customers.success', true)
            ->assertJsonPath('data.customers.data.0.first_name', 'Ada')
            ->assertJsonPath('data.customers.info.pagination.currentPage', 1)
            ->assertJsonPath('data.customers.info.pagination.totalItems', 1)
            ->assertJsonPath('data.customers.info.endpoint.resource', 'customers')
            ->assertJsonPath('info.api.version', 'v1')
            ->assertJsonPath('info.requestCount', 1)
            ->assertJsonPath('info.responseMode', 'fullInfo')
            ->assertJsonStructure(['data' => ['customers' => ['info' => ['form', 'columns', 'defaultParameters']]], 'info' => ['rateLimit', 'quota']]);
    }

    public function test_response_modes_are_selected_with_a_query_parameter(): void
    {
        $this->makeCustomer();

        $dataOnly = $this->getJson('/api/v1/customers?responseMode=dataOnly');
        $dataOnly->assertOk()->assertJsonPath('info.responseMode', 'dataOnly');
        $this->assertSame(['pagination'], array_keys($dataOnly->json('data.customers.info')));

        $slim = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim');
        $this->assertSame(['data'], array_keys($slim->json()));

        $columns = $this->getJson('/api/v1/customers?responseMode=columnData');
        $columns->assertOk()->assertJsonMissingPath('data.customers.data')->assertJsonPath('data.customers.info.columns.id.readable', true);

        $form = $this->getJson('/api/v1/customers?responseMode=formData');
        $form->assertOk()->assertJsonPath('data.customers.info.form.first_name.required', true);
        $this->assertSame(['form'], array_keys($form->json('data.customers.info')));

        $meta = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&responseMeta=form,columns');
        $this->assertEqualsCanonicalizing(['pagination', 'form', 'columns'], array_keys($meta->json('data.customers.info')));
    }

    public function test_unknown_response_modes_are_rejected(): void
    {
        $this->getJson('/api/v1/customers?responseMode=everything')->assertStatus(422)->assertJsonPath('errors.responseMode.0', 'Unknown response mode.');
        $this->getJson('/api/v1/customers?responseMeta=secrets')->assertStatus(422)->assertJsonStructure(['errors' => ['responseMeta']]);
    }

    public function test_query_string_filters(): void
    {
        $this->makeCustomer(['last_name' => 'Adams', 'state' => 'UT', 'status' => 'active', 'orders_count' => 1, 'email' => null]);
        $this->makeCustomer(['last_name' => 'Brown', 'state' => 'ID', 'status' => 'inactive', 'orders_count' => 6]);
        $this->makeCustomer(['last_name' => 'Clark', 'state' => 'WY', 'status' => 'active', 'orders_count' => 9]);

        $names = fn (string $query) => array_column($this->getJson('/api/v1/customers?responseMode=dataOnlySlim&'.$query)->assertOk()->json('data.customers.data'), 'last_name');

        $this->assertSame(['Adams'], $names('state=UT'));
        $this->assertSame(['Brown', 'Clark'], $names('orders_count=5::gte'));
        $this->assertSame(['Adams', 'Brown'], $names('state=UT,ID::in'));
        $this->assertSame(['Brown'], $names('status=active::neq'));
        $this->assertSame(['Adams'], $names('email=::null'));
        $this->assertSame(['Clark'], $names('state=WY&status=active'));
        $this->assertSame(['Brown', 'Clark'], $names('last_name=r::contains'));
        $this->assertSame(['Brown'], $names('filter[state]=ID'));
        $this->assertSame(['Adams'], $names('state[]=UT'));
        $this->assertSame(['Adams', 'Brown'], $names('orders_count=1,6::between'));
    }

    public function test_the_filters_parameter_accepts_a_json_boolean_tree(): void
    {
        $this->makeCustomer(['last_name' => 'Adams', 'state' => 'UT', 'orders_count' => 1]);
        $this->makeCustomer(['last_name' => 'Brown', 'state' => 'ID', 'orders_count' => 6]);
        $this->makeCustomer(['last_name' => 'Clark', 'state' => 'WY', 'orders_count' => 9]);

        $filters = json_encode(['and' => [['or' => [['state' => 'UT'], ['state' => 'WY']]], ['orders_count' => '5::gte']]]);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&filters='.urlencode($filters))
            ->assertOk()
            ->assertJsonCount(1, 'data.customers.data')
            ->assertJsonPath('data.customers.data.0.last_name', 'Clark');
    }

    public function test_columns_ordering_and_pagination(): void
    {
        foreach (['Cy', 'Al', 'Bo', 'Di', 'Ed'] as $name) {
            $this->makeCustomer(['first_name' => $name, 'last_name' => 'Same']);
        }

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnly&columns=id,first_name&orderBy=first_name::asc&page=2&perPage=2');

        $response->assertOk()
            ->assertJsonPath('data.customers.data.0.first_name', 'Cy')
            ->assertJsonPath('data.customers.data.1.first_name', 'Di')
            ->assertJsonPath('data.customers.info.pagination.currentPage', 2)
            ->assertJsonPath('data.customers.info.pagination.lastPage', 3)
            ->assertJsonPath('data.customers.info.pagination.previousPage', 1)
            ->assertJsonPath('data.customers.info.pagination.nextPage', 3);
        $this->assertSame(['id', 'first_name'], array_keys($response->json('data.customers.data.0')));

        $links = $response->json('data.customers.info.pagination.links');
        $this->assertStringContainsString('/api/v1/customers?', $links['next']);
        $this->assertStringContainsString('page=3', $links['next']);
        $this->assertStringContainsString('orderBy=first_name', $links['next'], 'navigation links preserve the query');
        $this->assertStringContainsString('page=1', $links['first']);
    }

    public function test_limit_and_offset(): void
    {
        foreach (range(1, 4) as $i) {
            $this->makeCustomer(['last_name' => "L{$i}"]);
        }

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnly&limit=2&offset=1');

        $response->assertOk()->assertJsonPath('data.customers.data.0.last_name', 'L2')->assertJsonMissingPath('data.customers.info');
    }

    public function test_reading_a_single_record(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Solo']);

        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")
            ->assertOk()
            ->assertJsonPath('data.customers.success', true)
            ->assertJsonPath('data.customers.data.first_name', 'Solo')
            ->assertJsonMissingPath('data.customers.data.0');
    }

    public function test_missing_records_resources_and_routes_return_json_errors(): void
    {
        $this->getJson('/api/v1/customers/999999')->assertNotFound()->assertJsonPath('errors.resource.0', 'The record was not found.');
        $this->getJson('/api/v1/customers/abc')->assertNotFound();
        $this->getJson('/api/v1/ghosts')->assertNotFound()->assertJsonPath('errors.resource.0', "The resource 'ghosts' does not exist.");
        $this->getJson('/api/v9/customers')->assertNotFound();
    }

    public function test_relationships_can_be_included_and_shaped(): void
    {
        $customer = $this->makeCustomer(['last_name' => 'Has']);
        Address::query()->create(['customer_id' => $customer->id, 'line1' => '1 Main', 'city' => 'Provo', 'state' => 'UT']);
        $this->makeOrder($customer, ['status' => 'open', 'total' => 10]);
        $this->makeOrder($customer, ['status' => 'shipped', 'total' => 20]);

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&include=addresses,orders&relationships[orders][status]=open&relationships[orders][columns]=id,status');

        $response->assertOk()
            ->assertJsonCount(1, 'data.customers.data.0.addresses')
            ->assertJsonCount(1, 'data.customers.data.0.orders')
            ->assertJsonPath('data.customers.data.0.orders.0.status', 'open');
        $this->assertSame(['id', 'status'], array_keys($response->json('data.customers.data.0.orders.0')));
    }

    public function test_parents_can_be_filtered_by_related_records(): void
    {
        $with = $this->makeCustomer(['last_name' => 'With']);
        $this->makeCustomer(['last_name' => 'Without']);
        $this->makeOrder($with, ['status' => 'open']);
        $this->makeOrder($with, ['status' => 'open']);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open')
            ->assertJsonCount(1, 'data.customers.data')->assertJsonPath('data.customers.data.0.last_name', 'With');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open&whereHas[orders][count]=3::gte')
            ->assertJsonCount(0, 'data.customers.data');
    }

    public function test_many_to_many_relationships(): void
    {
        $product = $this->makeProduct(['name' => 'Shirt']);
        $product->tags()->attach(Tag::query()->create(['name' => 'Summer'])->id);

        $this->getJson('/api/v1/products?responseMode=dataOnlySlim&include=tags')
            ->assertOk()->assertJsonPath('data.products.data.0.tags.0.name', 'Summer');
    }

    public function test_method_calls_are_returned_per_record(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&methodCalls=fullName,orderCount')
            ->assertOk()
            ->assertJsonPath('data.customers.data.0.fullName', 'Ada Lovelace')
            ->assertJsonPath('data.customers.data.0.orderCount', 0);
    }

    public function test_soft_deleted_records_can_be_listed_on_request(): void
    {
        $this->makeCustomer(['last_name' => 'Here']);
        $this->makeCustomer(['last_name' => 'Gone'])->delete();

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&trashed=only')
            ->assertOk()->assertJsonCount(1, 'data.customers.data')->assertJsonPath('data.customers.data.0.last_name', 'Gone');
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_queries_are_rejected_with_json_errors(string $query, int $status, string $errorKey): void
    {
        $this->getJson('/api/v1/customers?'.$query)->assertStatus($status)->assertJsonStructure(['errors' => [$errorKey]]);
    }

    /** @return array<string, array{string, int, string}> */
    public static function invalidQueries(): array
    {
        return [
            'unknown column' => ['columns=nope', 422, 'columns'],
            'hidden column' => ['columns=password', 422, 'columns'],
            'unknown filter field' => ['nope=1', 422, 'nope'],
            'hidden filter field' => ['password=x', 422, 'password'],
            'bad operator for field' => ['email=x::startsWith', 422, 'email'],
            'bad integer' => ['orders_count=abc', 422, 'orders_count'],
            'bad order' => ['orderBy=password', 422, 'orderBy'],
            'bad order direction' => ['orderBy=id::sideways', 422, 'orderBy'],
            'page too large' => ['perPage=1000', 422, 'perPage'],
            'zero page' => ['page=0', 422, 'page'],
            'unexposed relationship' => ['include=internalLogs', 422, 'include'],
            'bad include' => ['include=orders;x', 422, 'include'],
            'filters json' => ['filters={bad', 400, 'filters'],
            'filter not object' => ['filter=x', 400, 'filter'],
            'unknown method call' => ['methodCalls=delete', 422, 'methodCalls'],
        ];
    }

    // ---------------------------------------------------------------- create

    public function test_creating_a_record(): void
    {
        $response = $this->postJson('/api/v1/customers?responseMode=dataOnly', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com']);

        $response->assertCreated()
            ->assertJsonPath('data.customers.success', true)
            ->assertJsonPath('data.customers.data.first_name', 'Ada')
            ->assertJsonPath('info.responseMode', 'dataOnly');

        $this->assertDatabaseHas('customers', ['email' => 'ada@example.com', 'is_admin' => 0]);
    }

    public function test_validation_errors_use_the_documented_shape(): void
    {
        $response = $this->postJson('/api/v1/customers', ['email' => 'x@y.z']);

        $response->assertStatus(422)->assertExactJson(['errors' => [
            'first_name' => ['The first name field is required.'],
            'last_name' => ['The last name field is required.'],
        ]]);
    }

    public function test_every_error_key_maps_to_an_array(): void
    {
        $errors = $this->postJson('/api/v1/customers', ['first_name' => str_repeat('x', 200), 'orders_count' => 'x'])->assertStatus(422)->json('errors');

        foreach ($errors as $messages) {
            $this->assertIsArray($messages);
            $this->assertNotEmpty($messages);
        }
    }

    public function test_non_writable_fields_are_rejected_not_ignored(): void
    {
        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', 'is_admin' => true, 'id' => 5])
            ->assertStatus(422)
            ->assertJsonPath('errors.is_admin.0', 'This field is not writable.')
            ->assertJsonPath('errors.id.0', 'This field is not writable.');

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_conflicts_return_409(): void
    {
        $this->makeCustomer(['email' => 'dup@example.com']);

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'dup@example.com'])
            ->assertStatus(409)->assertJsonPath('errors.conflict.0', 'The request conflicts with existing data.');
    }

    public function test_malformed_bodies_are_bad_requests(): void
    {
        $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer(), '{"first_name":')
            ->assertStatus(400)->assertJsonPath('errors.body.0', 'The request body must be valid JSON.');

        $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer(), '"just a string"')
            ->assertStatus(400);

        $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer(), '[{"first_name":"A"}]')
            ->assertStatus(422)->assertJsonStructure(['errors' => ['data']]);
    }

    // ---------------------------------------------------------------- update

    public function test_patching_a_record(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Old', 'last_name' => 'Name']);

        $this->patchJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim", ['first_name' => 'New'])
            ->assertOk()->assertJsonPath('data.customers.data.first_name', 'New')->assertJsonPath('data.customers.data.last_name', 'Name');
    }

    public function test_put_replaces_the_writable_representation(): void
    {
        $customer = $this->makeCustomer(['state' => 'UT', 'notes' => 'n', 'password' => 'hash']);

        $this->putJson("/api/v1/customers/{$customer->id}", ['first_name' => 'Only'])->assertStatus(422)->assertJsonStructure(['errors' => ['last_name']]);

        $this->putJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim", ['first_name' => 'New', 'last_name' => 'Name'])
            ->assertOk()->assertJsonPath('data.customers.data.state', null)->assertJsonPath('data.customers.data.notes', null);

        $this->assertSame('hash', Customer::query()->find($customer->id)->password);
    }

    #[DefineEnvironment('disablePut')]
    public function test_put_can_be_disabled(): void
    {
        $customer = $this->makeCustomer();

        $this->putJson("/api/v1/customers/{$customer->id}", ['first_name' => 'A', 'last_name' => 'B'])->assertStatus(405);
    }

    protected function disablePut($app): void
    {
        $app['config']->set('core-api.rest.enable_put', false);
    }

    // ---------------------------------------------------------------- delete

    public function test_deleting_and_restoring(): void
    {
        $customer = $this->makeCustomer();

        $delete = $this->deleteJson("/api/v1/customers/{$customer->id}");
        $delete->assertNoContent();
        $this->assertSame('', $delete->getContent());
        $this->getJson("/api/v1/customers/{$customer->id}")->assertNotFound();

        $this->postJson("/api/v1/customers/{$customer->id}/restore?responseMode=dataOnlySlim")
            ->assertOk()->assertJsonPath('data.customers.data.id', $customer->id);
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk();

        $this->postJson("/api/v1/customers/{$customer->id}/restore")->assertNotFound();
    }

    public function test_deleting_can_answer_with_json(): void
    {
        config()->set('core-api.rest.delete_response', 'json');
        $customer = $this->makeCustomer();

        $this->deleteJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")
            ->assertOk()->assertJsonPath('data.customers.data', ['id' => $customer->id, 'deleted' => true]);
    }

    public function test_deleting_a_missing_record(): void
    {
        $this->deleteJson('/api/v1/customers/999999')->assertNotFound();
    }

    // -------------------------------------------------------- custom actions

    public function test_record_and_collection_custom_actions(): void
    {
        $customer = $this->makeCustomer();
        $duplicate = $this->makeCustomer();

        $this->postJson("/api/v1/customers/{$customer->id}/actions/archive?responseMode=dataOnlySlim", ['reason' => 'dupe'])
            ->assertOk()->assertJsonPath('data.customers.data.status', 'archived');

        $this->postJson('/api/v1/customers/actions/mergeDuplicates?responseMode=dataOnlySlim', ['primaryCustomerId' => $customer->id, 'duplicateCustomerId' => $duplicate->id])
            ->assertOk()->assertJsonPath('data.customers.data.merged', true);

        $this->postJson("/api/v1/customers/{$customer->id}/actions/nope")->assertNotFound();
        $this->postJson('/api/v1/customers/actions/mergeDuplicates', [])->assertStatus(422)->assertJsonStructure(['errors' => ['primaryCustomerId']]);
    }

    // ------------------------------------------------------------------ bulk

    public function test_bulk_create_update_and_delete(): void
    {
        $create = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B', 'last_name' => 'Two'],
        ]]);
        $create->assertCreated()->assertJsonPath('data.customers.info.successful', 2)->assertJsonPath('data.customers.info.allOrNothing', true);
        $ids = array_map(fn ($row) => $row['data']['id'], $create->json('data.customers.data'));

        $this->patchJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
            ['id' => $ids[0], 'data' => ['status' => 'inactive']], ['id' => $ids[1], 'data' => ['status' => 'archived']],
        ]])->assertOk()->assertJsonPath('data.customers.info.successful', 2);

        $this->assertSame(['inactive', 'archived'], [Customer::find($ids[0])->status, Customer::find($ids[1])->status]);

        $this->deleteJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['ids' => $ids])->assertOk()->assertJsonPath('data.customers.info.successful', 2);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_bulk_all_or_nothing_failure_rolls_back_and_reports_each_item(): void
    {
        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B'],
        ]]);

        $response->assertStatus(422)
            ->assertJsonPath('data.customers.success', false)
            ->assertJsonPath('data.customers.data.1.errors.last_name.0', 'The last name field is required.')
            ->assertJsonPath('data.customers.info.failed', 2);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_bulk_partial_success_is_a_200_with_item_results(): void
    {
        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['allOrNothing' => false, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B'],
        ]]);

        $response->assertOk()
            ->assertJsonPath('data.customers.success', false)
            ->assertJsonPath('data.customers.data.0.success', true)
            ->assertJsonPath('data.customers.data.1.success', false)
            ->assertJsonPath('data.customers.info.successful', 1);
        $this->assertSame(1, Customer::query()->count());
    }

    // --------------------------------------------------------------- headers

    public function test_responses_carry_rate_limit_and_security_headers(): void
    {
        $response = $this->getJson('/api/v1/customers');

        $response->assertHeader('X-RateLimit-Limit', '120')
            ->assertHeader('X-RateLimit-Remaining', '119')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Quota-Used', '1');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotNull($response->headers->get('X-RateLimit-Reset'));
    }
}
