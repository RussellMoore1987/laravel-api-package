<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextBulkTest extends ApiIntegrationTestCase
{
    public function test_bulk_requests(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [
            'action' => 'create', 'bulk' => true, 'allOrNothing' => true,
            'data' => [['first_name' => 'John'], ['first_name' => 'Mary']],
        ]]]);

        $response->assertStatus(422)->assertJsonPath('results.customers.info.failed', 2);
        $this->assertSame(0, Customer::query()->count());

        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [
            'action' => 'create', 'bulk' => true,
            'data' => [['first_name' => 'John', 'last_name' => 'A'], ['first_name' => 'Mary', 'last_name' => 'B']],
        ]]]);

        $response->assertCreated()->assertJsonPath('results.customers.info.successful', 2);
    }
}
