<?php

namespace CoreIntegration\LaravelApi\Http\Controllers;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Execution\RequestExecutor;
use CoreIntegration\LaravelApi\Parsing\RestRequestParser;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\ResponseFactory;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** Conventional REST routes. Every route builds the same raw request a Context call would. */
class ResourceController extends Controller
{
    public function __construct(
        private readonly RestRequestParser $parser,
        private readonly RequestExecutor $executor,
        private readonly ResponseFactory $responses,
        private readonly ApiConfig $config,
    ) {}

    public function index(Request $request, string $version, string $resource): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->read($request));
    }

    public function show(Request $request, string $version, string $resource, string $id): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->read($request, $id));
    }

    public function store(Request $request, string $version, string $resource): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Create));
    }

    public function update(Request $request, string $version, string $resource, string $id): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Update, $id));
    }

    public function replace(Request $request, string $version, string $resource, string $id): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Update, $id, replace: true));
    }

    public function destroy(Request $request, string $version, string $resource, string $id): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Delete, $id));
    }

    public function restore(Request $request, string $version, string $resource, string $id): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Restore, $id));
    }

    public function recordAction(Request $request, string $version, string $resource, string $id, string $action): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Custom, $id, $action));
    }

    public function collectionAction(Request $request, string $version, string $resource, string $action): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->write($request, Action::Custom, null, $action));
    }

    public function bulkStore(Request $request, string $version, string $resource): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->bulk($request, Action::Create));
    }

    public function bulkUpdate(Request $request, string $version, string $resource): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->bulk($request, Action::Update));
    }

    public function bulkDestroy(Request $request, string $version, string $resource): JsonResponse|Response
    {
        return $this->respond($request, $resource, $this->parser->bulk($request, Action::Delete));
    }

    /** @param  array<string, mixed>  $raw */
    private function respond(Request $request, string $resource, array $raw): JsonResponse|Response
    {
        $options = $this->parser->responseOptions($request);
        $options = ResponseOptions::fromInput(
            $options['responseMode'] ?? null,
            $options['responseMeta'] ?? null,
            ResponseMode::tryFrom((string) $this->config->get('default_response_mode', 'fullInfo')) ?? ResponseMode::FullInfo,
        );

        $context = ApiContext::for($request);
        $results = $this->executor->run([$resource => $raw], $context, InternalRequest::TRANSPORT_REST, $options);

        return $this->responses->make($results, $options, $context, InternalRequest::TRANSPORT_REST, $request);
    }
}
