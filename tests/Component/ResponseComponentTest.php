<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use Carbon\Carbon;
use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\QuotaStatus;
use CoreIntegration\LaravelApi\Auth\RateLimitStatus;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Query\ResourceResolver;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\MetadataBuilder;
use CoreIntegration\LaravelApi\Response\ResponseFactory;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Support\SchemaInspector;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ResponseComponentTest extends TestCase
{
    /** @param list<string> $sections @return array<string, mixed> */
    private function describe(string $resource, array $sections = ['form', 'endpoint', 'columns', 'defaultParameters'], array $rules = []): array
    {
        $context = $this->apiContext($rules);

        return $this->app->make(MetadataBuilder::class)->describe($this->app->make(ResourceResolver::class)->resolve($resource, $context), $sections);
    }

    // -------------------------------------------------------------- metadata

    public function test_the_form_describes_writable_fields(): void
    {
        $form = $this->describe('customers', ['form'])['form'];

        $this->assertSame(['type' => 'text', 'label' => 'First Name', 'required' => true, 'maxLength' => 100], $form['first_name']);
        $this->assertFalse($form['email']['required']);
        $this->assertSame('textarea', $form['notes']['type']);
        $this->assertSame('checkbox', $form['active']['type']);
        $this->assertSame('number', $form['lifetime_value']['type']);
        $this->assertSame('datetime-local', $form['last_order_at']['type']);
        $this->assertArrayNotHasKey('id', $form);
        $this->assertArrayNotHasKey('password', $form);
        $this->assertArrayNotHasKey('internal_score', $form);
        $this->assertArrayNotHasKey('created_at', $form);
    }

    public function test_enum_fields_become_selects_with_options(): void
    {
        $form = $this->describe('locations', ['form'])['form'];

        $this->assertSame('select', $form['size']['type']);
        $this->assertSame([['value' => 'small', 'label' => 'Small'], ['value' => 'large', 'label' => 'Large']], $form['size']['options']);
        $this->assertTrue($form['name']['required'], 'model rules contribute to form metadata');
    }

    public function test_form_metadata_honours_rules_and_configured_overrides(): void
    {
        $this->useResources(['customers' => [
            'model' => Customer::class,
            'fields' => [
                'first_name' => ['form' => ['label' => 'Given name', 'placeholder' => 'Enter first name']],
                'email' => ['rules' => 'required|email|max:255'],
            ],
        ]]);

        $form = $this->describe('customers', ['form'])['form'];

        $this->assertSame('Given name', $form['first_name']['label']);
        $this->assertSame('Enter first name', $form['first_name']['placeholder']);
        $this->assertSame('email', $form['email']['type']);
        $this->assertTrue($form['email']['required']);
    }

    public function test_columns_describe_the_callers_effective_access(): void
    {
        $columns = $this->describe('customers', ['columns'])['columns'];

        $this->assertSame(['type' => 'integer', 'readable' => true, 'writable' => false, 'operators' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'notIn', 'between', 'null', 'notNull']], $columns['id']);
        $this->assertSame(['eq', 'contains', 'null', 'notNull'], $columns['email']['operators']);
        $this->assertTrue($columns['first_name']['writable']);
        $this->assertArrayNotHasKey('password', $columns);
        $this->assertArrayNotHasKey('internal_score', $columns);
        $this->assertArrayNotHasKey('is_admin', $columns);
    }

    public function test_narrowed_permissions_narrow_the_metadata(): void
    {
        $rules = ['resources' => ['customers' => [
            'readable' => ['id', 'first_name', 'internal_score'],
            'writable' => ['first_name'],
            'actions' => ['read', 'update'],
            'relationships' => ['orders'],
            'methodCalls' => ['fullName'],
            'customActions' => [],
        ]]];

        $info = $this->describe('customers', ['form', 'endpoint', 'columns', 'defaultParameters'], $rules);

        $this->assertSame(['first_name'], array_keys($info['form']));
        $this->assertSame(['id', 'first_name', 'internal_score'], array_keys($info['columns']));
        $this->assertSame([
            'resource' => 'customers',
            'actions' => ['read', 'update'],
            'relationships' => ['orders'],
            'methodCalls' => ['fullName'],
            'customActions' => [],
        ], $info['endpoint']);
        $this->assertSame(['id', 'first_name', 'internal_score'], $info['defaultParameters']['columns']['allowed']);
    }

    public function test_default_parameters(): void
    {
        $parameters = $this->describe('products', ['defaultParameters'])['defaultParameters'];

        $this->assertSame(['type' => 'integer', 'default' => 1], $parameters['page']);
        $this->assertSame(['type' => 'integer', 'default' => 25, 'min' => 1, 'max' => 50], $parameters['perPage']);
        $this->assertContains('price', $parameters['orderBy']['allowed']);
    }

    public function test_the_endpoint_lists_capabilities(): void
    {
        $endpoint = $this->describe('customers', ['endpoint'])['endpoint'];

        $this->assertSame(['read', 'create', 'update', 'delete', 'restore'], $endpoint['actions']);
        $this->assertSame(['addresses', 'orders'], $endpoint['relationships']);
        $this->assertSame(['fullName', 'lifetime', 'orderCount'], $endpoint['methodCalls']);
        $this->assertSame(['archive', 'mergeDuplicates'], $endpoint['customActions']);
    }

    public function test_only_requested_sections_are_built(): void
    {
        $this->assertSame(['endpoint'], array_keys($this->describe('customers', ['endpoint'])));
        $this->assertSame([], $this->describe('customers', ['nonsense']));
    }

    // ------------------------------------------------------------- envelopes

    /** @param array<string, ResourceResult> $results */
    private function respond(array $results, ResponseMode|ResponseOptions $mode = ResponseMode::FullInfo, string $transport = InternalRequest::TRANSPORT_CONTEXT, ?Request $http = null): JsonResponse|Response
    {
        $context = $this->apiContext();
        $context->version = 'v1';
        $context->rateLimit = new RateLimitStatus(120, 117, Carbon::parse('2026-10-21 22:00:00', 'UTC'));
        $context->quota = new QuotaStatus(null, 4721);

        $options = $mode instanceof ResponseOptions ? $mode : new ResponseOptions($mode);

        return $this->app->make(ResponseFactory::class)->make($results, $options, $context, $transport, $http);
    }

    private function listResult(string $name = 'customers'): ResourceResult
    {
        return new ResourceResult($name, 'customers', true, 200, [['id' => 1, 'first_name' => 'Ada']], pagination: [
            'currentPage' => 2, 'perPage' => 2, 'totalItems' => 5, 'lastPage' => 3, 'previousPage' => 1, 'nextPage' => 3,
        ], kind: ResultKind::Records);
    }

    public function test_full_info_includes_everything(): void
    {
        $body = $this->respond(['customers' => $this->listResult()])->getData(true);

        $this->assertSame(200, $this->respond(['customers' => $this->listResult()])->getStatusCode());
        $customers = $body['results']['customers'];
        $this->assertTrue($customers['success']);
        $this->assertSame([['id' => 1, 'first_name' => 'Ada']], $customers['records']);
        $this->assertEqualsCanonicalizing(['pagination', 'form', 'endpoint', 'columns', 'defaultParameters'], array_keys($customers['info']));
        $this->assertSame(
            ['api' => ['version' => 'v1', 'deprecated' => false, 'supportEndsAt' => null],
                'rateLimit' => ['limit' => 120, 'remaining' => 117, 'resetAt' => '2026-10-21T22:00:00Z'],
                'quota' => ['limit' => null, 'used' => 4721, 'remaining' => null, 'resetAt' => null],
                'requestCount' => 1, 'defaultResponseMode' => 'fullInfo', 'responseMode' => 'fullInfo'],
            $body['info'],
        );
    }

    public function test_data_only_keeps_pagination_and_root_info(): void
    {
        $body = $this->respond(['customers' => $this->listResult()], ResponseMode::DataOnly)->getData(true);

        $this->assertSame(['pagination'], array_keys($body['results']['customers']['info']));
        $this->assertSame('dataOnly', $body['info']['responseMode']);
    }

    public function test_data_only_slim_omits_root_info(): void
    {
        $body = $this->respond(['customers' => $this->listResult()], ResponseMode::DataOnlySlim)->getData(true);

        $this->assertSame(['results'], array_keys($body));
        $this->assertSame(['pagination'], array_keys($body['results']['customers']['info']));
    }

    public function test_column_data_returns_metadata_without_records(): void
    {
        $result = new ResourceResult('customers', 'customers', true, 200, null, withData: false);
        $body = $this->respond(['customers' => $result], ResponseMode::ColumnData)->getData(true);

        $customers = $body['results']['customers'];
        $this->assertArrayNotHasKey('records', $customers);
        $this->assertEqualsCanonicalizing(['endpoint', 'columns', 'defaultParameters'], array_keys($customers['info']));
        $this->assertSame('columnData', $body['info']['responseMode']);
    }

    public function test_form_data_returns_only_the_form(): void
    {
        $result = new ResourceResult('customers', 'customers', true, 200, null, withData: false);
        $body = $this->respond(['customers' => $result], ResponseMode::FormData)->getData(true);

        $this->assertSame(['form'], array_keys($body['results']['customers']['info']));
    }

    public function test_response_meta_adds_sections_to_a_slim_response(): void
    {
        $options = ResponseOptions::fromInput('dataOnlySlim', 'form', ResponseMode::FullInfo);
        $body = $this->respond(['customers' => $this->listResult()], $options)->getData(true);

        $this->assertSame(['results'], array_keys($body));
        $this->assertEqualsCanonicalizing(['pagination', 'form'], array_keys($body['results']['customers']['info']));
    }

    public function test_context_pagination_uses_page_instructions(): void
    {
        $links = $this->respond(['customers' => $this->listResult()], ResponseMode::DataOnly)->getData(true)['results']['customers']['info']['pagination']['links'];

        $this->assertSame(['page' => 1, 'perPage' => 2], $links['first']);
        $this->assertSame(['page' => 1, 'perPage' => 2], $links['previous']);
        $this->assertSame(['page' => 3, 'perPage' => 2], $links['next']);
        $this->assertSame(['page' => 3, 'perPage' => 2], $links['last']);
    }

    public function test_rest_pagination_uses_urls_that_preserve_the_query(): void
    {
        $http = Request::create('https://example.com/api/v1/customers', 'GET', ['status' => 'active', 'page' => 2, 'perPage' => 2]);
        $result = new ResourceResult('customers', 'customers', true, 200, [], pagination: [
            'currentPage' => 1, 'perPage' => 2, 'totalItems' => 5, 'lastPage' => 3, 'previousPage' => null, 'nextPage' => 2,
        ], kind: ResultKind::Records);

        $links = $this->respond(['customers' => $result], ResponseMode::DataOnly, InternalRequest::TRANSPORT_REST, $http)->getData(true)['results']['customers']['info']['pagination']['links'];

        $this->assertNull($links['previous']);
        $this->assertSame('https://example.com/api/v1/customers?status=active&page=2&perPage=2', $links['next']);
        $this->assertSame('https://example.com/api/v1/customers?status=active&page=1&perPage=2', $links['first']);
        $this->assertSame('https://example.com/api/v1/customers?status=active&page=3&perPage=2', $links['last']);
    }

    public function test_a_failed_rest_request_is_a_plain_error_body(): void
    {
        $failed = new ResourceResult('customers', 'customers', false, 422, errors: ['email' => ['Bad.']]);

        $response = $this->respond(['customers' => $failed], ResponseMode::FullInfo, InternalRequest::TRANSPORT_REST);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['errors' => ['email' => ['Bad.']]], $response->getData(true));
    }

    public function test_a_failed_context_request_stays_inside_its_resource_entry(): void
    {
        $failed = new ResourceResult('customers', 'customers', false, 422, errors: ['email' => ['Bad.']]);

        $response = $this->respond(['customers' => $failed]);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertFalse($body['results']['customers']['success']);
        $this->assertSame(['email' => ['Bad.']], $body['results']['customers']['errors']);
        $this->assertArrayNotHasKey('record', $body['results']['customers']);
        $this->assertArrayNotHasKey('info', $body['results']['customers']);
    }

    public function test_bulk_summaries_are_part_of_the_resource_info(): void
    {
        $bulk = new ResourceResult('customers', 'customers', false, 200, [['index' => 0, 'success' => true]], summary: ['total' => 2, 'successful' => 1, 'failed' => 1, 'allOrNothing' => false], kind: ResultKind::Records);

        $body = $this->respond(['customers' => $bulk], ResponseMode::DataOnly, InternalRequest::TRANSPORT_REST)->getData(true);

        $this->assertSame(['total' => 2, 'successful' => 1, 'failed' => 1, 'allOrNothing' => false], $body['results']['customers']['info']);
        $this->assertFalse($body['results']['customers']['success']);
    }

    public function test_status_codes_follow_the_results(): void
    {
        $factory = $this->app->make(ResponseFactory::class);
        $ok = new ResourceResult('a', 'customers', true, 200, []);
        $created = new ResourceResult('b', 'customers', true, 201, []);
        $notFound = new ResourceResult('c', 'customers', false, 404, errors: ['x' => ['y']]);
        $invalid = new ResourceResult('d', 'customers', false, 422, errors: ['x' => ['y']]);

        $this->assertSame(200, $factory->status(['a' => $ok]));
        $this->assertSame(201, $factory->status(['b' => $created]));
        $this->assertSame(201, $factory->status(['a' => $ok, 'b' => $created]));
        $this->assertSame(404, $factory->status(['c' => $notFound]));
        $this->assertSame(404, $factory->status(['c' => $notFound, 'd' => $invalid]), 'when everything fails the first failure decides');
        $this->assertSame(200, $factory->status(['a' => $ok, 'd' => $invalid]), 'partial success is a 200 with per-request results');
    }

    public function test_no_content_responses_have_no_body(): void
    {
        $result = new ResourceResult('customers', 'customers', true, 204, ['id' => 1, 'deleted' => true], noContent: true);

        $response = $this->respond(['customers' => $result], ResponseMode::FullInfo, InternalRequest::TRANSPORT_REST);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function test_deprecated_versions_are_reported_in_the_body(): void
    {
        config()->set('core-api.versions.v1', ['deprecated' => true, 'support_ends_at' => '2027-06-01']);

        $info = $this->respond(['customers' => $this->listResult()], ResponseMode::DataOnly)->getData(true)['info']['api'];

        $this->assertSame(['version' => 'v1', 'deprecated' => true, 'supportEndsAt' => '2027-06-01'], $info);
    }

    // ------------------------------------------------------- schema inspector

    public function test_the_schema_inspector_maps_database_types(): void
    {
        $columns = $this->app->make(SchemaInspector::class)->columns(new Customer);

        $this->assertSame('integer', $columns['id']->type->value);
        $this->assertTrue($columns['id']->autoIncrement);
        $this->assertSame('string', $columns['first_name']->type->value);
        $this->assertSame(100, $columns['first_name']->length);
        $this->assertSame('boolean', $columns['active']->type->value);
        $this->assertSame('numeric', $columns['lifetime_value']->type->value);
        $this->assertSame('datetime', $columns['last_order_at']->type->value);
        $this->assertSame('text', $columns['notes']->type->value);
        $this->assertTrue($columns['email']->nullable);
        $this->assertTrue($columns['status']->hasDefault);
        $this->assertSame(2, $columns['state']->length);
    }

    public function test_the_schema_inspector_caches_per_table(): void
    {
        $inspector = $this->app->make(SchemaInspector::class);

        $this->assertSame($inspector->columns(new Customer), $inspector->columns(new Customer));

        $inspector->flush();
        $this->assertArrayHasKey('id', $inspector->columns(new Customer));
    }
}
