<?php

namespace CoreIntegration\LaravelApi\Tests\Feature;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Events\ApiTokenNearingExpiration;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\AuditLog;
use CoreIntegration\LaravelApi\Models\IdempotencyKey;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\PersonalAccessToken;

class ConsoleCommandsTest extends TestCase
{
    public function test_a_client_and_token_created_from_the_console_work_over_http(): void
    {
        $this->artisan('core-api:client:create', ['name' => 'Warehouse', '--group' => 'Warehouse API'])
            ->expectsOutputToContain('Created API client #')
            ->assertSuccessful();

        $client = ApiClient::query()->where('name', 'Warehouse')->firstOrFail();
        $this->assertSame('Warehouse API', $client->permissionGroup->name);
        $client->permissionGroup->update(['rules' => ['resources' => ['locations' => ['actions' => ['read']]]]]);

        $this->artisan('core-api:token:create', ['client' => $client->id, 'name' => 'primary', '--expires' => '+30 days'])
            ->expectsOutputToContain('will not be shown again')
            ->assertSuccessful();

        $token = PersonalAccessToken::query()->where('name', 'primary')->firstOrFail();
        $this->assertTrue($token->expires_at->isFuture());
        $this->assertNotNull($token->tokenable_id);
        $this->assertSame($client->id, (int) $token->tokenable_id);
    }

    public function test_the_token_printed_by_the_console_authenticates(): void
    {
        $client = ApiClient::query()->create(['name' => 'CLI', 'permission_group_id' => $this->createGroup()->id]);

        Artisan::call('core-api:token:create', ['client' => $client->id, 'name' => 'cli']);
        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));
        $printed = end($lines);

        $this->assertMatchesRegularExpression('/^\d+\|[A-Za-z0-9]+$/', $printed);
        $this->useToken($printed)->getJson('/api/v1/locations')->assertOk();
    }

    public function test_token_creation_validates_its_input(): void
    {
        $this->artisan('core-api:token:create', ['client' => 999999, 'name' => 'x'])->expectsOutputToContain('API client not found.')->assertFailed();

        $client = ApiClient::query()->create(['name' => 'CLI']);
        $this->artisan('core-api:token:create', ['client' => $client->id, 'name' => 'x', '--expires' => 'not a date at all'])->expectsOutputToContain('Invalid --expires value.')->assertFailed();
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_rotating_and_revoking_tokens_from_the_console(): void
    {
        [$client, $plain] = $this->createClient();
        $token = PersonalAccessToken::query()->firstOrFail();

        $this->artisan('core-api:token:rotate', ['token' => $token->id, '--overlap' => 15])->expectsOutputToContain('Replacement token created')->assertSuccessful();
        $this->assertSame(2, PersonalAccessToken::query()->count());
        $this->assertTrue($token->fresh()->expires_at->between(now()->addMinutes(14), now()->addMinutes(16)));

        $this->artisan('core-api:token:revoke', ['token' => $token->id])->expectsOutputToContain('Token revoked.')->assertSuccessful();
        $this->useToken($plain)->getJson('/api/v1/customers')->assertUnauthorized();

        $this->artisan('core-api:token:rotate', ['token' => 999999])->assertFailed();
        $this->artisan('core-api:token:revoke', ['token' => 999999])->assertFailed();
    }

    public function test_expiry_notices_are_dispatched_once(): void
    {
        Event::fake([ApiTokenNearingExpiration::class]);
        [$client] = $this->createClient();
        app(ApiTokenManager::class)->issue($client, 'soon', now()->addDays(5));

        $this->artisan('core-api:tokens:notify-expiring')->expectsOutputToContain('Dispatched 1 expiry notice(s).')->assertSuccessful();
        $this->artisan('core-api:tokens:notify-expiring')->expectsOutputToContain('Dispatched 0 expiry notice(s).')->assertSuccessful();
        $this->artisan('core-api:tokens:notify-expiring', ['--days' => 1])->expectsOutputToContain('Dispatched 0')->assertSuccessful();

        Event::assertDispatchedTimes(ApiTokenNearingExpiration::class, 1);
    }

    public function test_prune_applies_every_retention_policy(): void
    {
        config()->set('core-api.audit.retention_days', 30);
        [$client] = $this->createClient();
        $manager = app(ApiTokenManager::class);
        $manager->issue($client, 'ancient', now()->subYears(3));
        $manager->issue($client, 'active');

        AuditLog::query()->create(['http_method' => 'GET', 'path' => 'old', 'response_status' => 200, 'requested_at' => now()->subDays(40)]);
        AuditLog::query()->create(['http_method' => 'GET', 'path' => 'new', 'response_status' => 200, 'requested_at' => now()->subDays(2)]);
        IdempotencyKey::query()->create(['scope' => 's', 'key' => 'expired-key-1', 'fingerprint' => str_repeat('a', 64), 'state' => 'completed', 'expires_at' => now()->subHour()]);
        IdempotencyKey::query()->create(['scope' => 's', 'key' => 'live-key-0001', 'fingerprint' => str_repeat('a', 64), 'state' => 'completed', 'expires_at' => now()->addHour()]);
        DB::table('core_api_quota_usage')->insert([
            ['actor_key' => 'x', 'period' => 'month', 'period_start' => now()->subMonths(14)->toDateString(), 'used' => 5],
            ['actor_key' => 'x', 'period' => 'month', 'period_start' => now()->startOfMonth()->toDateString(), 'used' => 5],
        ]);

        $this->artisan('core-api:prune')->expectsOutputToContain('Pruned 1 token(s), 1 idempotency key(s), 1 audit log(s), 1 quota counter(s).')->assertSuccessful();

        $this->assertSame(['active'], PersonalAccessToken::query()->pluck('name')->diff(['test token'])->values()->all());
        $this->assertSame(['new'], AuditLog::query()->pluck('path')->all());
        $this->assertSame(['live-key-0001'], IdempotencyKey::query()->pluck('key')->all());
        $this->assertSame(1, DB::table('core_api_quota_usage')->where('actor_key', 'x')->count());
    }

    public function test_audit_logs_are_kept_forever_by_default(): void
    {
        AuditLog::query()->create(['http_method' => 'GET', 'path' => 'ancient', 'response_status' => 200, 'requested_at' => now()->subYears(5)]);

        $this->artisan('core-api:prune')->assertSuccessful();

        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_commands_are_registered(): void
    {
        $commands = array_keys(Artisan::all());

        foreach (['core-api:client:create', 'core-api:token:create', 'core-api:token:rotate', 'core-api:token:revoke', 'core-api:tokens:notify-expiring', 'core-api:prune'] as $name) {
            $this->assertContains($name, $commands);
        }
    }

    public function test_the_group_created_by_the_console_starts_with_no_restrictions_but_no_clients_leak(): void
    {
        $this->artisan('core-api:client:create', ['name' => 'One', '--group' => 'Shared'])->assertSuccessful();
        $this->artisan('core-api:client:create', ['name' => 'Two', '--group' => 'Shared'])->assertSuccessful();

        $this->assertSame(1, PermissionGroup::query()->where('name', 'Shared')->count());
        $this->assertSame(2, PermissionGroup::query()->where('name', 'Shared')->first()->clients()->count());
    }
}
