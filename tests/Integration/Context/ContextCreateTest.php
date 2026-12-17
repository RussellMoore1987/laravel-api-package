<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextCreateTest extends ApiIntegrationTestCase
{
    public function test_the_resource_shorthand_also_works_for_creates(): void
    {
        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'John', 'last_name' => 'Smith']]]])
            ->assertCreated()->assertJsonPath('results.customers.record.first_name', 'John');
    }
}
