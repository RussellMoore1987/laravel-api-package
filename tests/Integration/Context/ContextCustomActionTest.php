<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextCustomActionTest extends ApiIntegrationTestCase
{
    public function test_collection_custom_action(): void
    {
        $primary = $this->makeCustomer();
        $duplicate = $this->makeCustomer();

        $this->context(['requests' => ['customers' => [
            'action' => 'custom', 'customAction' => 'mergeDuplicates',
            'data' => ['primaryCustomerId' => $primary->id, 'duplicateCustomerId' => $duplicate->id],
        ]]])->assertOk()->assertJsonPath('data.customers.data.merged', true);

        $this->assertSoftDeleted('customers', ['id' => $duplicate->id]);
    }
}
