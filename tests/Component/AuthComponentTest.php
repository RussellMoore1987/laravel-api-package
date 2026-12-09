<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use Carbon\Carbon;
use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Auth\DatabasePermissionResolver;
use CoreIntegration\LaravelApi\Auth\QuotaManager;
use CoreIntegration\LaravelApi\Events\ApiTokenNearingExpiration;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Exceptions\TooManyRequestsException;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\ApiTokenSetting;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use CoreIntegration\LaravelApi\Resources\ResourceRegistry;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\TestUser;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthComponentTest extends TestCase
{
    private function manager(): ApiTokenManager
    {
        return $this->app->make(ApiTokenManager::class);
    }

    private function client(array $rules = []): ApiClient
    {
        return $this->createClient($rules)[0];
    }

    // --------------------------------------------------------- token manager

    public function test_tokens_are_issued_once_and_stored_hashed(): void
    {
        $client = ApiClient::query()->create(['name' => 'Integration', 'permission_group_id' => $this->createGroup()->id]);

        $issued = $this->manager()->issue($client, 'warehouse');

        $this->assertMatchesRegularExpression('/^\d+\|[A-Za-z0-9]{40,}$/', $issued->plainText);
        $plain = explode('|', $issued->plainText)[1];
        $stored = PersonalAccessToken::query()->findOrFail($issued->token->getKey());
        $this->assertNotSame($plain, $stored->token);
        $this->assertSame(hash('sha256', $plain), $stored->token);
        $this->assertSame('warehouse', $stored->name);
        $this->assertSame(0, PersonalAccessToken::query()->where('token', $issued->plainText)->count());
        $this->assertNull(ApiTokenSetting::query()->where('token_id', $stored->id)->first()->restrictions);
    }

    public function test_tokens_can_carry_restrictions_and_an_expiry(): void
    {
        $client = $this->client();
        $expires = now()->addDays(30)->startOfSecond();

        $issued = $this->manager()->issue($client, 'limited', $expires, ['resources' => ['customers' => ['actions' => ['read']]]]);

        $this->assertTrue($issued->token->expires_at->equalTo($expires));
        $this->assertSame(['read'], ApiTokenSetting::query()->where('token_id', $issued->token->getKey())->first()->restrictions['resources']['customers']['actions']);
    }

    public function test_rotation_creates_a_replacement_and_shortens_the_old_token(): void
    {
        $client = $this->client();
        $old = $this->manager()->issue($client, 'integration', null, ['rateLimit' => ['perMinute' => 5]]);

        $new = $this->manager()->rotate($old->token, null, 30);

        $this->assertNotSame($old->plainText, $new->plainText);
        $this->assertSame('integration', $new->token->name);

        $newSetting = ApiTokenSetting::query()->where('token_id', $new->token->getKey())->first();
        $this->assertSame(['rateLimit' => ['perMinute' => 5]], $newSetting->restrictions);
        $this->assertSame($old->token->getKey(), (int) $newSetting->rotated_from_token_id);

        $oldFresh = PersonalAccessToken::query()->findOrFail($old->token->getKey());
        $this->assertTrue($oldFresh->expires_at->between(now()->addMinutes(29), now()->addMinutes(31)));
        $this->assertNull($new->token->expires_at);
    }

    public function test_rotation_never_extends_a_token_that_expires_sooner(): void
    {
        $client = $this->client();
        $soon = now()->addMinutes(5)->startOfSecond();
        $old = $this->manager()->issue($client, 'integration', $soon);

        $this->manager()->rotate($old->token, null, 60);

        $this->assertTrue(PersonalAccessToken::query()->findOrFail($old->token->getKey())->expires_at->equalTo($soon));
    }

    public function test_only_api_client_tokens_can_be_rotated(): void
    {
        $user = TestUser::query()->create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'x']);
        $token = $user->createToken('personal')->accessToken;

        $this->expectException(InvalidArgumentException::class);

        $this->manager()->rotate($token);
    }

    public function test_revocation_expires_the_token_and_records_the_time(): void
    {
        $issued = $this->manager()->issue($this->client(), 'integration');

        $this->manager()->revoke($issued->token);

        $setting = ApiTokenSetting::query()->where('token_id', $issued->token->getKey())->first();
        $this->assertNotNull($setting->revoked_at);
        $this->assertFalse($issued->token->fresh()->expires_at->isFuture());
    }

    public function test_revoking_a_token_without_settings_creates_them(): void
    {
        $token = $this->client()->createToken('manual')->accessToken;

        $this->manager()->revoke($token);

        $this->assertNotNull(ApiTokenSetting::query()->where('token_id', $token->getKey())->first()->revoked_at);
    }

    public function test_expiring_tokens_are_announced_once(): void
    {
        Event::fake([ApiTokenNearingExpiration::class]);
        $client = $this->client();
        $soon = $this->manager()->issue($client, 'soon', now()->addDays(3));
        $this->manager()->issue($client, 'later', now()->addDays(60));
        $this->manager()->issue($client, 'never');
        $revoked = $this->manager()->issue($client, 'revoked', now()->addDays(2));
        $this->manager()->revoke($revoked->token);

        $first = $this->manager()->notifyExpiring(14);
        $second = $this->manager()->notifyExpiring(14);

        $this->assertSame([$soon->token->getKey()], $first->pluck('id')->all());
        $this->assertCount(0, $second);
        Event::assertDispatchedTimes(ApiTokenNearingExpiration::class, 1);
    }

    public function test_pruning_deletes_only_tokens_that_expired_long_ago(): void
    {
        $client = $this->client();
        $old = $this->manager()->issue($client, 'old', now()->subYears(3));
        $recent = $this->manager()->issue($client, 'recent', now()->subMonths(2));
        $active = $this->manager()->issue($client, 'active');
        $revokedLongAgo = $this->manager()->issue($client, 'revoked');
        $this->manager()->revoke($revokedLongAgo->token);
        $revokedLongAgo->token->forceFill(['expires_at' => now()->subYears(5)])->save();

        $deleted = $this->manager()->prune(2);

        $this->assertSame(2, $deleted);
        $this->assertNull(PersonalAccessToken::query()->find($old->token->getKey()));
        $this->assertNull(ApiTokenSetting::query()->where('token_id', $old->token->getKey())->first());
        $this->assertNotNull(PersonalAccessToken::query()->find($recent->token->getKey()));
        $this->assertNotNull(PersonalAccessToken::query()->find($active->token->getKey()), 'tokens without expiry are never pruned');
        $this->assertNull(PersonalAccessToken::query()->find($revokedLongAgo->token->getKey()));
    }

    public function test_pruning_with_nothing_to_do(): void
    {
        $this->assertSame(0, $this->manager()->prune(2));
    }

    // --------------------------------------------------------------- resolver

    private function resolver(): DatabasePermissionResolver
    {
        return $this->app->make(DatabasePermissionResolver::class);
    }

    public function test_the_resolver_builds_permissions_for_api_clients(): void
    {
        $group = $this->createGroup(['resources' => ['customers' => ['actions' => ['read']]]]);
        $client = ApiClient::query()->create(['name' => 'Rep Tool', 'permission_group_id' => $group->id, 'metadata' => ['region' => 'west']]);

        $permissions = $this->resolver()->resolve($client, null);

        $this->assertSame('api_client', $permissions->actor->type);
        $this->assertSame($client->id, $permissions->actor->id);
        $this->assertSame('west', $permissions->actor->value('region'));
        $this->assertSame($group->id, $permissions->permissionGroupId);
        $this->assertNull($permissions->for($this->app->make(ResourceRegistry::class)->get('orders')));
    }

    public function test_the_resolver_layers_token_restrictions_on_top_of_the_group(): void
    {
        $client = $this->client(['resources' => ['customers' => ['actions' => ['read', 'update']]]]);
        $issued = $this->manager()->issue($client, 'narrow', null, ['resources' => ['customers' => ['actions' => ['read']]]]);
        $definition = $this->app->make(ResourceRegistry::class)->get('customers');

        $withToken = $this->resolver()->resolve($client, $issued->token)->for($definition);
        $withoutToken = $this->resolver()->resolve($client, null)->for($definition);

        $this->assertCount(1, $withToken->actions);
        $this->assertCount(2, $withoutToken->actions);
    }

    public function test_disabled_clients_and_clients_without_groups_are_forbidden(): void
    {
        $disabled = $this->client();
        $disabled->update(['is_active' => false]);

        $noGroup = ApiClient::query()->create(['name' => 'Orphan']);

        foreach ([$disabled, $noGroup] as $client) {
            try {
                $this->resolver()->resolve($client, null);
                $this->fail('Expected ForbiddenException');
            } catch (ForbiddenException $e) {
                $this->assertArrayHasKey('authorization', $e->errors());
            }
        }
    }

    public function test_users_need_a_permission_group_and_must_opt_in(): void
    {
        $group = $this->createGroup();
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x', 'permission_group_id' => $group->id]);

        $permissions = $this->resolver()->resolve($user, null);
        $this->assertSame('user', $permissions->actor->type);
        $this->assertSame('Bob', $permissions->actor->value('name'));
        $this->assertNull($permissions->actor->value('password'), 'credentials are never made available to constraints');

        $this->expectException(ForbiddenException::class);
        $this->resolver()->resolve(new class extends User {}, null);
    }

    public function test_users_without_a_group_are_forbidden(): void
    {
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x']);

        $this->expectException(ForbiddenException::class);

        $this->resolver()->resolve($user, null);
    }

    // ------------------------------------------------------------------ quota

    private function quota(): QuotaManager
    {
        return $this->app->make(QuotaManager::class);
    }

    public function test_unlimited_quotas_still_count_usage(): void
    {
        $first = $this->quota()->consume('token:1', null, null);
        $second = $this->quota()->consume('token:1', null, null);

        $this->assertNull($second->limit);
        $this->assertSame([1, 2], [$first->used, $second->used]);
        $this->assertNull($second->remaining());
    }

    public function test_limited_quotas_are_enforced(): void
    {
        $this->quota()->consume('token:1', 2, null);
        $status = $this->quota()->consume('token:1', 2, null);

        $this->assertSame([2, 2, 0], [$status->limit, $status->used, $status->remaining()]);

        try {
            $this->quota()->consume('token:1', 2, null);
            $this->fail('Expected quota exhaustion');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->status());
            $this->assertArrayHasKey('quota', $e->errors());
            $this->assertGreaterThan(0, (int) $e->headers()['Retry-After']);
        }
    }

    public function test_the_tightest_period_is_reported(): void
    {
        $status = $this->quota()->consume('token:1', 1000, 1500);

        $this->assertSame(1000, $status->limit);

        $monthly = $this->quota()->consume('token:2', 1000, 3);
        $this->assertSame(3, $monthly->limit);
    }

    public function test_monthly_limits_apply_across_days(): void
    {
        Carbon::setTestNow('2026-10-05 12:00:00');
        $this->quota()->consume('token:1', null, 2);
        Carbon::setTestNow('2026-10-20 12:00:00');
        $this->quota()->consume('token:1', null, 2);

        $this->expectException(TooManyRequestsException::class);
        Carbon::setTestNow('2026-10-25 12:00:00');
        try {
            $this->quota()->consume('token:1', null, 2);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_quotas_reset_with_the_period(): void
    {
        Carbon::setTestNow('2026-10-05 23:59:00');
        $this->quota()->consume('token:1', 1, null);

        Carbon::setTestNow('2026-10-06 00:01:00');
        $status = $this->quota()->consume('token:1', 1, null);
        Carbon::setTestNow();

        $this->assertSame(1, $status->used);
        $this->assertSame('2026-10-07T00:00:00Z', $status->resetAt->toIso8601ZuluString());
    }

    public function test_quotas_are_tracked_per_key(): void
    {
        $this->quota()->consume('token:1', 1, null);

        $this->assertSame(1, $this->quota()->consume('token:2', 1, null)->used);
    }

    public function test_models_are_plain_eloquent_models(): void
    {
        $this->assertInstanceOf(Model::class, new PermissionGroup);
        $this->assertSame(0, Customer::query()->count());
    }
}
