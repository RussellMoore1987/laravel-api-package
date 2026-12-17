<?php

namespace Tests\E2E;

use App\Models\Customer;
use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\AuditLog;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Exercises the package exactly as an external integration would: real HTTP requests against the dev app
 * (served by the "app" container), which consumes the package as an ordinary Composer dependency.
 */
class PackageE2ETest extends TestCase
{
    private string $base;

    private string $token;

    private PermissionGroup $group;

    private ApiClient $client;

    /** @var list<int> */
    private array $createdCustomerIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = rtrim((string) env('E2E_BASE_URL', 'http://app:8000'), '/');

        $this->group = PermissionGroup::query()->create(['name' => 'e2e-'.Str::random(8), 'rules' => []]);
        $this->client = ApiClient::query()->create(['name' => 'e2e-'.Str::random(8), 'permission_group_id' => $this->group->id]);
        $this->token = app(ApiTokenManager::class)->issue($this->client, 'e2e')->plainText;
    }

    protected function tearDown(): void
    {
        Customer::withTrashed()->whereIn('id', $this->createdCustomerIds)->forceDelete();
        AuditLog::query()->where('api_client_id', $this->client->id)->delete();
        $this->client->tokens()->delete();
        $this->client->delete();
        $this->group->delete();

        parent::tearDown();
    }

    private function api(?string $token = null): PendingRequest
    {
        $request = Http::baseUrl($this->base.'/api/v1')->acceptJson()->timeout(20);

        return ($token ?? $this->token) === '' ? $request : $request->withToken($token ?? $this->token);
    }

    private function remember(Response $response): Response
    {
        if ($id = $response->json('results.customers.record.id')) {
            $this->createdCustomerIds[] = (int) $id;
        }

        return $response;
    }

    public function test_the_dev_app_is_serving_the_package_routes(): void
    {
        $this->assertTrue(Http::get($this->base.'/up')->successful(), 'the dev app must be running: docker compose up -d app');

        $this->assertSame(401, $this->api('')->get('customers')->status());
        $this->assertSame(200, $this->api()->get('customers')->status());
    }

    public function test_the_seeded_data_is_listed_with_self_describing_metadata(): void
    {
        $response = $this->api()->get('customers', ['responseMode' => 'fullInfo', 'orderBy' => 'last_name']);

        $this->assertTrue($response->successful());
        $this->assertGreaterThanOrEqual(3, $response->json('results.customers.info.pagination.totalItems'));
        $this->assertArrayHasKey('form', $response->json('results.customers.info'));
        $this->assertArrayNotHasKey('password', $response->json('results.customers.records.0'));
        $this->assertSame('v1', $response->json('info.api.version'));
        $this->assertNotNull($response->header('X-RateLimit-Limit'));
    }

    public function test_a_customer_can_be_created_updated_listed_and_deleted_over_rest(): void
    {
        $email = 'e2e-'.Str::random(8).'@example.com';

        $created = $this->remember($this->api()->post('customers', ['first_name' => 'End', 'last_name' => 'ToEnd', 'email' => $email]));
        $this->assertSame(201, $created->status());
        $id = $created->json('results.customers.record.id');

        $this->assertSame(200, $this->api()->patch("customers/{$id}", ['last_name' => 'Updated'])->status());
        $found = $this->api()->get('customers', ['email' => $email, 'responseMode' => 'dataOnlySlim', 'methodCalls' => 'fullName']);
        $this->assertSame('End Updated', $found->json('results.customers.records.0.fullName'));

        $this->assertSame(422, $this->api()->post('customers', ['first_name' => 'Missing'])->status());
        $this->assertSame(204, $this->api()->delete("customers/{$id}")->status());
        $this->assertSame(404, $this->api()->get("customers/{$id}")->status());
    }

    public function test_the_context_endpoint_chains_requests_atomically(): void
    {
        $response = $this->api()->post('context', [
            'atomic' => true,
            'responseMode' => 'dataOnlySlim',
            'requests' => [
                'customers' => ['action' => 'create', 'data' => ['first_name' => 'Ctx', 'last_name' => 'Chain']],
                'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customers.record.id', 'status' => 'open', 'total' => 25]],
            ],
        ]);
        $this->remember($response);

        $this->assertSame(201, $response->status(), $response->body());
        $customerId = $response->json('results.customers.record.id');

        $read = $this->api()->post('context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'customers' => ['id' => $customerId, 'include' => 'orders'],
        ]]);

        $this->assertSame($customerId, $read->json('results.customers.record.id'));
        $this->assertCount(1, $read->json('results.customers.record.orders'));

        $failed = $this->api()->post('context', ['atomic' => true, 'responseMode' => 'dataOnlySlim', 'requests' => [
            'customers' => ['action' => 'create', 'data' => ['first_name' => 'Rolled', 'last_name' => 'Back']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customers.record.id', 'status' => 'teleported']],
        ]]);

        $this->assertSame(422, $failed->status());
        $this->assertFalse(Customer::query()->where('last_name', 'Back')->exists());
    }

    public function test_permission_groups_narrow_access_for_real_requests(): void
    {
        $this->group->update(['rules' => ['resources' => ['customers' => ['actions' => ['read']]]]]);

        $this->assertSame(200, $this->api()->get('customers')->status());
        $this->assertSame(403, $this->api()->post('customers', ['first_name' => 'A', 'last_name' => 'B'])->status());
        $this->assertSame(403, $this->api()->get('orders')->status());
    }

    public function test_idempotency_keys_prevent_duplicates(): void
    {
        $key = 'e2e-key-'.Str::random(12);
        $payload = ['first_name' => 'Once', 'last_name' => 'Only'];

        $first = $this->remember($this->api()->withHeaders(['Idempotency-Key' => $key])->post('customers', $payload));
        $second = $this->api()->withHeaders(['Idempotency-Key' => $key])->post('customers', $payload);

        $this->assertSame(201, $first->status());
        $this->assertSame(201, $second->status());
        $this->assertSame('true', $second->header('Idempotent-Replayed'));
        $this->assertSame(1, Customer::query()->where('last_name', 'Only')->count());
    }

    public function test_requests_are_audited(): void
    {
        $response = $this->api()->get('customers');

        $this->assertSame(200, $response->status());
        $log = AuditLog::query()->where('api_client_id', $this->client->id)->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame(200, $log->response_status);
        $this->assertSame('api/v1/customers', $log->path);
    }
}
