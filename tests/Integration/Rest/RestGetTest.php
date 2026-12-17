<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Rest;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RestGetTest extends ApiIntegrationTestCase
{
    public function test_listing_uses_the_default_full_info_response(): void
    {
        $this->makeCustomer(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        $response = $this->getJson('/api/v1/customers');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('results.customers.success', true)
            ->assertJsonPath('results.customers.records.0.first_name', 'Ada')
            ->assertJsonPath('results.customers.info.pagination.currentPage', 1)
            ->assertJsonPath('results.customers.info.pagination.totalItems', 1)
            ->assertJsonPath('results.customers.info.endpoint.resource', 'customers')
            ->assertJsonPath('info.api.version', 'v1')
            ->assertJsonPath('info.requestCount', 1)
            ->assertJsonPath('info.responseMode', 'fullInfo')
            ->assertJsonStructure(['results' => ['customers' => ['info' => ['form', 'columns', 'defaultParameters']]], 'info' => ['rateLimit', 'quota']]);
    }

    public function test_query_string_filters(): void
    {
        $this->makeCustomer(['last_name' => 'Adams', 'state' => 'UT', 'status' => 'active', 'orders_count' => 1, 'email' => null]);
        $this->makeCustomer(['last_name' => 'Brown', 'state' => 'ID', 'status' => 'inactive', 'orders_count' => 6]);
        $this->makeCustomer(['last_name' => 'Clark', 'state' => 'WY', 'status' => 'active', 'orders_count' => 9]);

        $names = fn (string $query) => array_column($this->getJson('/api/v1/customers?responseMode=dataOnlySlim&'.$query)->assertOk()->json('results.customers.records'), 'last_name');

        $this->assertSame(['Adams'], $names('state=UT'));
        $this->assertSame(['Brown', 'Clark'], $names('orders_count=5::gte'));
        $this->assertSame(['Adams', 'Brown'], $names('state=UT,ID::in'));
        $this->assertSame(['Brown'], $names('status=active::neq'));
        $this->assertSame(['Adams'], $names('email=::null'));
        $this->assertSame(['Clark'], $names('state=WY&status=active'));
        $this->assertSame(['Brown', 'Clark'], $names('last_name=r::contains'));
        $this->assertSame(['Brown'], $names('filter[state]=ID'));
        $this->assertSame(['Adams'], $names('state[]=UT'));
        $this->assertSame(['Adams', 'Brown'], $names('orders_count=1,6::between'));
    }

    public function test_the_filters_parameter_accepts_a_json_boolean_tree(): void
    {
        $this->makeCustomer(['last_name' => 'Adams', 'state' => 'UT', 'orders_count' => 1]);
        $this->makeCustomer(['last_name' => 'Brown', 'state' => 'ID', 'orders_count' => 6]);
        $this->makeCustomer(['last_name' => 'Clark', 'state' => 'WY', 'orders_count' => 9]);

        $filters = json_encode(['and' => [['or' => [['state' => 'UT'], ['state' => 'WY']]], ['orders_count' => '5::gte']]]);

        $this->getJson('/api/v1/customers?responseMode=dataOnlySlim&filters='.urlencode($filters))
            ->assertOk()
            ->assertJsonCount(1, 'results.customers.records')
            ->assertJsonPath('results.customers.records.0.last_name', 'Clark');
    }

    public function test_columns_ordering_and_pagination(): void
    {
        foreach (['Cy', 'Al', 'Bo', 'Di', 'Ed'] as $name) {
            $this->makeCustomer(['first_name' => $name, 'last_name' => 'Same']);
        }

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnly&columns=id,first_name&orderBy=first_name::asc&page=2&perPage=2');

        $response->assertOk()
            ->assertJsonPath('results.customers.records.0.first_name', 'Cy')
            ->assertJsonPath('results.customers.records.1.first_name', 'Di')
            ->assertJsonPath('results.customers.info.pagination.currentPage', 2)
            ->assertJsonPath('results.customers.info.pagination.lastPage', 3)
            ->assertJsonPath('results.customers.info.pagination.previousPage', 1)
            ->assertJsonPath('results.customers.info.pagination.nextPage', 3);
        $this->assertSame(['id', 'first_name'], array_keys($response->json('results.customers.records.0')));

        $links = $response->json('results.customers.info.pagination.links');
        $this->assertStringContainsString('/api/v1/customers?', $links['next']);
        $this->assertStringContainsString('page=3', $links['next']);
        $this->assertStringContainsString('orderBy=first_name', $links['next'], 'navigation links preserve the query');
        $this->assertStringContainsString('page=1', $links['first']);
    }

    public function test_limit_and_offset(): void
    {
        foreach (range(1, 4) as $i) {
            $this->makeCustomer(['last_name' => "L{$i}"]);
        }

        $response = $this->getJson('/api/v1/customers?responseMode=dataOnly&limit=2&offset=1');

        $response->assertOk()->assertJsonPath('results.customers.records.0.last_name', 'L2')->assertJsonMissingPath('results.customers.info');
    }

    public function test_reading_a_single_record(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Solo']);

        $this->getJson("/api/v1/customers/{$customer->id}?responseMode=dataOnlySlim")
            ->assertOk()
            ->assertJsonPath('results.customers.success', true)
            ->assertJsonPath('results.customers.record.first_name', 'Solo')
            ->assertJsonMissingPath('results.customers.record.0');
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_queries_are_rejected_with_json_errors(string $query, int $status, string $errorKey): void
    {
        $this->getJson('/api/v1/customers?'.$query)->assertStatus($status)->assertJsonStructure(['errors' => [$errorKey]]);
    }

    /** @return array<string, array{string, int, string}> */
    public static function invalidQueries(): array
    {
        return [
            'unknown column' => ['columns=nope', 422, 'columns'],
            'hidden column' => ['columns=password', 422, 'columns'],
            'unknown filter field' => ['nope=1', 422, 'nope'],
            'hidden filter field' => ['password=x', 422, 'password'],
            'bad operator for field' => ['email=x::startsWith', 422, 'email'],
            'bad integer' => ['orders_count=abc', 422, 'orders_count'],
            'bad order' => ['orderBy=password', 422, 'orderBy'],
            'bad order direction' => ['orderBy=id::sideways', 422, 'orderBy'],
            'page too large' => ['perPage=1000', 422, 'perPage'],
            'zero page' => ['page=0', 422, 'page'],
            'unexposed relationship' => ['include=internalLogs', 422, 'include'],
            'bad include' => ['include=orders;x', 422, 'include'],
            'filters json' => ['filters={bad', 400, 'filters'],
            'filter not object' => ['filter=x', 400, 'filter'],
            'unknown method call' => ['methodCalls=delete', 422, 'methodCalls'],
        ];
    }
}
