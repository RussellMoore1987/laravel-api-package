<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class RestPostTest extends ApiIntegrationTestCase
{
    public function test_creating_a_record(): void
    {
        $response = $this->postJson('/api/v1/customers?responseMode=dataOnly', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com']);

        $response->assertCreated()
            ->assertJsonPath('results.customers.success', true)
            ->assertJsonPath('results.customers.record.first_name', 'Ada')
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

    public function test_record_and_collection_custom_actions(): void
    {
        $customer = $this->makeCustomer();
        $duplicate = $this->makeCustomer();

        $this->postJson("/api/v1/customers/{$customer->id}/actions/archive?responseMode=dataOnlySlim", ['reason' => 'dupe'])
            ->assertOk()->assertJsonPath('results.customers.result.status', 'archived');

        $this->postJson('/api/v1/customers/actions/mergeDuplicates?responseMode=dataOnlySlim', ['primaryCustomerId' => $customer->id, 'duplicateCustomerId' => $duplicate->id])
            ->assertOk()->assertJsonPath('results.customers.result.merged', true);

        $this->postJson("/api/v1/customers/{$customer->id}/actions/nope")->assertNotFound();
        $this->postJson('/api/v1/customers/actions/mergeDuplicates', [])->assertStatus(422)->assertJsonStructure(['errors' => ['primaryCustomerId']]);
    }
}
