<?php

namespace CoreIntegration\LaravelApi\Tests\Security;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AccessControlTest extends TestCase
{
    private const HASH = '$2y$12$secretpasswordhashvalue';

    // --------------------------------------------------- authentication matrix

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function protectedEndpoints(): array
    {
        return [
            'list' => ['GET', '/api/v1/customers', []],
            'show' => ['GET', '/api/v1/customers/1', []],
            'create' => ['POST', '/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B']],
            'patch' => ['PATCH', '/api/v1/customers/1', ['notes' => 'x']],
            'put' => ['PUT', '/api/v1/customers/1', ['first_name' => 'A', 'last_name' => 'B']],
            'delete' => ['DELETE', '/api/v1/customers/1', []],
            'restore' => ['POST', '/api/v1/customers/1/restore', []],
            'record action' => ['POST', '/api/v1/customers/1/actions/archive', []],
            'collection action' => ['POST', '/api/v1/customers/actions/mergeDuplicates', []],
            'bulk create' => ['POST', '/api/v1/customers/bulk', ['data' => [['first_name' => 'A', 'last_name' => 'B']]]],
            'bulk update' => ['PATCH', '/api/v1/customers/bulk', ['data' => []]],
            'bulk delete' => ['DELETE', '/api/v1/customers/bulk', ['ids' => [1]]],
            'context' => ['POST', '/api/v1/context', ['requests' => ['customers' => []]]],
            'unknown resource' => ['GET', '/api/v1/ghosts', []],
            'metadata' => ['GET', '/api/v1/customers?responseMode=columnData', []],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('protectedEndpoints')]
    public function test_every_endpoint_requires_authentication_and_reveals_nothing(string $method, string $uri, array $body): void
    {
        $this->makeCustomer();

        $response = $this->json($method, $uri, $body);

        $response->assertUnauthorized()->assertExactJson(['errors' => ['authentication' => ['Authentication is required.']]]);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_credentials_in_the_query_string_or_body_are_ignored(): void
    {
        [, $token] = $this->createClient();

        $this->getJson('/api/v1/customers?token='.$token)->assertUnauthorized();
        $this->getJson('/api/v1/customers?access_token='.$token)->assertUnauthorized();
        $this->postJson('/api/v1/context', ['token' => $token, 'requests' => ['customers' => []]])->assertUnauthorized();
        $this->withHeaders(['X-Api-Key' => $token])->getJson('/api/v1/customers')->assertUnauthorized();
    }

    public function test_tampered_tokens_are_rejected(): void
    {
        [, $token] = $this->createClient();
        [$id, $secret] = explode('|', $token);

        foreach ([
            $id.'|'.strrev($secret),
            ($id + 1).'|'.$secret,
            $id.'|'.strtoupper($secret),
            $id.'|'.substr($secret, 0, -1),
            $id.'|'.$secret.'x',
            $id.'|',
            '|'.$secret,
        ] as $tampered) {
            $this->useToken($tampered)->getJson('/api/v1/customers')->assertUnauthorized();
        }

        $this->useToken($token)->getJson('/api/v1/customers')->assertOk();
    }

    public function test_deleting_the_client_invalidates_its_tokens(): void
    {
        [$client, $token] = $this->createClient();
        $this->useToken($token)->getJson('/api/v1/customers')->assertOk();

        $client->tokens()->delete();
        $client->delete();

        $this->useToken($token)->getJson('/api/v1/customers')->assertUnauthorized();
    }

    // ------------------------------------------------------ resource isolation

    public function test_a_client_limited_to_one_resource_cannot_reach_others_by_any_route(): void
    {
        $this->actAsClient(['resources' => ['customers' => []]]);
        $customer = $this->makeCustomer();
        $this->makeOrder($customer);

        $this->getJson('/api/v1/orders')->assertForbidden();
        $this->getJson('/api/v1/orders/1')->assertForbidden();
        $this->postJson('/api/v1/orders', ['customer_id' => $customer->id])->assertForbidden();
        $this->postJson('/api/v1/orders/bulk', ['data' => [['customer_id' => $customer->id]]])->assertForbidden();
        $this->getJson('/api/v1/customers?include=orders')->assertForbidden();
        $this->getJson('/api/v1/customers?whereHas[orders][status]=open')->assertForbidden();
        $this->getJson('/api/v1/customers?include=addresses')->assertForbidden();

        $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'orders' => [],
            'viaInclude' => ['resource' => 'customers', 'include' => 'orders.items'],
            'viaFilter' => ['resource' => 'customers', 'filters' => ['relationship' => ['name' => 'orders']]],
            'allowed' => ['resource' => 'customers'],
        ]]);
        $response->assertOk()
            ->assertJsonPath('results.orders.success', false)
            ->assertJsonPath('results.viaInclude.success', false)
            ->assertJsonPath('results.viaFilter.success', false)
            ->assertJsonPath('results.allowed.success', true);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_read_only_clients_cannot_write_through_any_route(): void
    {
        $this->actAsClient(['resources' => ['*' => ['actions' => ['read']]]]);
        $customer = $this->makeCustomer(['first_name' => 'Keep']);

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertForbidden();
        $this->patchJson("/api/v1/customers/{$customer->id}", ['first_name' => 'X'])->assertForbidden();
        $this->putJson("/api/v1/customers/{$customer->id}", ['first_name' => 'X', 'last_name' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/v1/customers/{$customer->id}")->assertForbidden();
        $this->postJson("/api/v1/customers/{$customer->id}/restore")->assertForbidden();
        $this->postJson("/api/v1/customers/{$customer->id}/actions/archive")->assertForbidden();
        $this->postJson('/api/v1/customers/bulk', ['data' => [['first_name' => 'A', 'last_name' => 'B']]])->assertForbidden();
        $this->patchJson('/api/v1/customers/bulk', ['data' => [['id' => $customer->id, 'data' => ['first_name' => 'X']]]])->assertForbidden();
        $this->deleteJson('/api/v1/customers/bulk', ['ids' => [$customer->id]])->assertForbidden();

        $context = $this->postJson('/api/v1/context', ['atomic' => true, 'requests' => [
            'create' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'update' => ['resource' => 'customers', 'action' => 'update', 'first_name' => 'Keep', 'data' => ['first_name' => 'X']],
            'delete' => ['resource' => 'customers', 'action' => 'delete', 'id' => $customer->id],
        ]]);
        $context->assertForbidden();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame('Keep', $customer->fresh()->first_name);
    }

    public function test_custom_actions_need_their_own_permission(): void
    {
        $this->actAsClient(['resources' => ['customers' => ['customActions' => []]]]);
        $customer = $this->makeCustomer();

        $this->postJson("/api/v1/customers/{$customer->id}/actions/archive")->assertForbidden();
        $this->postJson('/api/v1/customers/actions/mergeDuplicates', ['primaryCustomerId' => 1, 'duplicateCustomerId' => $customer->id])->assertForbidden();
        $this->assertSame('active', $customer->fresh()->status);
    }

    public function test_soft_deleted_records_need_the_restore_permission(): void
    {
        $this->actAsClient(['resources' => ['customers' => ['actions' => ['read', 'delete']]]]);
        $customer = $this->makeCustomer();
        $customer->delete();

        $this->getJson('/api/v1/customers?trashed=only')->assertForbidden();
        $this->getJson('/api/v1/customers?trashed=with')->assertForbidden();
        $this->postJson("/api/v1/customers/{$customer->id}/restore")->assertForbidden();
        $this->assertNotNull(Customer::withTrashed()->find($customer->id)->deleted_at);
    }

    public function test_http_verb_tampering_cannot_change_the_action(): void
    {
        $this->actAsClient();
        $customer = $this->makeCustomer();

        $this->getJson("/api/v1/customers?action=delete&id={$customer->id}")->assertStatus(422)->assertJsonStructure(['errors' => ['action']]);
        $this->getJson('/api/v1/customers?action=create&data[first_name]=A')->assertStatus(422);
        $this->getJson("/api/v1/customers/{$customer->id}?customAction=archive&action=custom")->assertStatus(422);

        $this->assertNotNull(Customer::query()->find($customer->id));
        $this->assertSame(1, Customer::query()->count());
    }

    // --------------------------------------------------------- field exposure

    public function test_never_exposed_fields_are_invisible_everywhere(): void
    {
        $this->actAsClient();
        $customer = $this->makeCustomer(['password' => self::HASH, 'last_name' => 'Hidden']);
        $this->makeOrder($customer);

        $bodies = [
            $this->getJson('/api/v1/customers')->getContent(),
            $this->getJson("/api/v1/customers/{$customer->id}")->getContent(),
            $this->getJson('/api/v1/orders?include=customer')->getContent(),
            $this->getJson('/api/v1/customers?columns=id,first_name&include=orders')->getContent(),
            $this->getJson('/api/v1/customers?responseMode=columnData')->getContent(),
            $this->getJson('/api/v1/customers?responseMode=formData')->getContent(),
            $this->postJson('/api/v1/context', ['requests' => ['customers' => [], 'orders' => ['include' => 'customer']]])->getContent(),
            $this->patchJson("/api/v1/customers/{$customer->id}", ['notes' => 'x'])->getContent(),
        ];

        foreach ($bodies as $body) {
            $this->assertStringNotContainsString(self::HASH, $body);
            $this->assertStringNotContainsString('secretpasswordhashvalue', $body);
            $this->assertStringNotContainsString('"password":"', $body);
            $this->assertStringNotContainsString('remember_token', $body);
        }

        $this->postJson('/api/v1/customers', ['first_name' => 'N', 'last_name' => 'E', 'password' => 'x'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'This field is not writable.');
    }

    public function test_hidden_fields_cannot_be_probed_through_filters_ordering_or_selection(): void
    {
        $this->actAsClient();
        $this->makeCustomer(['password' => self::HASH, 'internal_score' => 99, 'is_admin' => true]);

        foreach (['password', 'internal_score', 'is_admin'] as $field) {
            $this->getJson("/api/v1/customers?{$field}=x")->assertStatus(422);
            $this->getJson("/api/v1/customers?{$field}=x::startsWith")->assertStatus(422);
            $this->getJson("/api/v1/customers?orderBy={$field}")->assertStatus(422);
            $this->getJson("/api/v1/customers?columns={$field}")->assertStatus(422);
            $this->postJson('/api/v1/context', ['requests' => ['customers' => ['filters' => ['or' => [[$field => ['operator' => 'gt', 'value' => 0]]]]]]])->assertStatus(422);
        }
    }

    public function test_restricted_fields_need_an_explicit_grant_from_the_group(): void
    {
        $customer = $this->makeCustomer(['internal_score' => 77]);

        $this->actAsClient();
        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")->assertJsonMissingPath('results.customers.record.internal_score');
        $this->getJson('/api/v1/customers?columns=internal_score')->assertStatus(422);

        $this->actAsClient(['resources' => ['customers' => ['readable' => '*']]]);
        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")->assertJsonMissingPath('results.customers.record.internal_score');

        $this->actAsClient(['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]]);
        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")->assertJsonPath('results.customers.record.internal_score', 77);

        $this->actAsClient(['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]], ['resources' => ['customers' => ['readable' => ['id']]]]);
        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")->assertJsonMissingPath('results.customers.record.internal_score');
    }

    public function test_restricted_fields_are_never_writable_unless_the_config_says_so(): void
    {
        $this->actAsClient(['resources' => ['customers' => ['readable' => ['id', 'internal_score'], 'writable' => ['first_name', 'last_name', 'internal_score']]]]);

        $this->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B', 'internal_score' => 5])
            ->assertStatus(422)->assertJsonPath('errors.internal_score.0', 'This field is not writable.');
    }

    // ----------------------------------------------------- mass assignment

    /** @return array<string, array{array<string, mixed>}> */
    public static function protectedAttributes(): array
    {
        return [
            'admin flag' => [['is_admin' => true]],
            'primary key' => [['id' => 9999]],
            'created_at' => [['created_at' => '2001-01-01 00:00:00']],
            'updated_at' => [['updated_at' => '2001-01-01 00:00:00']],
            'soft delete marker' => [['deleted_at' => '2001-01-01 00:00:00']],
            'password' => [['password' => 'owned']],
            'restricted score' => [['internal_score' => 1000]],
            'nested relation data' => [['addresses' => [['line1' => 'x', 'city' => 'y']]]],
            'relation key' => [['orders' => [['status' => 'open']]]],
            'unknown column' => [['nonexistent' => 'x']],
            'numeric key' => [[0 => 'x']],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('protectedAttributes')]
    public function test_protected_attributes_cannot_be_written_by_any_write_path(array $extra): void
    {
        $this->actAsClient();
        $victim = $this->makeCustomer(['first_name' => 'Victim', 'is_admin' => false, 'password' => 'original', 'internal_score' => 1]);
        $valid = ['first_name' => 'A', 'last_name' => 'B'];

        $attempts = [
            $this->postJson('/api/v1/customers', $valid + $extra),
            $this->patchJson("/api/v1/customers/{$victim->id}", $extra),
            $this->putJson("/api/v1/customers/{$victim->id}", $valid + $extra),
            $this->postJson('/api/v1/customers/bulk', ['data' => [$valid + $extra]]),
            $this->patchJson('/api/v1/customers/bulk', ['data' => [['id' => $victim->id, 'data' => $extra]]]),
            $this->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'create', 'data' => $valid + $extra]]]),
            $this->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'update', 'first_name' => 'Victim', 'data' => $extra]]]),
        ];

        foreach ($attempts as $index => $response) {
            $this->assertSame(422, $response->getStatusCode(), "attempt {$index}: ".$response->getContent());
        }

        $stored = Customer::query()->findOrFail($victim->id);
        $this->assertFalse($stored->is_admin);
        $this->assertSame('original', $stored->password);
        $this->assertSame(1, $stored->internal_score);
        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(0, Address::query()->count());
    }

    public function test_the_primary_key_cannot_be_reassigned_on_update(): void
    {
        $this->actAsClient();
        $first = $this->makeCustomer(['last_name' => 'First']);
        $second = $this->makeCustomer(['last_name' => 'Second']);

        $this->patchJson("/api/v1/customers/{$first->id}", ['id' => $second->id, 'last_name' => 'Overwritten'])->assertStatus(422);

        $this->assertSame('First', $first->fresh()->last_name);
        $this->assertSame('Second', $second->fresh()->last_name);
    }

    // ------------------------------------------------------- tenant isolation

    /** @return array{0: Customer, 1: Customer, 2: string, 3: string} */
    private function twoReps(): array
    {
        $rules = fn () => ['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id'], 'customActions' => '*'], 'orders' => [], 'addresses' => []]];
        [$a, $tokenA] = $this->createClient($rules());
        [$b, $tokenB] = $this->createClient($rules());

        return [
            $this->makeCustomer(['last_name' => 'OfA', 'assigned_user_id' => $a->id]),
            $this->makeCustomer(['last_name' => 'OfB', 'assigned_user_id' => $b->id]),
            $tokenA,
            $tokenB,
        ];
    }

    public function test_tenants_cannot_read_each_others_records_by_any_route(): void
    {
        [$ofA, $ofB, $tokenA] = $this->twoReps();
        $this->makeOrder($ofB, ['status' => 'open']);
        Address::query()->create(['customer_id' => $ofB->id, 'line1' => 'secret street', 'city' => 'x']);
        $this->useToken($tokenA);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim')->assertJsonCount(1, 'results.customers.records')->assertJsonPath('results.customers.records.0.last_name', 'OfA');
        $this->getJson("/api/v1/customers/{$ofB->id}")->assertNotFound();
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&last_name=OfB')->assertJsonCount(0, 'results.customers.records');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&assigned_user_id='.$ofB->assigned_user_id)->assertJsonCount(0, 'results.customers.records');
        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&whereHas[orders][status]=open')->assertJsonCount(0, 'results.customers.records');

        // the related resource is reachable, but the parent's constraint still applies when including it
        $this->getJson('/api/v1/orders?responseMode=dataOnlySlim&include=customer')
            ->assertOk()->assertJsonPath('results.orders.records.0.customer', null);

        $everything = $this->postJson('/api/v1/context', ['requests' => ['customers' => ['include' => 'orders,addresses'], 'byId' => ['resource' => 'customers', 'id' => $ofB->id]]])->getContent();
        $this->assertStringNotContainsString('OfB', $everything);
        $this->assertStringNotContainsString('secret street', $everything);
    }

    public function test_tenants_cannot_modify_each_others_records_by_any_route(): void
    {
        [$ofA, $ofB, $tokenA] = $this->twoReps();
        $this->useToken($tokenA);

        $this->patchJson("/api/v1/customers/{$ofB->id}", ['notes' => 'pwned'])->assertNotFound();
        $this->putJson("/api/v1/customers/{$ofB->id}", ['first_name' => 'X', 'last_name' => 'Y'])->assertNotFound();
        $this->deleteJson("/api/v1/customers/{$ofB->id}")->assertNotFound();
        $this->postJson("/api/v1/customers/{$ofB->id}/actions/archive")->assertNotFound();
        $this->patchJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['allOrNothing' => false, 'data' => [['id' => $ofB->id, 'data' => ['notes' => 'pwned']]]])->assertNotFound()->assertJsonPath('results.customers.records.0.success', false);
        $this->deleteJson('/api/v1/customers/bulk?responseMode=dataOnlySlim', ['allOrNothing' => false, 'ids' => [$ofB->id]])->assertNotFound()->assertJsonPath('results.customers.info.failed', 1);
        $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => ['mass' => ['resource' => 'customers', 'action' => 'update', 'last_name' => 'OfB', 'data' => ['notes' => 'pwned']]]])->assertOk()->assertJsonPath('results.mass.result.affected', 0);
        $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => ['mass' => ['resource' => 'customers', 'action' => 'update', 'assigned_user_id' => '0::gte', 'data' => ['notes' => 'pwned']]]])->assertOk()->assertJsonPath('results.mass.result.affected', 1);

        $this->assertNull($ofB->fresh()->notes);
        $this->assertNull($ofB->fresh()->deleted_at);
        $this->assertSame('pwned', $ofA->fresh()->notes, 'the caller only ever affects their own records');
    }

    public function test_not_found_and_not_yours_are_indistinguishable(): void
    {
        [, $ofB, $tokenA] = $this->twoReps();
        $this->useToken($tokenA);

        $foreign = $this->getJson("/api/v1/customers/{$ofB->id}");
        $missing = $this->getJson('/api/v1/customers/987654');

        $this->assertSame($missing->getStatusCode(), $foreign->getStatusCode());
        $this->assertSame($missing->getContent(), $foreign->getContent());
    }

    public function test_tenants_cannot_create_records_for_someone_else(): void
    {
        [, $ofB, $tokenA] = $this->twoReps();
        $this->useToken($tokenA);

        $created = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => 'N', 'last_name' => 'Ew', 'assigned_user_id' => $ofB->assigned_user_id])->assertCreated();

        $this->assertNotSame($ofB->assigned_user_id, $created->json('results.customers.record.assigned_user_id'));
    }

    public function test_references_cannot_smuggle_hidden_or_foreign_data(): void
    {
        $this->actAsClient();
        $this->makeCustomer(['password' => self::HASH, 'last_name' => 'Ref']);

        $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'customer' => ['resource' => 'customers', 'single' => true],
            'leak' => ['resource' => 'customers', 'last_name' => '@customer.record.password'],
            'ok' => ['resource' => 'customers', 'last_name' => '@customer.record.last_name'],
        ]]);

        $response->assertOk()->assertJsonPath('results.leak.success', false)->assertJsonPath('results.ok.success', true);
        $this->assertStringNotContainsString(self::HASH, $response->getContent());
    }
}
