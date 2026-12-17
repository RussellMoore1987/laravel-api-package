<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class RestDeleteTest extends ApiIntegrationTestCase
{
    public function test_deleting_and_restoring(): void
    {
        $customer = $this->makeCustomer();

        $delete = $this->deleteJson("/api/v1/customers/{$customer->id}");
        $delete->assertNoContent();
        $this->assertSame('', $delete->getContent());
        $this->getJson("/api/v1/customers/{$customer->id}")->assertNotFound();

        $this->postJson("/api/v1/customers/{$customer->id}/restore?responseMode=dataOnlySlim")
            ->assertOk()->assertJsonPath('results.customers.record.id', $customer->id);
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk();

        $this->postJson("/api/v1/customers/{$customer->id}/restore")->assertNotFound();
    }

    public function test_deleting_can_answer_with_json(): void
    {
        config()->set('core-api.rest.delete_response', 'json');
        $customer = $this->makeCustomer();

        $this->deleteJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")
            ->assertOk()->assertJsonPath('results.customers.record', ['id' => $customer->id, 'deleted' => true]);
    }

    public function test_deleting_a_missing_record(): void
    {
        $this->deleteJson('/api/v1/customers/999999')->assertNotFound();
    }
}
