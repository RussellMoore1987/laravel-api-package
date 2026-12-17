<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\ApiTokenSetting;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\TestUser;
use CoreIntegration\LaravelApi\Tests\Fixtures\Support\OrdersOnlyResolver;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Laravel\Sanctum\PersonalAccessToken;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class AuthenticationTest extends TestCase
{
    // --------------------------------------------------------- authentication

    public function test_requests_without_credentials_are_rejected(): void
    {
        $this->getJson('/api/v1/customers')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertExactJson(['errors' => ['authentication' => ['Authentication is required.']]]);

        $this->postJson('/api/v1/context', ['requests' => ['customers' => []]])->assertUnauthorized();
        $this->postJson('/api/v1/customers', ['first_name' => 'A'])->assertUnauthorized();
        $this->deleteJson('/api/v1/customers/1')->assertUnauthorized();
    }

    public function test_invalid_tokens_are_rejected(): void
    {
        foreach (['not-a-token', '1|'.str_repeat('a', 40), '999999|'.str_repeat('b', 40), '', 'Bearer'] as $token) {
            $this->withToken($token)->getJson('/api/v1/customers')->assertUnauthorized();
            $this->app['auth']->forgetGuards();
        }

        $this->withHeaders(['Authorization' => 'Basic dXNlcjpwYXNz'])->getJson('/api/v1/customers')->assertUnauthorized();
    }

    public function test_a_valid_token_authenticates(): void
    {
        $this->actAsClient();

        $this->getJson('/api/v1/customers')->assertOk();
    }

    public function test_the_plain_token_is_never_stored(): void
    {
        $token = $this->actAsClient();

        $this->assertSame(0, PersonalAccessToken::query()->where('token', $token)->count());
        $this->assertSame(0, PersonalAccessToken::query()->where('token', explode('|', $token)[1])->count());
    }

    public function test_expired_tokens_are_rejected(): void
    {
        [$client] = $this->createClient();
        $issued = $this->app->make(ApiTokenManager::class)->issue($client, 'short', now()->addMinute());

        $this->useToken($issued->plainText)->getJson('/api/v1/customers')->assertOk();

        $issued->token->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->useToken($issued->plainText)->getJson('/api/v1/customers')->assertUnauthorized();
    }

    public function test_revoked_tokens_are_rejected_even_without_an_expiry(): void
    {
        [$client] = $this->createClient();
        $issued = $this->app->make(ApiTokenManager::class)->issue($client, 'revokable');
        $this->useToken($issued->plainText)->getJson('/api/v1/customers')->assertOk();

        ApiTokenSetting::query()->where('token_id', $issued->token->getKey())->update(['revoked_at' => now()]);

        $this->useToken($issued->plainText)->getJson('/api/v1/customers')
            ->assertUnauthorized()->assertJsonPath('errors.authentication.0', 'The token has been revoked.');
    }

    public function test_token_rotation_keeps_both_tokens_valid_only_during_the_overlap(): void
    {
        [$client] = $this->createClient();
        $manager = $this->app->make(ApiTokenManager::class);
        $old = $manager->issue($client, 'integration');

        $new = $manager->rotate($old->token, null, 30);

        $this->useToken($old->plainText)->getJson('/api/v1/customers')->assertOk();
        $this->useToken($new->plainText)->getJson('/api/v1/customers')->assertOk();

        $this->travel(31)->minutes();

        $this->useToken($old->plainText)->getJson('/api/v1/customers')->assertUnauthorized();
        $this->useToken($new->plainText)->getJson('/api/v1/customers')->assertOk();
    }

    public function test_revoking_through_the_manager_blocks_the_token_immediately(): void
    {
        [$client] = $this->createClient();
        $issued = $this->app->make(ApiTokenManager::class)->issue($client, 'integration');

        $this->app->make(ApiTokenManager::class)->revoke($issued->token);

        $this->useToken($issued->plainText)->getJson('/api/v1/customers')->assertUnauthorized();
    }

    public function test_disabled_clients_and_clients_without_a_group_are_forbidden(): void
    {
        [$client, $token] = $this->createClient();
        $client->update(['is_active' => false]);
        $this->useToken($token)->getJson('/api/v1/customers')->assertForbidden()->assertJsonPath('errors.authorization.0', 'This API client is disabled.');

        $orphan = ApiClient::query()->create(['name' => 'Orphan']);
        $issued = $this->app->make(ApiTokenManager::class)->issue($orphan, 'x');
        $this->useToken($issued->plainText)->getJson('/api/v1/customers')->assertForbidden();
    }

    // ------------------------------------------------------- first-party users

    public function test_session_users_with_a_permission_group_can_use_the_api(): void
    {
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x', 'permission_group_id' => $this->createGroup()->id]);
        $this->makeCustomer(['first_name' => 'Ada']);

        $this->actingAs($user)->getJson('/api/v1/customers?responseMode=dataOnlySlim')
            ->assertOk()->assertJsonPath('results.customers.records.0.first_name', 'Ada');
    }

    public function test_session_users_without_a_group_are_forbidden(): void
    {
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x']);

        $this->actingAs($user)->getJson('/api/v1/customers')->assertForbidden()->assertJsonStructure(['errors' => ['authorization']]);
    }

    public function test_state_changing_requests_from_first_party_origins_require_a_csrf_token(): void
    {
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x', 'permission_group_id' => $this->createGroup()->id]);
        $this->app['env'] = 'local';

        try {
            $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost'])
                ->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])
                ->assertStatus(419)->assertJsonPath('errors.csrf.0', 'The CSRF token is missing or invalid.');

            $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost'])
                ->deleteJson('/api/v1/customers/1')->assertStatus(419);

            $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost'])->getJson('/api/v1/customers')->assertOk();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_bearer_tokens_from_other_origins_need_no_csrf_token(): void
    {
        $this->actAsClient();
        $this->app['env'] = 'local';

        try {
            $this->withHeaders(['Origin' => 'https://partner.example'])
                ->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertCreated();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    // ------------------------------------------------------------ authorization

    public function test_groups_limit_resources_and_actions(): void
    {
        $this->actAsClient(['resources' => ['customers' => ['actions' => ['read']]]]);
        $customer = $this->makeCustomer();

        $this->getJson('/api/v1/customers')->assertOk();
        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertForbidden();
        $this->patchJson("/api/v1/customers/{$customer->id}", ['first_name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->getJson('/api/v1/orders')->assertForbidden()->assertJsonPath('errors.authorization.0', "You do not have permission to access the resource 'orders'.");
        $this->postJson('/api/v1/context', ['requests' => ['orders' => []]])->assertForbidden();

        $this->assertSame('John', $customer->fresh()->first_name);
        $this->assertNotNull(Customer::query()->find($customer->id));
    }

    public function test_group_rules_hide_fields_in_every_response_shape(): void
    {
        $this->actAsClient(['resources' => ['customers' => ['readable' => ['id', 'first_name'], 'writable' => ['first_name']]]]);
        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])
            ->assertStatus(422)->assertJsonPath('errors.last_name.0', 'This field is not writable.');

        $this->actAsClient(['resources' => ['customers' => ['readable' => ['id', 'first_name'], 'writable' => ['first_name', 'last_name']]]]);
        $created = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => 'A', 'last_name' => 'B']);

        $created->assertCreated();
        $this->assertSame(['id', 'first_name'], array_keys($created->json('results.customers.record')));
        $this->assertDatabaseHas('customers', ['last_name' => 'B']);
    }

    public function test_tokens_can_only_narrow_their_groups_permissions(): void
    {
        $this->actAsClient(
            ['resources' => ['customers' => ['actions' => ['read', 'create']], 'orders' => []]],
            ['resources' => ['customers' => ['actions' => ['read', 'delete']]]],
        );
        $customer = $this->makeCustomer();

        $this->getJson('/api/v1/customers')->assertOk();
        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertForbidden();
        $this->deleteJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->getJson('/api/v1/orders')->assertForbidden();
    }

    public function test_automatic_constraints_scope_every_operation(): void
    {
        [$rep, $token] = $this->createClient(['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]]);
        $mine = $this->makeCustomer(['assigned_user_id' => $rep->id, 'last_name' => 'Mine']);
        $theirs = $this->makeCustomer(['assigned_user_id' => $rep->id + 100, 'last_name' => 'Theirs']);
        $this->useToken($token);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->assertJsonCount(1, 'results.customers.records')->assertJsonPath('results.customers.records.0.last_name', 'Mine');
        $this->getJson("/api/v1/customers/{$theirs->id}")->assertNotFound();
        $this->getJson("/api/v1/customers/{$mine->id}")->assertOk();
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&assigned_user_id='.($rep->id + 100))->assertJsonCount(0, 'results.customers.records');
        $this->patchJson("/api/v1/customers/{$theirs->id}", ['notes' => 'x'])->assertNotFound();
        $this->deleteJson("/api/v1/customers/{$theirs->id}")->assertNotFound();

        $created = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => 'N', 'last_name' => 'Ew', 'assigned_user_id' => 12345]);
        $created->assertCreated()->assertJsonPath('results.customers.record.assigned_user_id', $rep->id);
    }

    public function test_clients_with_different_groups_see_different_data(): void
    {
        $this->makeCustomer(['last_name' => 'Visible']);
        [, $narrow] = $this->createClient(['resources' => ['customers' => ['readable' => ['id', 'last_name']]]]);
        [, $wide] = $this->createClient();

        $this->useToken($narrow);
        $narrowKeys = array_keys($this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->json('results.customers.records.0'));
        $this->useToken($wide);
        $wideKeys = array_keys($this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->json('results.customers.records.0'));

        $this->assertSame(['id', 'last_name'], $narrowKeys);
        $this->assertGreaterThan(5, count($wideKeys));
    }

    #[DefineEnvironment('useCustomResolver')]
    public function test_the_permission_resolver_is_replaceable(): void
    {
        $this->actAsClient();
        $this->makeCustomer();

        $this->getJson('/api/v1/orders')->assertOk();
        $this->getJson('/api/v1/customers')->assertForbidden();
        $this->postJson('/api/v1/orders', ['customer_id' => 1])->assertForbidden();
    }

    protected function useCustomResolver($app): void
    {
        $app['config']->set('core-api.permissions.resolver', OrdersOnlyResolver::class);
    }

    public function test_personal_tokens_of_regular_users_use_their_group(): void
    {
        $group = $this->createGroup(['resources' => ['customers' => ['actions' => ['read']]]]);
        $user = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x', 'permission_group_id' => $group->id]);
        $plain = $user->createToken('personal')->plainTextToken;

        $this->useToken($plain)->getJson('/api/v1/customers')->assertOk();
        $this->useToken($plain)->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertForbidden();
    }
}
