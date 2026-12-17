<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Tag;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class RestGeneralTest extends ApiIntegrationTestCase
{
    public function test_response_modes_are_selected_with_a_query_parameter(): void
    {
        $this->makeCustomer();

        $dataOnly = $this->getJson('/api/v1/customers?responseMode=dataOnly');
        $dataOnly->assertOk()->assertJsonPath('info.responseMode', 'dataOnly');
        $this->assertSame(['pagination'], array_keys($dataOnly->json('results.customers.info')));

        $slim = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim');
        $this->assertSame(['results'], array_keys($slim->json()));

        $columns = $this->getJson('/api/v1/customers?responseMode=columnData');
        $columns->assertOk()->assertJsonMissingPath('results.customers.records')->assertJsonPath('results.customers.info.columns.id.readable', true);

        $form = $this->getJson('/api/v1/customers?responseMode=formData');
        $form->assertOk()->assertJsonPath('results.customers.info.form.first_name.required', true);
        $this->assertSame(['form'], array_keys($form->json('results.customers.info')));

        $meta = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&responseMeta=form,columns');
        $this->assertEqualsCanonicalizing(['pagination', 'form', 'columns'], array_keys($meta->json('results.customers.info')));
    }

    public function test_unknown_response_modes_are_rejected(): void
    {
        $this->getJson('/api/v1/customers?responseMode=everything')->assertStatus(422)->assertJsonPath('errors.responseMode.0', 'Unknown response mode.');
        $this->getJson('/api/v1/customers?responseMeta=secrets')->assertStatus(422)->assertJsonStructure(['errors' => ['responseMeta']]);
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
            ->assertJsonCount(1, 'results.customers.records.0.addresses')
            ->assertJsonCount(1, 'results.customers.records.0.orders')
            ->assertJsonPath('results.customers.records.0.orders.0.status', 'open');
        $this->assertSame(['id', 'status'], array_keys($response->json('results.customers.records.0.orders.0')));
    }

    public function test_parents_can_be_filtered_by_related_records(): void
    {
        $with = $this->makeCustomer(['last_name' => 'With']);
        $this->makeCustomer(['last_name' => 'Without']);
        $this->makeOrder($with, ['status' => 'open']);
        $this->makeOrder($with, ['status' => 'open']);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open')
            ->assertJsonCount(1, 'results.customers.records')->assertJsonPath('results.customers.records.0.last_name', 'With');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open&whereHas[orders][count]=3::gte')
            ->assertJsonCount(0, 'results.customers.records');
    }

    public function test_many_to_many_relationships(): void
    {
        $product = $this->makeProduct(['name' => 'Shirt']);
        $product->tags()->attach(Tag::query()->create(['name' => 'Summer'])->id);

        $this->getJson('/api/v1/products?responseMode=dataOnlySlim&include=tags')
            ->assertOk()->assertJsonPath('results.products.records.0.tags.0.name', 'Summer');
    }

    public function test_method_calls_are_returned_per_record(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&methodCalls=fullName,orderCount')
            ->assertOk()
            ->assertJsonPath('results.customers.records.0.fullName', 'Ada Lovelace')
            ->assertJsonPath('results.customers.records.0.orderCount', 0);
    }

    public function test_soft_deleted_records_can_be_listed_on_request(): void
    {
        $this->makeCustomer(['last_name' => 'Here']);
        $this->makeCustomer(['last_name' => 'Gone'])->delete();

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&trashed=only')
            ->assertOk()->assertJsonCount(1, 'results.customers.records')->assertJsonPath('results.customers.records.0.last_name', 'Gone');
    }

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
