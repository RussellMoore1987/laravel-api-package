<?php

namespace CoreIntegration\LaravelApi\Tests\Security;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\TestUser;
use CoreIntegration\LaravelApi\Tests\Fixtures\Support\ThrowingResolver;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

class InputHardeningTest extends TestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->actAsClient();
    }

    /** @return array<string, string> */
    private function jsonServer(string $contentType = 'application/json'): array
    {
        return ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
    }

    // ---------------------------------------------------- malformed payloads

    /** @return array<string, array{string}> */
    public static function malformedBodies(): array
    {
        return [
            'truncated' => ['{"first_name":"A"'],
            'trailing comma' => ['{"first_name":"A",}'],
            'single quotes' => ["{'first_name':'A'}"],
            'bare word' => ['hello'],
            'byte order mark' => ["\xEF\xBB\xBF{\"first_name\":\"A\"}"],
            'invalid utf8' => ["{\"first_name\":\"\xB1\x31\"}"],
            'NaN' => ['{"first_name":NaN}'],
            'unterminated string' => ['{"first_name":"A'],
            'scalar' => ['42'],
            'quoted string' => ['"text"'],
            'null' => ['null'],
            'depth bomb' => [str_repeat('[', 200).str_repeat(']', 200)],
            'object depth bomb' => [str_repeat('{"a":', 150).'1'.str_repeat('}', 150)],
        ];
    }

    #[DataProvider('malformedBodies')]
    public function test_malformed_bodies_are_rejected_cleanly(string $body): void
    {
        foreach (['/api/v1/customers', '/api/v1/context', '/api/v1/customers/bulk'] as $uri) {
            $response = $this->call('POST', $uri, [], [], [], $this->jsonServer(), $body);

            $this->assertContains($response->getStatusCode(), [400, 422], "{$uri}: ".$response->getContent());
            $response->assertJsonStructure(['errors']);
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_unexpected_content_types_never_cause_server_errors(): void
    {
        foreach (['application/xml' => '<customer><first_name>A</first_name></customer>', 'text/plain' => 'first_name=A', 'application/octet-stream' => "\x00\x01\x02", 'multipart/form-data' => 'garbage'] as $type => $body) {
            $response = $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer($type), $body);

            $this->assertLessThan(500, $response->getStatusCode(), $type);
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_json_without_a_json_content_type_is_still_parsed_strictly(): void
    {
        $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer('text/plain'), '{"first_name":"A","last_name":"B"}')->assertCreated();
        $this->call('POST', '/api/v1/customers', [], [], [], $this->jsonServer('text/plain'), '{"first_name":')->assertStatus(400);
    }

    public function test_type_confusion_in_write_payloads_is_a_validation_error(): void
    {
        $values = [[1], ['a' => 'b'], [[]], true, 1.5, null, str_repeat('x', 500)];

        foreach (['first_name', 'last_name', 'email', 'status', 'state', 'active', 'lifetime_value', 'orders_count', 'last_order_at', 'assigned_user_id', 'notes'] as $field) {
            foreach ($values as $value) {
                $response = $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', $field => $value]);

                $this->assertLessThan(500, $response->getStatusCode(), $field.' = '.json_encode($value));
            }
        }
    }

    public function test_type_confusion_in_query_controls_never_causes_server_errors(): void
    {
        $queries = [
            'page[]=1', 'page[a]=1', 'perPage[]=5', 'limit[a]=b', 'offset[]=1', 'orderBy[a]=b', 'orderBy[]=id', 'sort[a]=b',
            'columns[a]=id', 'columns[]=id&columns[]=password', 'columns[][]=id', 'include[a][b]=c', 'include[]=orders', 'include[][]=x',
            'relationships=x', 'relationships[]=x', 'relationships[orders]=x', 'whereHas=x', 'whereHas[]=x', 'whereHas[orders]=x',
            'filter[]=x', 'filter[a][b][c]=d', 'filters[]=x', 'filters[and]=x', 'filters[or][]=x', 'trashed[]=only', 'methodCalls[a]=b',
            'responseMode[]=dataOnly', 'responseMode[a]=b', 'responseMeta[a]=b', 'responseMeta[]=form', 'status[operator]=in&status[value][]=a',
            'status[operator][]=in', 'status[value]=x', 'state[a]=b',
        ];

        foreach ($queries as $query) {
            $response = $this->getJson('/api/v1/customers?'.$query);

            $this->assertLessThan(500, $response->getStatusCode(), $query.' => '.$response->getContent());
            $this->assertContains($response->getStatusCode(), [200, 400, 422], $query);
        }
    }

    public function test_type_confusion_in_context_requests_never_causes_server_errors(): void
    {
        $bodies = [
            ['requests' => ['customers' => ['include' => 5]]],
            ['requests' => ['customers' => ['include' => [['a']]]]],
            ['requests' => ['customers' => ['filters' => 'x']]],
            ['requests' => ['customers' => ['filters' => ['and' => 'x']]]],
            ['requests' => ['customers' => ['filters' => ['relationship' => 'orders']]]],
            ['requests' => ['customers' => ['orderBy' => ['a' => 'b']]]],
            ['requests' => ['customers' => ['page' => ['a']]]],
            ['requests' => ['customers' => ['id' => ['a']]]],
            ['requests' => ['customers' => ['action' => ['create']]]],
            ['requests' => ['customers' => ['data' => 'x', 'action' => 'create']]],
            ['requests' => ['customers' => ['resource' => ['customers']]]],
            ['requests' => ['customers' => ['bulk' => 'x']]],
            ['requests' => ['customers' => ['single' => ['x']]]],
            ['requests' => ['customers' => ['whereHas' => ['orders' => 'x']]]],
            ['requests' => ['customers' => ['relationships' => ['orders' => 'x']]]],
            ['requests' => ['customers' => ['methodCalls' => ['a' => 'b']]]],
            ['requests' => ['customers' => ['customAction' => ['x'], 'action' => 'custom']]],
            ['atomic' => ['x'], 'requests' => ['customers' => []]],
            ['responseMode' => 5, 'requests' => ['customers' => []]],
            ['responseMeta' => ['a' => 'b'], 'requests' => ['customers' => []]],
            ['requests' => ['customers' => ['trashed' => ['x']]]],
        ];

        foreach ($bodies as $body) {
            $response = $this->postJson('/api/v1/context', $body);

            $this->assertLessThan(500, $response->getStatusCode(), json_encode($body).' => '.$response->getContent());
        }
    }

    // -------------------------------------------------------------- resource limits

    public function test_oversized_inputs_are_refused(): void
    {
        $makeFilters = fn (int $count) => array_map(fn ($i) => ['last_name' => "n{$i}"], range(1, $count));

        $deep = ['last_name' => 'x'];
        for ($i = 0; $i < 12; $i++) {
            $deep = ['and' => [$deep]];
        }

        $requests = [
            'in list' => ['customers' => ['state' => range(1, 1001)]],
            'too many conditions' => ['customers' => ['or' => $makeFilters(150)]],
            'nested too deep' => ['customers' => $deep],
            'long value' => ['customers' => ['last_name' => str_repeat('a', 2001)]],
            'too many includes' => ['customers' => ['include' => implode(',', array_map(fn ($i) => "relation{$i}", range(1, 25)))]],
            'bulk too large' => ['customers' => ['action' => 'create', 'bulk' => true, 'data' => array_fill(0, 101, ['first_name' => 'A', 'last_name' => 'B'])]],
            'page too large' => ['customers' => ['perPage' => 101]],
        ];

        foreach ($requests as $label => $request) {
            $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => $request]);

            $this->assertSame(422, $response->getStatusCode(), $label.': '.$response->getContent());
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_the_per_call_complexity_budget_stops_expensive_calls(): void
    {
        $includes = 'orders.items.product,addresses';
        $requests = [];
        foreach (range(1, 25) as $i) {
            $requests["r{$i}"] = ['resource' => 'customers', 'include' => $includes, 'orderBy' => 'id', 'methodCalls' => 'fullName,lifetime,orderCount'];
        }

        $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => $requests]);

        $rejected = array_filter($response->json('results'), fn ($entry) => ! $entry['success']);
        $this->assertNotEmpty($rejected, 'some requests must be refused once the budget is spent');
        $this->assertArrayHasKey('complexity', reset($rejected)['errors']);
    }

    public function test_the_number_of_requests_per_call_cannot_be_used_to_dodge_the_rate_limit(): void
    {
        $requests = [];
        foreach (range(1, 26) as $i) {
            $requests["r{$i}"] = ['resource' => 'locations'];
        }

        $this->postJson('/api/v1/context', ['requests' => $requests])->assertStatus(422);
    }

    public function test_spoofing_forwarded_headers_does_not_reset_the_rate_limit(): void
    {
        config()->set('core-api.rate_limit.per_minute', 2);
        $this->actAsClient();

        $this->withHeaders(['X-Forwarded-For' => '10.0.0.1'])->getJson('/api/v1/customers')->assertOk();
        $this->withHeaders(['X-Forwarded-For' => '10.0.0.2'])->getJson('/api/v1/customers')->assertOk();
        $this->withHeaders(['X-Forwarded-For' => '10.0.0.3'])->getJson('/api/v1/customers')->assertStatus(429);
    }

    // --------------------------------------------------------------------- XSS

    /** @return array<string, array{string}> */
    public static function xssPayloads(): array
    {
        return array_map(fn (string $payload) => [$payload], [
            'script tag' => '<script>alert(1)</script>',
            'attribute breakout' => '"><img src=x onerror=alert(1)>',
            'event handler' => "' onmouseover='alert(1)",
            'entity' => '&lt;b&gt;&amp;',
            'javascript url' => 'javascript:alert(document.cookie)',
            'svg' => '<svg/onload=alert(1)>',
        ]);
    }

    #[DataProvider('xssPayloads')]
    public function test_stored_markup_is_returned_as_inert_json(string $payload): void
    {
        $created = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => $payload, 'last_name' => 'Xss', 'notes' => $payload])->assertCreated();
        $id = $created->json('results.customers.record.id');

        $responses = [
            $created,
            $this->getJson("/api/v1/customers/{$id}"),
            $this->getJson('/api/v1/customers?last_name=Xss'),
            $this->postJson('/api/v1/context', ['requests' => ['customers' => ['last_name' => 'Xss']]]),
        ];

        foreach ($responses as $response) {
            $body = $response->getContent();

            $this->assertStringNotContainsString('<', $body, 'angle brackets must be escaped');
            $this->assertStringNotContainsString('>', $body);
            $this->assertStringNotContainsString("'", $body);
            $this->assertStringNotContainsString('"onerror', $body);
            $response->assertHeader('Content-Type', 'application/json')->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        $this->getJson("/api/v1/customers/{$id}?responseMode=dataOnlySlim")->assertJsonPath('results.customers.record.first_name', $payload);
    }

    #[DataProvider('xssPayloads')]
    public function test_reflected_input_in_error_responses_is_inert(string $payload): void
    {
        $encoded = rawurlencode($payload);
        $responses = [
            $this->getJson("/api/v1/customers?{$encoded}=1"),
            $this->getJson("/api/v1/customers?columns={$encoded}"),
            $this->getJson("/api/v1/customers?orderBy={$encoded}"),
            $this->getJson("/api/v1/customers?include={$encoded}"),
            $this->getJson("/api/v1/customers?last_name={$encoded}::bogusoperator&responseMode={$encoded}"),
            $this->postJson('/api/v1/customers', [$payload => 'x', 'first_name' => 'A', 'last_name' => 'B']),
            $this->postJson('/api/v1/context', ['requests' => [$payload => []]]),
            $this->postJson('/api/v1/context', ['requests' => ['x' => ['resource' => $payload]]]),
            $this->postJson("/api/v1/customers/1/actions/{$encoded}"),
            $this->getJson("/api/v1/{$encoded}"),
        ];

        foreach ($responses as $index => $response) {
            $this->assertStringNotContainsString('<', $response->getContent(), "response {$index}");
            $this->assertStringNotContainsString('<script', $response->getContent());
        }
    }

    // ----------------------------------------------------- information exposure

    #[DefineEnvironment('useThrowingResolver')]
    public function test_unexpected_failures_do_not_leak_internals(): void
    {
        foreach ([false, true] as $debug) {
            config()->set('app.debug', $debug);
            $response = $this->getJson('/api/v1/customers');

            $response->assertStatus(500)->assertExactJson(['errors' => ['server' => ['An unexpected error occurred.']]]);
            foreach (['SECRET', 'hunter2', 'SQLSTATE', '.php', 'Stack trace', 'vendor/', 'RuntimeException'] as $needle) {
                $this->assertStringNotContainsString($needle, $response->getContent());
            }
        }
    }

    protected function useThrowingResolver($app): void
    {
        $app['config']->set('core-api.permissions.resolver', ThrowingResolver::class);
    }

    public function test_unsafe_mode_is_refused_in_production_without_exposing_data(): void
    {
        $this->makeCustomer(['last_name' => 'Exposed?', 'password' => 'hash-value']);
        $this->useResources(['customers' => ['model' => Customer::class]]);
        config()->set('core-api.unsafeModeOn', true);
        $this->app['env'] = 'production';

        try {
            $response = $this->getJson('/api/v1/customers');
        } finally {
            $this->app['env'] = 'testing';
        }

        $response->assertStatus(500);
        $this->assertStringNotContainsString('Exposed?', $response->getContent());
        $this->assertStringNotContainsString('hash-value', $response->getContent());
        $this->assertStringNotContainsString('unsafe', strtolower($response->getContent()));
    }

    public function test_unsafe_mode_outside_production_still_hides_hidden_attributes(): void
    {
        $this->makeCustomer(['last_name' => 'Dev', 'password' => 'hash-value']);
        $this->useResources(['customers' => ['model' => Customer::class]]);
        config()->set('core-api.unsafeModeOn', true);

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->assertOk();

        $this->assertStringNotContainsString('hash-value', $response->getContent());
        $this->assertSame('Dev', $response->json('results.customers.records.0.last_name'));
    }

    public function test_an_unconfigured_model_without_unsafe_mode_is_a_configuration_error_not_an_exposure(): void
    {
        $this->makeCustomer(['password' => 'hash-value']);
        $this->useResources(['customers' => ['model' => Customer::class]]);

        $response = $this->getJson('/api/v1/customers');

        $response->assertStatus(500);
        $this->assertStringNotContainsString('hash-value', $response->getContent());
    }

    public function test_error_responses_are_json_whatever_the_client_asks_for(): void
    {
        $this->app['auth']->forgetGuards();

        $response = $this->withHeaders(['Accept' => 'text/html', 'Authorization' => 'Bearer nope'])->get('/api/v1/customers');

        $response->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
        $this->assertStringNotContainsString('<html', $response->getContent());
    }

    public function test_credentials_are_never_reflected(): void
    {
        $bad = '99999|'.str_repeat('z', 40);

        $response = $this->useToken($bad)->getJson('/api/v1/customers');

        $response->assertUnauthorized();
        $this->assertStringNotContainsString($bad, $response->getContent());
        $this->assertStringNotContainsString(str_repeat('z', 40), json_encode($response->headers->all()));
    }

    public function test_very_long_credentials_are_rejected_without_errors(): void
    {
        $this->useToken(str_repeat('A', 20000))->getJson('/api/v1/customers')->assertUnauthorized();
        $this->useToken('1|'.str_repeat('A', 20000))->getJson('/api/v1/customers')->assertUnauthorized();
    }

    // ------------------------------------------------------ request forgery

    public function test_the_context_endpoint_also_requires_a_csrf_token_for_cookie_sessions(): void
    {
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x', 'permission_group_id' => $this->createGroup()->id]);
        $this->app['env'] = 'local';

        try {
            $this->actingAs($user)->withHeaders(['Origin' => 'http://localhost'])
                ->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']]]])
                ->assertStatus(419);
            $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost/page'])->postJson('/api/v1/customers/bulk', ['data' => [['first_name' => 'A', 'last_name' => 'B']]])->assertStatus(419);
            $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost/page'])->patchJson('/api/v1/customers/bulk', ['data' => []])->assertStatus(419);
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_method_override_parameters_cannot_escalate_a_read_only_client(): void
    {
        $this->actAsClient(['resources' => ['*' => ['actions' => ['read']]]]);
        $customer = $this->makeCustomer();

        $this->post("/api/v1/customers/{$customer->id}", ['_method' => 'DELETE'], ['Accept' => 'application/json'])->assertStatus(403);
        $this->call('POST', "/api/v1/customers/{$customer->id}", [], [], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE', 'HTTP_ACCEPT' => 'application/json']);

        $this->assertNotNull(Customer::query()->find($customer->id));
    }
}
