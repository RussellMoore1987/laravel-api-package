<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;

class ContextGeneralTest extends ApiIntegrationTestCase
{
    public function test_response_modes_in_the_body(): void
    {
        $this->makeCustomer();

        $this->context(['responseMode' => 'columnData', 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonMissingPath('results.customers.records')->assertJsonPath('info.responseMode', 'columnData')
            ->assertJsonStructure(['results' => ['customers' => ['info' => ['endpoint', 'columns', 'defaultParameters']]]]);

        $this->context(['responseMode' => 'formData', 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonPath('results.customers.info.form.first_name.type', 'text');

        $combined = $this->context(['responseMode' => ['dataOnlySlim', 'formData'], 'requests' => ['customers' => []]]);
        $combined->assertOk()->assertJsonMissingPath('info')->assertJsonStructure(['results' => ['customers' => ['records', 'info' => ['pagination', 'form']]]]);

        $this->context(['responseMode' => 'dataOnly', 'responseMeta' => ['columns'], 'requests' => ['customers' => []]])
            ->assertOk()->assertJsonStructure(['results' => ['customers' => ['info' => ['pagination', 'columns']]]]);
    }

    public function test_metadata_modes_do_not_perform_writes(): void
    {
        $this->context(['responseMode' => 'columnData', 'requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']]]])
            ->assertStatus(422)->assertJsonStructure(['results' => ['customers' => ['errors' => ['responseMode']]]]);

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_malformed_calls(): void
    {
        $this->context([])->assertStatus(400)->assertJsonStructure(['errors' => ['requests']]);
        $this->context(['requests' => []])->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
        $this->context(['requests' => 'customers'])->assertStatus(400);
        $this->context(['requests' => [['resource' => 'customers']]])->assertStatus(400);
        $this->context(['requests' => ['bad name' => []]])->assertStatus(400);
        $this->context(['requests' => ['customers' => 'nope']])->assertStatus(400);
        $this->context(['atomic' => 'maybe', 'requests' => ['customers' => []]])->assertStatus(400)->assertJsonStructure(['errors' => ['atomic']]);
        $this->context(['responseMode' => 'bogus', 'requests' => ['customers' => []]])->assertStatus(422)->assertJsonStructure(['errors' => ['responseMode']]);

        $this->call('POST', '/api/v1/context', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token], '{"requests":')
            ->assertStatus(400)->assertJsonPath('errors.body.0', 'The request body must be valid JSON.');
    }

    public function test_the_number_of_requests_per_call_is_limited(): void
    {
        config()->set('core-api.limits.max_context_requests', 2);

        $this->context(['requests' => ['a' => ['resource' => 'customers'], 'b' => ['resource' => 'customers'], 'c' => ['resource' => 'customers']]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['requests']]);
    }

    public function test_failures_are_reported_per_request_and_the_status_reflects_them(): void
    {
        $this->makeCustomer();

        $mixed = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => [], 'ghosts' => []]]);
        $mixed->assertOk()->assertJsonPath('results.customers.success', true)->assertJsonPath('results.ghosts.success', false)
            ->assertJsonPath('results.ghosts.errors.resource.0', "The resource 'ghosts' does not exist.");

        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['ghosts' => []]])->assertNotFound();
        $this->context(['responseMode' => 'dataOnlySlim', 'requests' => ['customers' => ['nope' => 1]]])->assertStatus(422)
            ->assertJsonPath('results.customers.success', false)->assertJsonStructure(['results' => ['customers' => ['errors' => ['nope']]]]);
    }

    public function test_the_context_endpoint_only_accepts_post(): void
    {
        $this->getJson('/api/v1/context')->assertNotFound();
        $this->putJson('/api/v1/context', [])->assertStatus(405);
    }
}
