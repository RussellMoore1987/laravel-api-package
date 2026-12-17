<?php

namespace CoreIntegration\LaravelApi\Response;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Http\Json;
use CoreIntegration\LaravelApi\Query\ResourceResolver;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Assembles the JSON envelope shared by REST and Context responses. */
class ResponseFactory
{
    public function __construct(
        private readonly MetadataBuilder $metadata,
        private readonly ResourceResolver $resolver,
        private readonly ApiConfig $config,
    ) {}

    /** @param  array<string, ResourceResult>  $results */
    public function make(array $results, ResponseOptions $options, ApiContext $api, string $transport, ?Request $http = null): JsonResponse|Response
    {
        $status = $this->status($results);
        $only = count($results) === 1 ? reset($results) : null;

        if ($only !== null && $only->success && $only->noContent) {
            return response()->noContent();
        }

        // REST reports a failed single operation as a plain {"errors": ...} body.
        if ($transport === InternalRequest::TRANSPORT_REST && $only !== null && ! $only->success && $only->summary === null) {
            return Json::response(['errors' => $only->errors], $only->status);
        }

        $body = ['results' => []];

        foreach ($results as $name => $result) {
            $body['results'][$name] = $this->resourceEntry($result, $options, $api, $transport, $http);
        }

        if ($options->mode->includesRootInfo()) {
            $body['info'] = $this->rootInfo(count($results), $options, $api);
        }

        return Json::response($body, $status);
    }

    /** @param  array<string, ResourceResult>  $results */
    public function status(array $results): int
    {
        $successes = array_filter($results, fn (ResourceResult $r) => $r->success);
        $failures = array_filter($results, fn (ResourceResult $r) => ! $r->success);

        if ($failures === []) {
            $statuses = array_map(fn (ResourceResult $r) => $r->status, $results);

            return in_array(201, $statuses, true) ? 201 : (count($results) === 1 ? (int) reset($statuses) : 200);
        }

        if ($successes === []) {
            return (int) reset($failures)->status;
        }

        return 200;
    }

    /** @return array<string, mixed> */
    private function resourceEntry(ResourceResult $result, ResponseOptions $options, ApiContext $api, string $transport, ?Request $http): array
    {
        $entry = ['success' => $result->success];

        if ($result->summary !== null) {
            $entry[$result->kind->value] = $result->data;
        } elseif (! $result->success) {
            $entry['errors'] = $result->errors;
        } elseif ($result->withData) {
            $entry[$result->kind->value] = $result->data;
        }

        $info = [];

        if ($result->success && $result->pagination !== null) {
            $info['pagination'] = $result->pagination + ['links' => $this->links($result->pagination, $transport, $http)];
        }

        $sections = $options->sections();

        if ($result->success && $sections !== []) {
            $info = [...$info, ...$this->metadata->describe($this->resolver->resolve($result->resource, $api), $sections)];
        }

        if ($result->summary !== null) {
            $info = [...$info, ...$result->summary];
        }

        if ($info !== []) {
            $entry['info'] = $info;
        }

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $pagination
     * @return array<string, mixed>
     */
    private function links(array $pagination, string $transport, ?Request $http): array
    {
        $perPage = $pagination['perPage'];
        $pages = [
            'first' => 1,
            'previous' => $pagination['previousPage'],
            'next' => $pagination['nextPage'],
            'last' => $pagination['lastPage'],
        ];

        if ($transport === InternalRequest::TRANSPORT_REST && $http !== null) {
            return array_map(
                fn (?int $page) => $page === null ? null : $http->url().'?'.http_build_query([...$http->query(), 'page' => $page, 'perPage' => $perPage]),
                $pages,
            );
        }

        return array_map(fn (?int $page) => $page === null ? null : ['page' => $page, 'perPage' => $perPage], $pages);
    }

    /** @return array<string, mixed> */
    private function rootInfo(int $requestCount, ResponseOptions $options, ApiContext $api): array
    {
        $version = $api->version;
        $versionConfig = (array) $this->config->get("versions.{$version}", []);

        $info = [
            'api' => [
                'version' => $version,
                'deprecated' => (bool) ($versionConfig['deprecated'] ?? false),
                'supportEndsAt' => $versionConfig['support_ends_at'] ?? null,
            ],
        ];

        if ($api->rateLimit !== null) {
            $info['rateLimit'] = $api->rateLimit->toArray();
        }

        if ($api->quota !== null) {
            $info['quota'] = $api->quota->toArray();
        }

        return [
            ...$info,
            'requestCount' => $requestCount,
            'defaultResponseMode' => $this->config->get('default_response_mode', 'fullInfo'),
            'responseMode' => $options->mode->value,
        ];
    }
}
