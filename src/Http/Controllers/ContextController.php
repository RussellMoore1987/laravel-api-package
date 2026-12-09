<?php

namespace CoreIntegration\LaravelApi\Http\Controllers;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Execution\RequestExecutor;
use CoreIntegration\LaravelApi\Parsing\RequestBody;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\ResponseFactory;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** POST /context: many named requests, shared engine. */
class ContextController extends Controller
{
    public function __construct(
        private readonly RequestBody $body,
        private readonly RequestExecutor $executor,
        private readonly ResponseFactory $responses,
        private readonly ApiConfig $config,
    ) {}

    public function __invoke(Request $request): JsonResponse|Response
    {
        $body = $this->body->decode($request);
        $requests = $body['requests'] ?? null;

        if (! is_array($requests)) {
            throw BadRequestException::because('requests', 'The body must contain a "requests" object.');
        }

        $atomic = filter_var($body['atomic'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($atomic === null) {
            throw BadRequestException::because('atomic', 'The atomic option must be a boolean.');
        }

        $options = ResponseOptions::fromInput(
            $body['responseMode'] ?? null,
            $body['responseMeta'] ?? null,
            ResponseMode::tryFrom((string) $this->config->get('default_response_mode', 'fullInfo')) ?? ResponseMode::FullInfo,
        );

        $context = ApiContext::for($request);
        $results = $this->executor->run($requests, $context, InternalRequest::TRANSPORT_CONTEXT, $options, $atomic);

        return $this->responses->make($results, $options, $context, InternalRequest::TRANSPORT_CONTEXT, $request);
    }
}
