<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Parsing\RequestBody;
use CoreIntegration\LaravelApi\Parsing\RestRequestParser;
use CoreIntegration\LaravelApi\Tests\Support\Factory;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class RestRequestParserTest extends TestCase
{
    private function parser(): RestRequestParser
    {
        return new RestRequestParser(new RequestBody);
    }

    /** @param array<string, mixed> $query */
    private function get(array $query): Request
    {
        return Request::create('/api/v1/customers', 'GET', $query);
    }

    public function test_controls_are_kept_and_other_parameters_become_filters(): void
    {
        $raw = $this->parser()->read($this->get(['status' => 'active', 'state' => 'UT', 'page' => '2', 'perPage' => '50', 'columns' => 'id,email']));

        $this->assertSame('2', $raw['page']);
        $this->assertSame('id,email', $raw['columns']);
        $this->assertSame(['status' => 'active', 'state' => 'UT'], $raw['filter']);
    }

    public function test_context_only_names_are_plain_column_filters_in_rest(): void
    {
        $raw = $this->parser()->read($this->get(['id' => '5', 'action' => 'delete', 'data' => 'x', 'resource' => 'other']));

        $this->assertArrayNotHasKey('id', $raw);
        $this->assertArrayNotHasKey('action', $raw);
        $this->assertSame(['id' => '5', 'action' => 'delete', 'data' => 'x', 'resource' => 'other'], $raw['filter']);
    }

    public function test_explicit_filter_parameters_override_shorthand_for_the_same_column(): void
    {
        $raw = $this->parser()->read($this->get(['page' => 'x', 'filter' => ['page' => 'home']]));

        $this->assertSame('x', $raw['page']);
        $this->assertSame('home', $raw['filter']['page']);
    }

    public function test_the_route_id_becomes_a_direct_lookup(): void
    {
        $raw = $this->parser()->read($this->get(['id' => '9']), '123');

        $this->assertSame('123', $raw['id']);
        $this->assertSame(['id' => '9'], $raw['filter']);
    }

    public function test_response_controls_are_not_part_of_the_request(): void
    {
        $request = $this->get(['responseMode' => 'dataOnly', 'responseMeta' => 'form']);
        $raw = $this->parser()->read($request);

        $this->assertSame([], $raw['filter']);
        $this->assertSame(['responseMode' => 'dataOnly', 'responseMeta' => 'form'], $this->parser()->responseOptions($request));
        $this->assertSame([], $this->parser()->responseOptions($this->get([])));
    }

    public function test_the_filters_parameter_accepts_json(): void
    {
        $json = json_encode(['or' => [['state' => 'UT'], ['state' => 'ID']]]);
        $raw = $this->parser()->read($this->get(['filters' => $json]));

        $this->assertSame(['or' => [['state' => 'UT'], ['state' => 'ID']]], $raw['filters']);
    }

    public function test_invalid_filter_json_is_a_bad_request(): void
    {
        $this->expectException(BadRequestException::class);

        $this->parser()->read($this->get(['filters' => '{not json']));
    }

    public function test_non_object_filter_json_is_a_bad_request(): void
    {
        $this->expectException(BadRequestException::class);

        $this->parser()->read($this->get(['filters' => '"text"']));
    }

    public function test_the_filter_parameter_must_be_an_object(): void
    {
        $this->expectException(BadRequestException::class);

        $this->parser()->read($this->get(['filter' => 'status=active']));
    }

    public function test_bracket_notation_for_relationships_and_where_has(): void
    {
        $raw = $this->parser()->read($this->get([
            'include' => 'orders',
            'relationships' => ['orders' => ['status' => 'open', 'columns' => 'id']],
            'whereHas' => ['orders' => ['status' => 'open', 'count' => '2::gte']],
        ]));

        $this->assertSame('open', $raw['relationships']['orders']['status']);
        $this->assertSame('2::gte', $raw['whereHas']['orders']['count']);

        $request = Factory::normalizer()->normalize('customers', $raw);
        $this->assertSame('orders', $request->includes[0]->name);
        $this->assertSame(2, $request->filters->nodes[0]->count);
    }

    public function test_json_bodies_are_decoded_for_writes(): void
    {
        $request = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"first_name":"John","tags":[1,2]}');
        $raw = $this->parser()->write($request, Action::Create);

        $this->assertSame('create', $raw['action']);
        $this->assertSame(['first_name' => 'John', 'tags' => [1, 2]], $raw['data']);
    }

    public function test_json_is_detected_without_a_content_type(): void
    {
        $raw = $this->parser()->write(Request::create('/x', 'POST', [], [], [], [], '{"a":1}'), Action::Create);

        $this->assertSame(['a' => 1], $raw['data']);
    }

    public function test_form_bodies_are_accepted(): void
    {
        $raw = $this->parser()->write(Request::create('/x', 'POST', ['a' => '1']), Action::Create);

        $this->assertSame(['a' => '1'], $raw['data']);
    }

    public function test_malformed_json_is_a_bad_request(): void
    {
        $this->expectException(BadRequestException::class);

        $this->parser()->write(Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":'), Action::Create);
    }

    public function test_scalar_json_is_a_bad_request(): void
    {
        $this->expectException(BadRequestException::class);

        $this->parser()->write(Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '"text"'), Action::Create);
    }

    public function test_update_delete_restore_and_custom_shapes(): void
    {
        $body = Request::create('/x', 'PATCH', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"email":"a@b.c"}');

        $this->assertSame(['action' => 'update', 'id' => '5', 'data' => ['email' => 'a@b.c']], $this->parser()->write($body, Action::Update, '5'));
        $this->assertSame(['action' => 'update', 'replace' => true, 'id' => '5', 'data' => ['email' => 'a@b.c']], $this->parser()->write($body, Action::Update, '5', replace: true));
        $this->assertSame(['action' => 'delete', 'id' => '5'], $this->parser()->write($body, Action::Delete, '5'));
        $this->assertSame(['action' => 'restore', 'id' => '5'], $this->parser()->write($body, Action::Restore, '5'));

        $custom = $this->parser()->write($body, Action::Custom, '5', 'archive');
        $this->assertSame('archive', $custom['customAction']);
        $this->assertSame(['email' => 'a@b.c'], $custom['data']);
    }

    public function test_bulk_bodies_only_forward_known_properties(): void
    {
        $body = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"allOrNothing":false,"data":[{"a":1}],"id":99,"resource":"x"}');
        $raw = $this->parser()->bulk($body, Action::Create);

        $this->assertSame(['action' => 'create', 'bulk' => true, 'allOrNothing' => false, 'data' => [['a' => 1]]], $raw);

        $delete = Request::create('/x', 'DELETE', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"ids":[1,2]}');
        $this->assertSame(['action' => 'delete', 'bulk' => true, 'ids' => [1, 2]], $this->parser()->bulk($delete, Action::Delete));
    }
}
