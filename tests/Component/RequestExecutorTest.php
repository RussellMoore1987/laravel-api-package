<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Execution\QueryEngine;
use CoreIntegration\LaravelApi\Execution\RequestExecutor;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class RequestExecutorTest extends TestCase
{
    /**
     * @param  array<string, array<string, mixed>>  $requests
     * @return array<string, ResourceResult>
     */
    private function execute(array $requests, bool $atomic = false, ResponseMode $mode = ResponseMode::DataOnly, ?ApiContext $context = null): array
    {
        return $this->app->make(RequestExecutor::class)->run(
            $requests,
            $context ?? $this->apiContext(),
            InternalRequest::TRANSPORT_CONTEXT,
            new ResponseOptions($mode),
            $atomic,
        );
    }

    public function test_independent_requests_run_and_keep_their_declaration_order(): void
    {
        $this->makeCustomer(['last_name' => 'Smith']);
        $this->makeProduct();

        $results = $this->execute([
            'products' => [],
            'customers' => ['last_name' => 'Smith'],
            'active' => ['resource' => 'locations'],
        ]);

        $this->assertSame(['products', 'customers', 'active'], array_keys($results));
        $this->assertTrue($results['products']->success);
        $this->assertSame('Smith', $results['customers']->data[0]['last_name']);
        $this->assertSame('locations', $results['active']->resource);
    }

    public function test_aliases_may_target_the_same_resource_with_independent_pagination(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makeCustomer(['status' => $i < 3 ? 'active' : 'inactive']);
        }

        $results = $this->execute([
            'activeCustomers' => ['resource' => 'customers', 'status' => 'active', 'perPage' => 1, 'page' => 2],
            'inactiveCustomers' => ['resource' => 'customers', 'status' => 'inactive'],
        ]);

        $this->assertSame(2, $results['activeCustomers']->pagination['currentPage']);
        $this->assertSame(2, $results['activeCustomers']->pagination['totalItems']);
        $this->assertSame(1, $results['inactiveCustomers']->pagination['totalItems']);
    }

    public function test_requests_are_ordered_by_their_dependencies_not_their_declaration(): void
    {
        $results = $this->execute([
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open']],
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'Chained', 'last_name' => 'Create']],
        ]);

        $this->assertTrue($results['customer']->success);
        $this->assertTrue($results['order']->success, json_encode($results['order']->errors));
        $this->assertSame(['order', 'customer'], array_keys($results), 'results keep declaration order');
        $this->assertSame($results['customer']->data['id'], Order::query()->findOrFail($results['order']->data['id'])->customer_id);
    }

    public function test_multi_level_chains(): void
    {
        $product = $this->makeProduct();

        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open']],
            'line' => ['resource' => 'orderItems', 'action' => 'create', 'data' => ['order_id' => '@order.record.id', 'product_id' => $product->id, 'quantity' => 2]],
        ]);

        $this->assertTrue($results['line']->success, json_encode($results['line']->errors));
        $this->assertSame(2, $results['line']->data['quantity']);
    }

    public function test_collection_references_feed_in_filters(): void
    {
        $customer = $this->makeCustomer();
        $first = $this->makeOrder($customer);
        $second = $this->makeOrder($customer);
        $this->makeOrder($this->makeCustomer());

        $results = $this->execute([
            'orders' => ['customer_id' => $customer->id],
            'items' => ['resource' => 'orderItems', 'order_id' => ['operator' => 'in', 'value' => '@orders.records.*.id']],
        ]);

        $this->assertTrue($results['items']->success, json_encode($results['items']->errors));
        $this->assertSame([], $results['items']->data);
        $this->assertSame([$first->id, $second->id], array_column($results['orders']->data, 'id'));
    }

    public function test_an_empty_referenced_collection_matches_nothing(): void
    {
        $this->makeOrder($this->makeCustomer());

        $results = $this->execute([
            'none' => ['resource' => 'customers', 'last_name' => 'NoSuchPerson'],
            'orders' => ['customer_id' => ['operator' => 'in', 'value' => '@none.records.*.id']],
        ]);

        $this->assertTrue($results['orders']->success);
        $this->assertSame([], $results['orders']->data, 'an empty in-list must not degrade into "no filter"');
    }

    public function test_dependents_fail_when_their_dependency_fails_and_do_not_run(): void
    {
        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'Missing last name']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id']],
        ]);

        $this->assertFalse($results['customer']->success);
        $this->assertFalse($results['order']->success);
        $this->assertArrayHasKey('requests', $results['order']->errors);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_reference_to_nothing_fails_instead_of_filtering_on_null(): void
    {
        $this->makeOrder($this->makeCustomer());

        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'last_name' => 'NoSuchPerson', 'single' => true],
            'orders' => ['customer_id' => '@customer.record.id'],
        ]);

        $this->assertTrue($results['customer']->success);
        $this->assertNull($results['customer']->data);
        $this->assertFalse($results['orders']->success);
        $this->assertArrayHasKey('references', $results['orders']->errors);
    }

    public function test_independent_requests_are_not_affected_by_a_failure(): void
    {
        $this->makeCustomer(['last_name' => 'Fine']);

        $results = $this->execute(['customers' => [], 'ghosts' => [], 'products' => ['nope' => 'x']]);

        $this->assertTrue($results['customers']->success);
        $this->assertSame(404, $results['ghosts']->status);
        $this->assertSame(422, $results['products']->status);
    }

    public function test_unknown_references_invalidate_the_whole_call(): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->execute(['orders' => ['customer_id' => '@ghost.record.id']]);
    }

    public function test_circular_dependencies_are_rejected_before_anything_runs(): void
    {
        foreach ([
            ['a' => ['resource' => 'customers', 'last_name' => '@b.records.0.last_name'], 'b' => ['resource' => 'customers', 'last_name' => '@a.records.0.last_name']],
            ['a' => ['resource' => 'customers', 'last_name' => '@a.records.0.last_name']],
            ['a' => ['resource' => 'customers', 'x' => '@c.record'], 'b' => ['resource' => 'customers', 'x' => '@a.record'], 'c' => ['resource' => 'customers', 'x' => '@b.record']],
        ] as $requests) {
            try {
                $this->execute($requests);
                $this->fail('Expected a circular dependency error');
            } catch (ValidationFailedException $e) {
                $this->assertSame(['requests' => ['Circular request dependency detected.']], $e->errors());
            }
        }
    }

    public function test_atomic_calls_commit_when_everything_succeeds(): void
    {
        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'open']],
        ], atomic: true);

        $this->assertTrue($results['customer']->success);
        $this->assertTrue($results['order']->success);
        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(1, Order::query()->count());
    }

    public function test_atomic_calls_roll_everything_back_on_the_first_failure(): void
    {
        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'teleported']],
            'later' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'C', 'last_name' => 'D']],
        ], atomic: true);

        $this->assertSame(0, Customer::query()->count(), 'the earlier create is rolled back');
        $this->assertFalse($results['customer']->success);
        $this->assertArrayHasKey('transaction', $results['customer']->errors);
        $this->assertArrayHasKey('status', $results['order']->errors);
        $this->assertArrayHasKey('transaction', $results['later']->errors);
        $this->assertSame([422, 422, 422], array_map(fn ($r) => $r->status, array_values($results)));
    }

    public function test_non_atomic_calls_keep_successful_writes(): void
    {
        $results = $this->execute([
            'customer' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'order' => ['resource' => 'orders', 'action' => 'create', 'data' => ['customer_id' => '@customer.record.id', 'status' => 'teleported']],
        ]);

        $this->assertTrue($results['customer']->success);
        $this->assertFalse($results['order']->success);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_unexpected_exceptions_roll_back_atomic_calls_and_propagate(): void
    {
        $engine = $this->createStub(QueryEngine::class);
        $engine->method('execute')->willReturnCallback(function (InternalRequest $request) {
            if ($request->name === 'boom') {
                throw new RuntimeException('database exploded');
            }

            Customer::query()->create(['first_name' => 'Ghost', 'last_name' => 'Write']);

            return new ResourceResult($request->name, $request->resource, true, 200, []);
        });
        $this->instance(QueryEngine::class, $engine);

        try {
            $this->execute(['ok' => ['resource' => 'customers'], 'boom' => ['resource' => 'customers']], atomic: true);
            $this->fail('The exception should propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('database exploded', $e->getMessage());
        }

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_dependents_cope_with_engines_that_return_empty_results(): void
    {
        $engine = $this->createStub(QueryEngine::class);
        $engine->method('execute')->willReturnCallback(fn (InternalRequest $request) => new ResourceResult($request->name, $request->resource, true, 200, null));
        $this->instance(QueryEngine::class, $engine);

        $results = $this->execute(['a' => ['resource' => 'customers'], 'b' => ['resource' => 'orders', 'customer_id' => '@a.records.0.id']]);

        $this->assertTrue($results['a']->success);
        $this->assertFalse($results['b']->success);
        $this->assertArrayHasKey('references', $results['b']->errors);
    }

    /** @return iterable<string, array{array<mixed>, class-string<\Throwable>}> */
    public static function malformedCalls(): iterable
    {
        yield 'no requests' => [[], ValidationFailedException::class];
        yield 'numeric request names' => [[['resource' => 'customers']], BadRequestException::class];
        yield 'unsafe request name' => [['bad name' => []], BadRequestException::class];
        yield 'request is not an object' => [['customers' => 'yes'], BadRequestException::class];
    }

    /** @param array<mixed> $requests @param class-string<\Throwable> $exception */
    #[DataProvider('malformedCalls')]
    public function test_malformed_calls_are_rejected(array $requests, string $exception): void
    {
        $this->expectException($exception);

        $this->execute($requests);
    }

    public function test_the_number_of_requests_is_limited(): void
    {
        config()->set('core-api.limits.max_context_requests', 2);

        $this->expectException(ValidationFailedException::class);

        $this->execute(['a' => ['resource' => 'customers'], 'b' => ['resource' => 'customers'], 'c' => ['resource' => 'customers']]);
    }

    public function test_the_total_complexity_of_a_call_is_limited(): void
    {
        config()->set('core-api.limits.max_complexity', 8);

        $results = $this->execute([
            'first' => ['resource' => 'customers', 'include' => 'orders'],
            'second' => ['resource' => 'customers', 'include' => 'orders'],
        ]);

        $this->assertTrue($results['first']->success);
        $this->assertFalse($results['second']->success);
        $this->assertArrayHasKey('complexity', $results['second']->errors);
    }

    public function test_normalisation_problems_fail_only_the_affected_request(): void
    {
        $results = $this->execute(['customers' => ['page' => 'abc'], 'products' => []]);

        $this->assertSame(422, $results['customers']->status);
        $this->assertTrue($results['products']->success);
    }

    public function test_metadata_only_modes_do_not_read_records_and_only_support_reads(): void
    {
        $this->makeCustomer();

        $results = $this->execute([
            'customers' => [],
            'write' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'B']],
            'ghosts' => [],
        ], mode: ResponseMode::ColumnData);

        $this->assertTrue($results['customers']->success);
        $this->assertFalse($results['customers']->withData);
        $this->assertNull($results['customers']->data);
        $this->assertSame(422, $results['write']->status);
        $this->assertArrayHasKey('responseMode', $results['write']->errors);
        $this->assertSame(404, $results['ghosts']->status);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_metadata_modes_still_enforce_permissions(): void
    {
        $context = $this->apiContext(['resources' => ['customers' => []]]);

        $results = $this->execute(['orders' => []], mode: ResponseMode::FormData, context: $context);

        $this->assertSame(403, $results['orders']->status);
    }
}
