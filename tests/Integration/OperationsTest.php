<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use CoreIntegration\LaravelApi\Models\AuditLog;
use CoreIntegration\LaravelApi\Models\IdempotencyKey;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Support\ExplodingAuditLogger;
use CoreIntegration\LaravelApi\Tests\Fixtures\Support\MemoryAuditLogger;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class OperationsTest extends TestCase
{
    // ------------------------------------------------------------ rate limits

    public function test_the_configured_rate_limit_is_enforced_with_headers(): void
    {
        config()->set('core-api.rate_limit.per_minute', 3);
        $this->actAsClient();

        foreach ([2, 1, 0] as $remaining) {
            $this->getJson('/api/v1/customers')->assertOk()->assertHeader('X-RateLimit-Limit', '3')->assertHeader('X-RateLimit-Remaining', (string) $remaining);
        }

        $blocked = $this->getJson('/api/v1/customers');
        $blocked->assertStatus(429)
            ->assertExactJson(['errors' => ['rateLimit' => ['The API rate limit has been exceeded.']]])
            ->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $blocked->headers->get('Retry-After'));
    }

    public function test_rate_limit_information_is_part_of_the_response_body(): void
    {
        config()->set('core-api.rate_limit.per_minute', 10);
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertJsonPath('info.rateLimit.limit', 10)->assertJsonPath('info.rateLimit.remaining', 9);
        $this->postJson('/api/v1/context', ['requests' => ['customers' => []]])->assertJsonPath('info.rateLimit.remaining', 8);
    }

    public function test_groups_and_tokens_can_only_lower_the_rate_limit(): void
    {
        config()->set('core-api.rate_limit.per_minute', 10);

        $this->actAsClient(['rateLimit' => ['perMinute' => 2]]);
        $this->getJson('/api/v1/customers')->assertHeader('X-RateLimit-Limit', '2');
        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/customers')->assertStatus(429);

        $this->actAsClient(['rateLimit' => ['perMinute' => 500]]);
        $this->getJson('/api/v1/customers')->assertHeader('X-RateLimit-Limit', '10');

        $this->actAsClient(['rateLimit' => ['perMinute' => 5]], ['rateLimit' => ['perMinute' => 1]]);
        $this->getJson('/api/v1/customers')->assertHeader('X-RateLimit-Limit', '1');
        $this->getJson('/api/v1/customers')->assertStatus(429);
    }

    public function test_each_token_has_its_own_rate_limit_window(): void
    {
        config()->set('core-api.rate_limit.per_minute', 1);
        $first = $this->actAsClient();
        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/customers')->assertStatus(429);

        $this->actAsClient();
        $this->getJson('/api/v1/customers')->assertOk();

        $this->useToken($first)->getJson('/api/v1/customers')->assertStatus(429);
    }

    public function test_rate_limits_can_be_disabled(): void
    {
        config()->set('core-api.rate_limit.per_minute', null);
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk()->assertHeaderMissing('X-RateLimit-Limit')->assertJsonMissingPath('info.rateLimit');
    }

    public function test_rate_limited_requests_do_not_reach_the_engine(): void
    {
        config()->set('core-api.rate_limit.per_minute', 1);
        $this->actAsClient();
        $this->getJson('/api/v1/customers')->assertOk();

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertStatus(429);

        $this->assertSame(0, Customer::query()->count());
    }

    // ----------------------------------------------------------------- quotas

    public function test_quotas_are_unlimited_by_default_but_usage_is_reported(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertJsonPath('info.quota', ['limit' => null, 'used' => 1, 'remaining' => null, 'resetAt' => null])->assertHeader('X-Quota-Used', '1');
        $this->getJson('/api/v1/customers')->assertJsonPath('info.quota.used', 2);
    }

    public function test_daily_quotas_are_enforced(): void
    {
        $this->actAsClient(['quota' => ['daily' => 2]]);

        $this->getJson('/api/v1/customers')->assertOk()->assertJsonPath('info.quota.limit', 2)->assertJsonPath('info.quota.remaining', 1)->assertHeader('X-Quota-Limit', '2')->assertHeader('X-Quota-Remaining', '1');
        $this->getJson('/api/v1/customers')->assertOk()->assertJsonPath('info.quota.remaining', 0);

        $blocked = $this->getJson('/api/v1/customers');
        $blocked->assertStatus(429)->assertExactJson(['errors' => ['quota' => ['The API quota has been exceeded.']]]);
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
    }

    public function test_config_level_quotas_apply_to_everyone_and_can_be_lowered(): void
    {
        config()->set('core-api.quota.monthly', 3);

        $this->actAsClient();
        $this->getJson('/api/v1/customers')->assertJsonPath('info.quota.limit', 3);

        $this->actAsClient(['quota' => ['monthly' => 1000]]);
        $this->getJson('/api/v1/customers')->assertJsonPath('info.quota.limit', 3);

        $this->actAsClient(['quota' => ['monthly' => 1]]);
        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/customers')->assertStatus(429);
    }

    public function test_quotas_reset_with_the_period(): void
    {
        $this->actAsClient(['quota' => ['daily' => 1]]);
        $this->travelTo(now()->setTime(12, 0));

        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/customers')->assertStatus(429);

        $this->travel(1)->days();
        $this->getJson('/api/v1/customers')->assertOk();
    }

    // ------------------------------------------------------------ idempotency

    /** @param array<string, mixed> $body */
    private function createWithKey(string $key, array $body = ['first_name' => 'A', 'last_name' => 'B'], string $uri = '/api/v1/customers')
    {
        return $this->withHeaders(['Idempotency-Key' => $key])->postJson($uri, $body);
    }

    public function test_retries_with_the_same_key_replay_the_original_response(): void
    {
        $this->actAsClient();

        $first = $this->createWithKey('create-customer-0001');
        $first->assertCreated();
        $this->assertNull($first->headers->get('Idempotent-Replayed'));

        $second = $this->createWithKey('create-customer-0001');
        $second->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertNotNull($first->json('results.customers.record.id'));
        $this->assertSame($first->json('results.customers.record'), $second->json('results.customers.record'));
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_the_same_key_with_a_different_request_is_rejected(): void
    {
        $this->actAsClient();
        $this->createWithKey('create-customer-0002')->assertCreated();

        $this->createWithKey('create-customer-0002', ['first_name' => 'Different', 'last_name' => 'Body'])
            ->assertStatus(422)->assertJsonPath('errors.idempotency.0', 'This Idempotency-Key was already used with a different request.');
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_the_same_key_on_another_endpoint_is_a_different_request(): void
    {
        $this->actAsClient();
        $this->createWithKey('shared-key-123456')->assertCreated();

        $this->createWithKey('shared-key-123456', ['name' => 'Depot'], '/api/v1/locations')->assertStatus(422);
    }

    public function test_keys_are_scoped_to_the_caller(): void
    {
        $this->actAsClient();
        $this->createWithKey('scoped-key-123456')->assertCreated();

        $this->actAsClient();
        $other = $this->createWithKey('scoped-key-123456');

        $other->assertCreated();
        $this->assertNull($other->headers->get('Idempotent-Replayed'));
        $this->assertSame(2, Customer::query()->count());
    }

    public function test_context_calls_support_idempotency(): void
    {
        $this->actAsClient();
        $body = ['requests' => ['customers' => ['action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']]]];

        $this->withHeaders(['Idempotency-Key' => 'context-key-0001'])->postJson('/api/v1/context', $body)->assertCreated();
        $this->withHeaders(['Idempotency-Key' => 'context-key-0001'])->postJson('/api/v1/context', $body)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(1, Customer::query()->count());
    }

    public function test_failed_responses_are_replayed_too(): void
    {
        $this->actAsClient();

        $this->createWithKey('failing-key-0001', ['first_name' => 'A'])->assertStatus(422);
        $this->createWithKey('failing-key-0001', ['first_name' => 'A'])->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
    }

    public function test_reads_ignore_idempotency_keys(): void
    {
        $this->actAsClient();

        $this->withHeaders(['Idempotency-Key' => 'read-key-00000001'])->getJson('/api/v1/customers')->assertOk();
        $this->assertSame(0, IdempotencyKey::query()->count());
    }

    public function test_invalid_keys_are_rejected(): void
    {
        $this->actAsClient();

        foreach (['short', str_repeat('a', 192), 'has spaces in it', "new\nline-key-12345", 'semi;colon-key-1234'] as $key) {
            $this->createWithKey($key)->assertStatus(400)->assertJsonStructure(['errors' => ['idempotency']]);
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_concurrent_duplicates_are_reported_as_conflicts(): void
    {
        [$client, $token] = $this->createClient();
        $this->useToken($token);
        $body = ['first_name' => 'A', 'last_name' => 'B'];

        IdempotencyKey::query()->create([
            'scope' => 'api_client:'.$client->id,
            'key' => 'inflight-key-0001',
            'state' => IdempotencyKey::STATE_PROCESSING,
            'fingerprint' => hash('sha256', "POST\n/api/v1/customers\n".json_encode($body)),
            'expires_at' => now()->addHour(),
        ]);

        $this->createWithKey('inflight-key-0001', $body)
            ->assertStatus(409)
            ->assertJsonPath('errors.idempotency.0', 'A request with this Idempotency-Key is still being processed.');
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_expired_keys_can_be_reused(): void
    {
        $this->actAsClient();
        $this->createWithKey('expiring-key-0001')->assertCreated();
        IdempotencyKey::query()->update(['expires_at' => now()->subMinute()]);

        $this->createWithKey('expiring-key-0001')->assertCreated();

        $this->assertSame(2, Customer::query()->count());
    }

    // ------------------------------------------------------------------ audit

    public function test_requests_are_audited_without_credentials(): void
    {
        [$client, $token] = $this->createClient();
        $this->useToken($token);

        $created = $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', 'notes' => 'secret-note'])->assertCreated();

        $log = AuditLog::query()->latest('id')->first();
        $this->assertSame($client->id, $log->api_client_id);
        $this->assertNotNull($log->token_id);
        $this->assertSame('test token', $log->token_name);
        $this->assertNotNull($log->permission_group_id);
        $this->assertSame('POST', $log->http_method);
        $this->assertSame('api/v1/customers', $log->path);
        $this->assertSame(201, $log->response_status);
        $this->assertSame('v1', $log->version);
        $this->assertSame(['customers'], $log->resources);
        $this->assertEquals([['resource' => 'customers', 'action' => 'create', 'ids' => [$created->json('results.customers.record.id')], 'success' => true]], $log->operations);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame(119, $log->rate_limit_remaining);
        $this->assertSame(1, $log->quota_used);
        $this->assertNull($log->payload, 'payloads are not logged by default');
        $this->assertGreaterThanOrEqual(0, $log->duration_ms);

        $everything = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString($token, $everything);
        $this->assertStringNotContainsString(explode('|', $token)[1], $everything);
        $this->assertStringNotContainsString('secret-note', $everything);
    }

    public function test_context_calls_audit_every_operation(): void
    {
        $this->actAsClient();

        $this->postJson('/api/v1/context', ['requests' => [
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'products' => [],
        ]])->assertCreated();

        $log = AuditLog::query()->latest('id')->first();
        $this->assertEqualsCanonicalizing(['customers', 'products'], $log->resources);
        $this->assertSame(['create', 'read'], array_column($log->operations, 'action'));
    }

    public function test_failed_requests_are_audited_with_their_status(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/ghosts')->assertNotFound();
        $this->postJson('/api/v1/context', ['requests' => ['a' => ['resource' => 'customers', 'x' => '@a.record.id']]])->assertStatus(422);

        $statuses = AuditLog::query()->orderBy('id')->pluck('response_status')->all();
        $this->assertSame([404, 422], $statuses);
    }

    public function test_unauthenticated_requests_are_not_audited_unless_enabled(): void
    {
        $this->getJson('/api/v1/customers')->assertUnauthorized();
        $this->assertSame(0, AuditLog::query()->count());

        config()->set('core-api.audit.log_unauthenticated', true);
        $this->getJson('/api/v1/customers')->assertUnauthorized();

        $log = AuditLog::query()->first();
        $this->assertSame(401, $log->response_status);
        $this->assertNull($log->api_client_id);
    }

    public function test_payload_logging_is_opt_in_and_redacted(): void
    {
        config()->set('core-api.audit.log_payload', true);
        $this->actAsClient();

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', 'notes' => 'visible'])->assertCreated();
        $this->postJson('/api/v1/context', ['requests' => ['customers' => []], 'api_key' => 'k-123', 'nested' => ['Password' => 'p', 'ok' => 1]])->assertOk();

        $payloads = AuditLog::query()->orderBy('id')->pluck('payload')->all();
        $this->assertSame('visible', $payloads[0]['notes']);
        $this->assertSame('[redacted]', $payloads[1]['api_key']);
        $this->assertEquals(['Password' => '[redacted]', 'ok' => 1], $payloads[1]['nested']);
    }

    public function test_ip_logging_can_be_disabled(): void
    {
        config()->set('core-api.audit.log_ip', false);
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk();

        $this->assertNull(AuditLog::query()->first()->ip_address);
    }

    public function test_auditing_can_be_disabled(): void
    {
        config()->set('core-api.audit.enabled', false);
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk();

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[DefineEnvironment('useMemoryAuditLogger')]
    public function test_the_audit_logger_is_replaceable(): void
    {
        MemoryAuditLogger::$records = [];
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk();

        $this->assertCount(1, MemoryAuditLogger::$records);
        $this->assertSame(200, MemoryAuditLogger::$records[0]->responseStatus);
        $this->assertSame(0, AuditLog::query()->count());
    }

    protected function useMemoryAuditLogger($app): void
    {
        $app['config']->set('core-api.audit.driver', MemoryAuditLogger::class);
    }

    #[DefineEnvironment('useExplodingAuditLogger')]
    public function test_an_audit_failure_never_breaks_the_request(): void
    {
        $this->actAsClient();

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertCreated();

        $this->assertSame(1, Customer::query()->count());
    }

    protected function useExplodingAuditLogger($app): void
    {
        $app['config']->set('core-api.audit.driver', ExplodingAuditLogger::class);
    }

    #[DefineEnvironment('useNullAuditLogger')]
    public function test_the_null_audit_driver_discards_records(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk();

        $this->assertSame(0, AuditLog::query()->count());
    }

    protected function useNullAuditLogger($app): void
    {
        $app['config']->set('core-api.audit.driver', 'null');
    }

    // ------------------------------------------------- versions and routing

    public function test_deprecated_versions_are_announced_in_headers_and_body(): void
    {
        config()->set('core-api.versions.v1', ['deprecated' => true, 'support_ends_at' => '2027-06-01']);
        $this->actAsClient();

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnly');

        $response->assertOk()
            ->assertHeader('Deprecation', 'true')
            ->assertHeader('Sunset', 'Tue, 01 Jun 2027 00:00:00 GMT')
            ->assertJsonPath('info.api', ['version' => 'v1', 'deprecated' => true, 'supportEndsAt' => '2027-06-01']);

        $this->getJson('/api/v1/customers')->assertHeader('Deprecation', 'true');
    }

    public function test_supported_versions_have_no_deprecation_headers(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertHeaderMissing('Deprecation')->assertHeaderMissing('Sunset')->assertJsonPath('info.api.deprecated', false);
    }

    #[DefineEnvironment('addSecondVersion')]
    public function test_every_configured_version_gets_routes(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/customers?responseMode=dataOnly')->assertOk()->assertJsonPath('info.api.version', 'v1')->assertHeaderMissing('Deprecation');
        $this->getJson('/api/v2/customers?responseMode=dataOnly')->assertOk()->assertJsonPath('info.api.version', 'v2')->assertHeader('Deprecation', 'true');
        $this->postJson('/api/v2/context', ['requests' => ['customers' => []]])->assertOk()->assertJsonPath('info.api.version', 'v2');
        $this->getJson('/api/v3/customers')->assertNotFound();
    }

    protected function addSecondVersion($app): void
    {
        $app['config']->set('core-api.versions', ['v1' => ['deprecated' => false], 'v2' => ['deprecated' => true, 'support_ends_at' => null]]);
    }

    #[DefineEnvironment('useCustomPrefix')]
    public function test_the_route_prefix_and_context_path_are_configurable(): void
    {
        $this->actAsClient();

        $this->getJson('/integration/v1/customers')->assertOk();
        $this->postJson('/integration/v1/graph', ['requests' => ['customers' => []]])->assertOk();
        $this->getJson('/api/v1/customers')->assertNotFound();
    }

    protected function useCustomPrefix($app): void
    {
        $app['config']->set('core-api.routes.prefix', 'integration');
        $app['config']->set('core-api.routes.context_path', 'graph');
    }

    #[DefineEnvironment('disableRoutes')]
    public function test_routes_can_be_disabled_entirely(): void
    {
        $this->getJson('/api/v1/customers')->assertNotFound();
        $this->postJson('/api/v1/context', [])->assertNotFound();
    }

    protected function disableRoutes($app): void
    {
        $app['config']->set('core-api.routes.enabled', false);
    }
}
