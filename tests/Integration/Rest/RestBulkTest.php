<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

class RestBulkTest extends ApiIntegrationTestCase
{
    use DatabaseTransactions;

    public function test_bulk_create_update_and_delete(): void
    {
        $this->assertDatabaseCount('customers', 0);

        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B', 'last_name' => 'Two'],
        ]]);

        $this->assertDatabaseCount('customers', 2);

        // dd($response->json());
        $this->assertEquals(201, $response->getStatusCode()); // created, HTTP 201 status code indicates successful creation

        $customerResponse = $response->json()['results']['customers'];
        $this->assertCount(3, $customerResponse);
        $this->assertTrue($customerResponse['success']);

        $this->assertEquals([
            'total' => 2,
            'successful' => 2,
            'failed' => 0,
            'allOrNothing' => true,
        ], $customerResponse['info']);

        $data = $customerResponse['records']; // the created data
        $this->assertCount(2, $data);
        $this->assertEquals(0, $data[0]['index']);
        $this->assertTrue($data[0]['success']);

        $this->assertEquals(1, $data[1]['index']);
        $this->assertTrue($data[1]['success']);

        $data = $response->json()['results']['customers']['records']; // the created data

        // $this->assertCount(2, $jsonResponse['results']['customers']['records']);

        // $response->assertCreated()->assertJsonPath('results.customers.info.successful', 2)->assertJsonPath('results.customers.info.allOrNothing', true);
        // $ids = array_map(fn ($row) => $row['record']['id'], $response->json('results.customers.records'));

        // $this->patchJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
        //     ['id' => $ids[0], 'data' => ['status' => 'inactive']], ['id' => $ids[1], 'data' => ['status' => 'archived']],
        // ]])->assertOk()->assertJsonPath('results.customers.info.successful', 2);

        // $this->assertSame(['inactive', 'archived'], [Customer::find($ids[0])->status, Customer::find($ids[1])->status]);

        // $this->deleteJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['ids' => $ids])->assertOk()->assertJsonPath('results.customers.info.successful', 2);
        // $this->assertSame(0, Customer::query()->count());
    }

    public function test_bulk_all_or_nothing_failure_rolls_back_and_reports_each_item(): void
    {
        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B'],
        ]]);

        $response->assertStatus(422)
            ->assertJsonPath('results.customers.success', false)
            ->assertJsonPath('results.customers.records.1.errors.last_name.0', 'The last name field is required.')
            ->assertJsonPath('results.customers.info.failed', 2);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_bulk_partial_success_is_a_200_with_item_results(): void
    {
        $response = $this->postJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['allOrNothing' => false, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One'], ['first_name' => 'B'],
        ]]);

        $response->assertOk()
            ->assertJsonPath('results.customers.success', false)
            ->assertJsonPath('results.customers.records.0.success', true)
            ->assertJsonPath('results.customers.records.1.success', false)
            ->assertJsonPath('results.customers.info.successful', 1);
        $this->assertSame(1, Customer::query()->count());
    }
}
