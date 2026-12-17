<?php

namespace CoreIntegration\LaravelApi\Tests\Security;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/** Attempts to alter queries through every user-controlled input. Nothing may change, leak or crash. */
class SqlInjectionTest extends TestCase
{
    private const SECRET = 'secret-hash-value';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->actAsClient();
        $this->makeCustomer(['first_name' => 'Ann', 'last_name' => 'Adams', 'password' => self::SECRET, 'state' => 'UT', 'orders_count' => 1]);
        $this->makeCustomer(['first_name' => 'Bob', 'last_name' => 'Brown', 'password' => self::SECRET, 'state' => 'ID', 'orders_count' => 2]);
        $this->makeCustomer(['first_name' => 'Cy', 'last_name' => 'Clark', 'password' => self::SECRET, 'state' => 'WY', 'orders_count' => 3]);
    }

    private function assertDatabaseIsIntact(): void
    {
        $this->assertTrue(Schema::hasTable('customers'));
        $this->assertTrue(Schema::hasTable('orders'));
        $this->assertSame(3, Customer::query()->count());
        $this->assertSame(['Adams', 'Brown', 'Clark'], Customer::query()->orderBy('id')->pluck('last_name')->all());
    }

    private function assertNoLeak(string $body): void
    {
        $this->assertStringNotContainsString(self::SECRET, $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('syntax error', $body);
        $this->assertStringNotContainsString('select ', strtolower($body));
    }

    /** @return array<string, array{string}> */
    public static function valuePayloads(): array
    {
        return array_map(fn (string $payload) => [$payload], [
            'tautology' => "' OR '1'='1",
            'tautology with comment' => "1' OR '1'='1' --",
            'stacked query' => "'; DROP TABLE customers; --",
            'union select' => "' UNION SELECT password FROM customers --",
            'double quote' => '" OR ""="',
            'sleep' => '1; SELECT SLEEP(5)',
            'backslash escape' => "\\' OR 1=1 #",
            'like wildcard breakout' => "%' OR '%'='",
            'trailing comment' => "admin'/*",
            'limit trick' => "' OR 1=1 LIMIT 1 -- ",
            'hex literal' => '0x31',
            'backtick' => '`id`',
            'null byte' => "a\0b",
            'unicode quote' => "\u{02BC} OR 1=1 --",
        ]);
    }

    #[DataProvider('valuePayloads')]
    public function test_filter_values_are_bound_as_data(string $payload): void
    {
        $encoded = rawurlencode($payload);

        $queries = [
            "last_name={$encoded}",
            "last_name={$encoded}::contains",
            "last_name={$encoded}::startsWith",
            "last_name={$encoded}::endsWith",
            "last_name={$encoded}::like",
            "last_name={$encoded},{$encoded}::in",
            "first_name={$encoded},{$encoded}::between",
            "state[]={$encoded}&state[]=UT",
        ];

        foreach ($queries as $query) {
            $response = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&'.$query);

            $this->assertContains($response->getStatusCode(), [200, 400, 422], $query);
            $this->assertNoLeak($response->getContent());

            if ($response->getStatusCode() === 200 && ! str_starts_with($query, 'state[]')) {
                $this->assertCount(0, $response->json('results.customers.records'), "no row may match: {$query}");
            }
        }

        $this->assertDatabaseIsIntact();
    }

    #[DataProvider('valuePayloads')]
    public function test_context_filter_values_are_bound_as_data(string $payload): void
    {
        $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => [
            'eq' => ['resource' => 'customers', 'last_name' => $payload],
            'in' => ['resource' => 'customers', 'last_name' => [$payload, 'Adams']],
            'verbose' => ['resource' => 'customers', 'filters' => [['field' => 'last_name', 'operator' => 'contains', 'value' => $payload]]],
            'group' => ['resource' => 'customers', 'or' => [['last_name' => $payload], ['first_name' => $payload]]],
            'relationship' => ['resource' => 'customers', 'filters' => ['relationship' => ['name' => 'orders', 'where' => ['status' => $payload]]]],
        ]]);

        $this->assertNoLeak($response->getContent());
        $this->assertCount(0, $response->json('results.eq.records') ?? []);
        $this->assertSame(['Adams'], array_column($response->json('results.in.records') ?? [], 'last_name'));
        $this->assertCount(0, $response->json('results.verbose.records') ?? []);
        $this->assertCount(0, $response->json('results.group.records') ?? []);
        $this->assertDatabaseIsIntact();
    }

    #[DataProvider('valuePayloads')]
    public function test_numeric_and_date_filters_reject_payloads_instead_of_embedding_them(string $payload): void
    {
        $encoded = rawurlencode($payload);

        foreach (['orders_count', 'id', 'last_order_at', 'active', 'lifetime_value'] as $field) {
            $response = $this->getJson("/api/v1/customers?responseMode=dataOnlySlim&{$field}={$encoded}");

            $this->assertNoLeak($response->getContent());
            $this->assertNotSame(500, $response->getStatusCode(), $field);
            if ($response->getStatusCode() === 200) {
                $this->assertCount(0, $response->json('results.customers.records'), "{$field} must not match");
            }
        }

        $this->assertDatabaseIsIntact();
    }

    /** @return array<string, array{string}> */
    public static function identifierPayloads(): array
    {
        return array_map(fn (string $payload) => [$payload], [
            'stacked' => 'id;DROP TABLE customers',
            'subquery' => 'id,(SELECT password FROM customers LIMIT 1)',
            'backtick' => 'id`',
            'comment' => 'id--',
            'tautology' => "id' OR '1'='1",
            'sleep' => 'id desc, sleep(5)',
            'case expression' => '(CASE WHEN 1=1 THEN id END)',
            'qualified hidden column' => 'customers.password',
            'wildcard' => '*',
            'function call' => 'concat(password)',
            'space' => 'id password',
            'homoglyph' => "\u{0456}d",
        ]);
    }

    #[DataProvider('identifierPayloads')]
    public function test_identifiers_are_validated_against_the_allow_list(string $payload): void
    {
        $encoded = rawurlencode($payload);

        $queries = [
            "columns={$encoded}",
            "orderBy={$encoded}",
            "orderBy={$encoded}::desc",
            "sort={$encoded}",
            "include={$encoded}",
            "methodCalls={$encoded}",
            "{$encoded}=1",
            "filter[{$encoded}]=1",
            "whereHas[{$encoded}][status]=x",
            "relationships[{$encoded}][status]=x&include=orders",
            "include=orders&relationships[orders][{$encoded}]=x",
            "include=orders&relationships[orders][columns]={$encoded}",
        ];

        foreach ($queries as $query) {
            $response = $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&'.$query);

            $this->assertContains($response->getStatusCode(), [400, 422], $query);
            $this->assertNoLeak($response->getContent());
        }

        $this->assertDatabaseIsIntact();
    }

    #[DataProvider('identifierPayloads')]
    public function test_context_identifiers_are_validated_against_the_allow_list(string $payload): void
    {
        $requests = [
            'columns' => ['resource' => 'customers', 'columns' => [$payload]],
            'order' => ['resource' => 'customers', 'orderBy' => $payload],
            'include' => ['resource' => 'customers', 'include' => [$payload]],
            'field' => ['resource' => 'customers', 'filters' => [['field' => $payload, 'operator' => 'eq', 'value' => 1]]],
            'key' => ['resource' => 'customers', 'filters' => [$payload => 1]],
            'relationship' => ['resource' => 'customers', 'filters' => ['relationship' => ['name' => $payload]]],
            'call' => ['resource' => 'customers', 'methodCalls' => [$payload]],
            'resource' => ['resource' => $payload],
            'action' => ['resource' => 'customers', 'action' => $payload],
        ];

        $response = $this->postJson('/api/v1/context', ['responseMode' => 'dataOnlySlim', 'requests' => $requests]);

        $this->assertNoLeak($response->getContent());
        foreach (array_keys($requests) as $name) {
            $this->assertFalse($response->json("results.{$name}.success") ?? false, "request '{$name}' must be rejected");
        }
        $this->assertDatabaseIsIntact();
    }

    #[DataProvider('valuePayloads')]
    public function test_record_ids_cannot_carry_sql(string $payload): void
    {
        $encoded = rawurlencode($payload);

        $responses = [
            $this->getJson("/api/v1/customers/{$encoded}"),
            $this->patchJson("/api/v1/customers/{$encoded}", ['first_name' => 'X']),
            $this->putJson("/api/v1/customers/{$encoded}", ['first_name' => 'X', 'last_name' => 'Y']),
            $this->deleteJson("/api/v1/customers/{$encoded}"),
            $this->postJson("/api/v1/customers/{$encoded}/restore"),
            $this->postJson("/api/v1/customers/{$encoded}/actions/archive"),
        ];

        foreach ($responses as $response) {
            $this->assertContains($response->getStatusCode(), [400, 404, 422], $encoded);
            $this->assertNoLeak($response->getContent());
        }

        $context = $this->postJson('/api/v1/context', ['requests' => [
            'read' => ['resource' => 'customers', 'id' => $payload],
            'delete' => ['resource' => 'customers', 'action' => 'delete', 'id' => $payload],
            'bulk' => ['resource' => 'customers', 'action' => 'delete', 'bulk' => true, 'ids' => [$payload]],
        ]]);
        $this->assertNoLeak($context->getContent());
        foreach (['read', 'delete', 'bulk'] as $name) {
            $this->assertFalse($context->json("results.{$name}.success"), $name);
        }
        $this->assertDatabaseIsIntact();
    }

    public function test_second_order_values_stay_inert(): void
    {
        $evil = "Robert'); DROP TABLE customers;--";
        $stored = $this->postJson('/api/v1/customers?responseMode=dataOnlySlim', ['first_name' => 'Bobby', 'last_name' => $evil])->assertCreated();

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&last_name='.rawurlencode($evil))
            ->assertOk()->assertJsonCount(1, 'results.customers.records')->assertJsonPath('results.customers.records.0.last_name', $evil);

        $this->postJson('/api/v1/context', ['requests' => ['customers' => ['filters' => ['or' => [['last_name' => $evil]]]]]])->assertOk();
        $this->assertTrue(Schema::hasTable('customers'));
        $this->assertSame(4, Customer::query()->count());
        $this->assertNotNull($stored->json('results.customers.record.id'));
    }

    public function test_write_payload_values_cannot_inject_sql(): void
    {
        $evil = "x'); UPDATE customers SET is_admin=1; --";

        $this->postJson('/api/v1/customers', ['first_name' => $evil, 'last_name' => 'L'])->assertCreated();
        $this->patchJson('/api/v1/customers/'.Customer::query()->where('last_name', 'L')->value('id'), ['notes' => $evil])->assertOk();
        $this->postJson('/api/v1/customers/bulk', ['data' => [['first_name' => $evil, 'last_name' => 'M']]])->assertCreated();

        $this->assertSame(0, Customer::query()->where('is_admin', true)->count());
        $this->assertSame(5, Customer::query()->count());
    }

    public function test_mass_update_filters_cannot_widen_their_scope(): void
    {
        foreach (["' OR '1'='1", '1 OR 1=1', "UT' OR state LIKE '%"] as $payload) {
            $response = $this->postJson('/api/v1/context', ['requests' => ['customers' => ['action' => 'update', 'state' => $payload, 'data' => ['notes' => 'hacked']]]]);

            $this->assertContains($response->getStatusCode(), [200, 422]);
        }

        $this->assertSame(0, Customer::query()->where('notes', 'hacked')->count());
    }

    public function test_credentials_and_idempotency_keys_cannot_carry_sql(): void
    {
        foreach (["' OR 1=1 --", "1|' OR '1'='1", '1|'.str_repeat("' OR 1=1 --", 4)] as $token) {
            $this->useToken($token)->getJson('/api/v1/customers')->assertUnauthorized();
        }

        $this->useToken($this->token);
        $this->withHeaders(['Idempotency-Key' => "key'; DROP TABLE core_api_idempotency_keys; --"])->postJson('/api/v1/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertStatus(400);
        $this->assertTrue(Schema::hasTable('core_api_idempotency_keys'));
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
    }

    public function test_the_page_size_and_offsets_reject_payloads(): void
    {
        foreach (['perPage', 'page', 'limit', 'offset'] as $key) {
            foreach (['1;DROP TABLE customers', '1 OR 1=1', '-1', '1e3', '0x10', '99999999999999999999', "1\n2"] as $value) {
                $response = $this->getJson('/api/v1/customers?'.$key.'='.rawurlencode($value));

                $this->assertSame(422, $response->getStatusCode(), "{$key}={$value}");
            }
        }

        $this->assertDatabaseIsIntact();
    }
}
