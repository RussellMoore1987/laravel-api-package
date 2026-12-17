<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextDeleteTest extends ApiIntegrationTestCase
{
    public function test_delete_of_a_missing_id_returns_404(): void
    {
        $this->context(['requests' => ['customers' => ['action' => 'delete', 'id' => 999999]]])
            ->assertNotFound()->assertJsonPath('results.customers.success', false);
    }
}
