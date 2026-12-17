<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use Illuminate\Testing\TestResponse;

class ResponseShapeTest extends ApiIntegrationTestCase
{
    public function test_read_keys_are_stable_across_response_modes(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Ada']);

        foreach (['fullInfo', 'dataOnly', 'dataOnlySlim'] as $mode) {
            $list = $this->getJson("/api/v1/customers?responseMode={$mode}")->assertOk();
            $this->assertPayload($list, 'records');
            $list->assertJsonPath('results.customers.records.0.id', $customer->id);

            $single = $this->getJson("/api/v1/customers/{$customer->id}?responseMode={$mode}")->assertOk();
            $this->assertPayload($single, 'record');
            $single->assertJsonPath('results.customers.record.id', $customer->id);
        }

        $single = $this->context(['requests' => ['customers' => ['single' => true, 'first_name' => 'Ada']]])->assertOk();
        $this->assertPayload($single, 'record');
        $single->assertJsonPath('results.customers.record.id', $customer->id);

        $none = $this->context(['requests' => ['customers' => ['single' => true, 'first_name' => 'Nobody']]])->assertOk();
        $this->assertPayload($none, 'record');
        $none->assertJsonPath('results.customers.record', null);

        $empty = $this->getJson('/api/v1/customers?first_name=Nobody')->assertOk();
        $this->assertPayload($empty, 'records');
        $empty->assertJsonPath('results.customers.records', []);
    }

    public function test_write_and_bulk_payload_keys(): void
    {
        $created = $this->postJson('/api/v1/customers', ['first_name' => 'Ada', 'last_name' => 'One', 'state' => 'UT'])->assertCreated();
        $this->assertPayload($created, 'record');
        $id = $created->json('results.customers.record.id');

        $updated = $this->patchJson("/api/v1/customers/{$id}", ['first_name' => 'Grace'])->assertOk();
        $this->assertPayload($updated, 'record');
        $replaced = $this->putJson("/api/v1/customers/{$id}", ['first_name' => 'Grace', 'last_name' => 'Two', 'state' => 'UT'])->assertOk();
        $this->assertPayload($replaced, 'record');
        $custom = $this->postJson("/api/v1/customers/{$id}/actions/archive", [])->assertOk();
        $this->assertPayload($custom, 'result');
        $custom->assertJsonPath('results.customers.result.id', $id);

        $mass = $this->context(['requests' => ['customers' => ['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'inactive']]]])->assertOk();
        $this->assertPayload($mass, 'result');
        $mass->assertJsonPath('results.customers.result.affected', 1);

        config()->set('core-api.rest.delete_response', 'json');
        $deleted = $this->deleteJson("/api/v1/customers/{$id}")->assertOk();
        $this->assertPayload($deleted, 'record');
        $deleted->assertJsonPath('results.customers.record.deleted', true);
        $restored = $this->postJson("/api/v1/customers/{$id}/restore")->assertOk();
        $this->assertPayload($restored, 'record');

        $bulk = $this->postJson('/api/v1/customers/bulk', ['allOrNothing' => false, 'data' => [
            ['first_name' => 'Bulk', 'last_name' => 'One'], ['first_name' => 'Invalid'],
        ]])->assertOk();
        $this->assertPayload($bulk, 'records');
        $bulk->assertJsonPath('results.customers.records.0.record.first_name', 'Bulk')
            ->assertJsonPath('results.customers.records.1.success', false);
        $this->assertArrayNotHasKey('data', $bulk->json('results.customers.records.0'));
        $this->assertArrayNotHasKey('record', $bulk->json('results.customers.records.1'));
    }

    public function test_metadata_errors_and_replays_have_no_top_level_data(): void
    {
        $this->makeCustomer();
        $metadata = $this->getJson('/api/v1/customers?responseMode=columnData')->assertOk();
        $this->assertArrayNotHasKey('data', $metadata->json());
        $this->assertArrayNotHasKey('records', $metadata->json('results.customers'));

        $error = $this->getJson('/api/v1/ghosts')->assertNotFound();
        $this->assertArrayNotHasKey('data', $error->json());
        $this->assertArrayHasKey('errors', $error->json());

        $headers = ['Idempotency-Key' => 'response-shape-test'];
        $body = ['first_name' => 'Ada', 'last_name' => 'Replay'];
        $first = $this->postJson('/api/v1/customers', $body, $headers)->assertCreated();
        $replay = $this->postJson('/api/v1/customers', $body, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertPayload($first, 'record');
        $this->assertPayload($replay, 'record');
        $this->assertSame($first->json(), $replay->json());
    }

    private function assertPayload(TestResponse $response, string $key): void
    {
        $this->assertArrayNotHasKey('data', $response->json());
        $entry = $response->json('results.customers');
        $this->assertArrayHasKey($key, $entry);
        foreach (['data', 'records', 'record', 'result'] as $other) {
            if ($other !== $key) {
                $this->assertArrayNotHasKey($other, $entry);
            }
        }
    }
}
