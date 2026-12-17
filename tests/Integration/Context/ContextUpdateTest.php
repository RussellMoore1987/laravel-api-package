<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextUpdateTest extends ApiIntegrationTestCase
{
    public function test_update_of_a_missing_id_returns_404(): void
    {
        $this->context(['requests' => ['customers' => ['action' => 'update', 'id' => 999999, 'data' => ['first_name' => 'New']]]])
            ->assertNotFound()->assertJsonPath('data.customers.success', false);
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
}
