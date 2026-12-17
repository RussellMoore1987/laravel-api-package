<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use Carbon\Carbon;
use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\QuotaStatus;
use CoreIntegration\LaravelApi\Auth\RateLimitStatus;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use CoreIntegration\LaravelApi\Exceptions\ConflictException;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\TooManyRequestsException;
use CoreIntegration\LaravelApi\Exceptions\UnauthenticatedException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Execution\ComplexityCalculator;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\IncludeSpec;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Tests\Support\Factory;
use Illuminate\Pagination\LengthAwarePaginator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValueObjectsTest extends TestCase
{
    public function test_api_exceptions_normalise_messages_to_arrays(): void
    {
        $exception = new ValidationFailedException(['email' => 'The email is required.', 'name' => ['a', 'b']], ['X-Test' => '1']);

        $this->assertSame(['email' => ['The email is required.'], 'name' => ['a', 'b']], $exception->errors());
        $this->assertSame(['X-Test' => '1'], $exception->headers());
        $this->assertSame('The email is required.', $exception->getMessage());
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('statuses')]
    public function test_each_exception_maps_to_its_http_status(string $class, int $status): void
    {
        $exception = $class::because('key', 'Message.');

        $this->assertSame($status, $exception->status());
        $this->assertSame(['key' => ['Message.']], $exception->errors());
    }

    /** @return array<string, array{class-string, int}> */
    public static function statuses(): array
    {
        return [
            'forbidden' => [ForbiddenException::class, 403],
            'unauthenticated' => [UnauthenticatedException::class, 401],
            'not found' => [NotFoundException::class, 404],
            'conflict' => [ConflictException::class, 409],
            'validation' => [ValidationFailedException::class, 422],
            'throttle' => [TooManyRequestsException::class, 429],
        ];
    }

    public function test_an_exception_without_errors_has_an_empty_message(): void
    {
        $this->assertSame('', (new NotFoundException([]))->getMessage());
    }

    public function test_resource_results(): void
    {
        $failed = ResourceResult::failed('c', 'customers', ValidationFailedException::because('x', 'bad'), Action::Create);

        $this->assertFalse($failed->success);
        $this->assertSame(422, $failed->status);
        $this->assertSame(['x' => ['bad']], $failed->errors);
        $this->assertSame(Action::Create, $failed->action);

        $ok = new ResourceResult('c', 'customers', true, 200, ['id' => 1]);
        $this->assertSame(['success' => true, 'record' => ['id' => 1]], $ok->toReference());
        $this->assertFalse($ok->with(withData: false)->withData);
        $this->assertTrue($ok->with(noContent: true)->noContent);
        $this->assertSame(['id' => 1], $ok->with(withData: false)->data);

        $list = new ResourceResult('c', 'customers', true, data: [], kind: ResultKind::Records);
        $this->assertSame(['success' => true, 'records' => []], $list->with(noContent: true)->toReference());
    }

    public function test_pagination_metadata(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 7, 2, 2);

        $this->assertSame([
            'currentPage' => 2,
            'perPage' => 2,
            'totalItems' => 7,
            'lastPage' => 4,
            'previousPage' => 1,
            'nextPage' => 3,
        ], ResourceResult::paginationOf($paginator));

        $first = ResourceResult::paginationOf(new LengthAwarePaginator([], 7, 2, 1));
        $this->assertNull($first['previousPage']);

        $last = ResourceResult::paginationOf(new LengthAwarePaginator([], 7, 2, 4));
        $this->assertNull($last['nextPage']);

        $single = ResourceResult::paginationOf(new LengthAwarePaginator([1], 1, 25, 1));
        $this->assertSame([1, null, null], [$single['lastPage'], $single['previousPage'], $single['nextPage']]);

        $beyond = ResourceResult::paginationOf(new LengthAwarePaginator([], 7, 2, 9));
        $this->assertSame(4, $beyond['previousPage']);
    }

    public function test_response_options_default_to_the_configured_mode(): void
    {
        $options = ResponseOptions::fromInput(null, null, ResponseMode::FullInfo);

        $this->assertSame(ResponseMode::FullInfo, $options->mode);
        $this->assertSame(['form', 'endpoint', 'columns', 'defaultParameters'], $options->sections());
    }

    public function test_response_options_combine_modes_and_meta(): void
    {
        $options = ResponseOptions::fromInput(['dataOnlySlim', 'formData'], null, ResponseMode::FullInfo);
        $this->assertSame(ResponseMode::DataOnlySlim, $options->mode);
        $this->assertSame(['form'], $options->sections());

        $commaSeparated = ResponseOptions::fromInput('dataOnly,columnData', null, ResponseMode::FullInfo);
        $this->assertSame(['endpoint', 'columns', 'defaultParameters'], $commaSeparated->sections());

        $meta = ResponseOptions::fromInput('dataOnly', 'form, columns', ResponseMode::FullInfo);
        $this->assertSame(['form', 'columns'], $meta->sections());

        $deduplicated = ResponseOptions::fromInput('fullInfo', ['form'], ResponseMode::DataOnly);
        $this->assertSame(['form', 'endpoint', 'columns', 'defaultParameters'], $deduplicated->sections());
    }

    #[DataProvider('invalidResponseOptions')]
    public function test_response_options_reject_unknown_values(mixed $mode, mixed $meta, string $key): void
    {
        try {
            ResponseOptions::fromInput($mode, $meta, ResponseMode::FullInfo);
            $this->fail('Expected a validation failure');
        } catch (ValidationFailedException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    /** @return array<string, array{mixed, mixed, string}> */
    public static function invalidResponseOptions(): array
    {
        return [
            'unknown mode' => ['everything', null, 'responseMode'],
            'unknown extra mode' => [['dataOnly', 'bogus'], null, 'responseMode'],
            'non string mode' => [[5], null, 'responseMode'],
            'unknown meta' => ['dataOnly', 'secrets', 'responseMeta'],
            'non string meta' => ['dataOnly', [1], 'responseMeta'],
        ];
    }

    public function test_status_objects_serialise_to_camel_case(): void
    {
        $resetAt = Carbon::parse('2026-10-21 22:00:00', 'UTC');

        $this->assertSame(
            ['limit' => 120, 'remaining' => 117, 'resetAt' => '2026-10-21T22:00:00Z'],
            (new RateLimitStatus(120, 117, $resetAt))->toArray(),
        );

        $this->assertSame(
            ['limit' => 500, 'used' => 120, 'remaining' => 380, 'resetAt' => '2026-10-21T22:00:00Z'],
            (new QuotaStatus(500, 120, $resetAt))->toArray(),
        );

        $this->assertSame(
            ['limit' => null, 'used' => 4721, 'remaining' => null, 'resetAt' => null],
            (new QuotaStatus(null, 4721, $resetAt))->toArray(),
        );

        $this->assertSame(0, (new QuotaStatus(10, 25))->remaining());
    }

    public function test_complexity_grows_with_filters_includes_and_items(): void
    {
        $calculator = new ComplexityCalculator;
        $filter = new FilterGroup('and', [new FilterCondition('a', Operator::Eq, 1)]);

        $simple = new InternalRequest('c', 'customers');
        $filtered = new InternalRequest('c', 'customers', filters: $filter);
        $nested = new InternalRequest('c', 'customers', includes: [new IncludeSpec('orders', filters: $filter, children: [new IncludeSpec('items')])]);
        $bulk = new InternalRequest('c', 'customers', items: [1, 2, 3], methodCalls: ['a']);

        $this->assertSame(1, $calculator->score($simple));
        $this->assertSame(2, $calculator->score($filtered));
        $this->assertSame(1 + (5 + 1) + 5, $calculator->score($nested));
        $this->assertSame(1 + 3 + 2, $calculator->score($bulk));
    }

    public function test_api_config_typed_access(): void
    {
        $config = Factory::config(['custom' => ['n' => '7', 'flag' => 'true', 'list' => [1]], 'unsafeModeOn' => '1', 'maxRelationshipDepth' => 0]);

        $this->assertInstanceOf(ApiConfig::class, $config);
        $this->assertSame(7, $config->int('custom.n', 1));
        $this->assertSame(1, $config->int('custom.missing', 1));
        $this->assertSame(7, $config->nullableInt('custom.n'));
        $this->assertNull($config->nullableInt('custom.missing'));
        $this->assertTrue($config->bool('custom.flag'));
        $this->assertFalse($config->bool('custom.missing'));
        $this->assertTrue($config->bool('custom.missing', true));
        $this->assertSame([1], $config->array('custom.list'));
        $this->assertSame([], $config->array('custom.n'));
        $this->assertTrue($config->unsafeModeOn());
        $this->assertSame(1, $config->maxRelationshipDepth());
    }

    public function test_internal_request_helpers(): void
    {
        $this->assertTrue((new InternalRequest('c', 'customers', id: 5))->hasId());
        $this->assertFalse((new InternalRequest('c', 'customers'))->hasId());
        $this->assertTrue((new InternalRequest('c', 'customers', action: Action::Update))->isMassUpdate());
        $this->assertFalse((new InternalRequest('c', 'customers', action: Action::Update, bulk: true))->isMassUpdate());
    }
}
