<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class RestPutTest extends ApiIntegrationTestCase
{
    public function test_put_on_a_missing_record_returns_404(): void
    {
        $this->putJson('/api/v1/customers/999999', ['first_name' => 'A', 'last_name' => 'B'])->assertNotFound();
    }

    public function test_put_replaces_the_writable_representation(): void
    {
        $customer = $this->makeCustomer(['state' => 'UT', 'notes' => 'n', 'password' => 'hash']);

        $this->putJson("/api/v1/customers/{$customer->id}", ['first_name' => 'Only'])->assertStatus(422)->assertJsonStructure(['errors' => ['last_name']]);

        $this->putJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim", ['first_name' => 'New', 'last_name' => 'Name'])
            ->assertOk()->assertJsonPath('results.customers.record.state', null)->assertJsonPath('results.customers.record.notes', null);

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
}
