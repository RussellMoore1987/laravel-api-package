<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class RestPatchTest extends ApiIntegrationTestCase
{
    public function test_patching_a_record(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Old', 'last_name' => 'Name']);

        $this->patchJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim", ['first_name' => 'New'])
            ->assertOk()->assertJsonPath('results.customers.record.first_name', 'New')->assertJsonPath('results.customers.record.last_name', 'Name');
    }

    public function test_patch_validation_errors_are_reported(): void
    {
        $customer = $this->makeCustomer();

        $this->patchJson("/api/v1/customers/{$customer->id}", ['status' => 'invalid'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['status']]);
    }

    public function test_patching_a_missing_record_returns_404(): void
    {
        $this->patchJson('/api/v1/customers/999999', ['first_name' => 'New'])->assertNotFound();
    }

    public function test_patch_rejects_non_writable_fields(): void
    {
        $customer = $this->makeCustomer();

        $this->patchJson("/api/v1/customers/{$customer->id}", ['id' => 42])
            ->assertStatus(422)->assertJsonPath('errors.id.0', 'This field is not writable.');
    }
}
