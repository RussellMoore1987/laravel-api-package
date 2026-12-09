<?php

namespace CoreIntegration\LaravelApi\Execution;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Parsing\RequestNormalizer;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Response\ResponseOptions;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Runs one or many named requests: dependency graph, references, atomic transactions, partial success.
 * REST calls use it with a single request, so both transports share exactly one execution path.
 */
class RequestExecutor
{
    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/';

    private const ROLLED_BACK = 'Rolled back because another request in the atomic transaction failed.';

    public function __construct(
        private readonly RequestNormalizer $normalizer,
        private readonly ReferenceResolver $references,
        private readonly ComplexityCalculator $complexity,
        private readonly QueryEngine $engine,
        private readonly DatabaseManager $db,
        private readonly ApiConfig $config,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $requests  request name => raw properties
     * @return array<string, ResourceResult> in declaration order
     *
     * @throws ApiException for problems that make the whole call invalid (shape, unknown references, cycles)
     */
    public function run(array $requests, ApiContext $api, string $transport, ResponseOptions $options, bool $atomic = false): array
    {
        $this->assertShape($requests);

        $order = $this->executionOrder($this->dependencies($requests, $transport));
        $results = [];
        $failure = null;
        $complexity = 0;

        if ($atomic) {
            $this->db->connection()->beginTransaction();
        }

        try {
            foreach ($order as $name) {
                $result = $this->runOne($name, $requests[$name], $results, $api, $transport, $options, $complexity);
                $results[$name] = $result;

                if (! $result->success && $atomic) {
                    $failure = $result;
                    break;
                }
            }
        } catch (Throwable $exception) {
            if ($atomic) {
                $this->db->connection()->rollBack();
            }

            throw $exception;
        }

        if ($atomic) {
            $failure === null ? $this->db->connection()->commit() : $this->db->connection()->rollBack();
        }

        if ($failure !== null) {
            $api->audit->markFailedFrom(0);
            $results = $this->markRolledBack($results, $failure, array_keys($requests), $requests);
        }

        return $this->inDeclarationOrder($results, array_keys($requests));
    }

    /** @param  array<string, array<string, mixed>>  $requests */
    private function assertShape(array $requests): void
    {
        $max = $this->config->int('limits.max_context_requests', 25);

        if ($requests === []) {
            throw ValidationFailedException::because('requests', 'At least one request is required.');
        }

        if (count($requests) > $max) {
            throw ValidationFailedException::because('requests', "A call may contain at most {$max} requests.");
        }

        foreach ($requests as $name => $raw) {
            if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw BadRequestException::because('requests', 'Request names must start with a letter and contain only letters, numbers and underscores.');
            }

            if (! is_array($raw)) {
                throw BadRequestException::because('requests', "The request '{$name}' must be an object.");
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $requests
     * @return array<string, list<string>>
     */
    private function dependencies(array $requests, string $transport): array
    {
        $graph = [];

        foreach ($requests as $name => $raw) {
            $dependencies = $transport === InternalRequest::TRANSPORT_CONTEXT ? $this->references->dependencies($raw) : [];

            foreach ($dependencies as $dependency) {
                if (! array_key_exists($dependency, $requests)) {
                    throw ValidationFailedException::because('requests', "The request '{$name}' references unknown request '{$dependency}'.");
                }
            }

            $graph[$name] = $dependencies;
        }

        return $graph;
    }

    /**
     * @param  array<string, list<string>>  $graph
     * @return list<string>
     */
    private function executionOrder(array $graph): array
    {
        $order = [];
        $remaining = array_keys($graph);

        while ($remaining !== []) {
            $next = null;

            foreach ($remaining as $index => $name) {
                if (array_diff($graph[$name], $order) === []) {
                    $next = $index;
                    break;
                }
            }

            if ($next === null) {
                throw ValidationFailedException::because('requests', 'Circular request dependency detected.');
            }

            $order[] = $remaining[$next];
            unset($remaining[$next]);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, ResourceResult>  $results
     */
    private function runOne(string $name, array $raw, array $results, ApiContext $api, string $transport, ResponseOptions $options, int &$complexity): ResourceResult
    {
        $resource = is_string($raw['resource'] ?? null) ? $raw['resource'] : $name;

        try {
            foreach ($this->references->dependencies($raw) as $dependency) {
                if (! ($results[$dependency]->success ?? false)) {
                    throw ValidationFailedException::because('requests', "The request depends on '{$dependency}', which did not succeed.");
                }
            }

            if ($transport === InternalRequest::TRANSPORT_CONTEXT) {
                $raw = $this->references->resolve($raw, $results);
            }

            $request = $this->normalizer->normalize($name, $raw, $transport);
            $resource = $request->resource;

            $complexity += $this->complexity->score($request);

            if ($complexity > $this->config->int('limits.max_complexity', 500)) {
                throw ValidationFailedException::because('complexity', 'The call is too complex. Reduce the number of filters, includes or items.');
            }

            if (! $options->mode->returnsRecords()) {
                return $this->metadataOnly($request, $api);
            }

            return $this->engine->execute($request, $api);
        } catch (ApiException $exception) {
            return ResourceResult::failed($name, $resource, $exception);
        }
    }

    private function metadataOnly(InternalRequest $request, ApiContext $api): ResourceResult
    {
        if ($request->action !== Action::Read) {
            throw ValidationFailedException::because('responseMode', 'Metadata-only response modes only support read requests.');
        }

        $this->engine->context($request, $api);

        return new ResourceResult($request->name, $request->resource, true, 200, null, withData: false, action: Action::Read);
    }

    /**
     * @param  array<string, ResourceResult>  $results
     * @param  list<string>  $names
     * @param  array<string, array<string, mixed>>  $requests
     * @return array<string, ResourceResult>
     */
    private function markRolledBack(array $results, ResourceResult $culprit, array $names, array $requests): array
    {
        foreach ($names as $name) {
            $existing = $results[$name] ?? null;

            if ($existing === $culprit) {
                continue;
            }

            $resource = $existing->resource ?? (is_string($requests[$name]['resource'] ?? null) ? $requests[$name]['resource'] : $name);

            $results[$name] = new ResourceResult(
                $name,
                $resource,
                false,
                $culprit->status,
                errors: ['transaction' => [$existing === null ? 'Not executed because an earlier request in the atomic transaction failed.' : self::ROLLED_BACK]],
            );
        }

        return $results;
    }

    /**
     * @param  array<string, ResourceResult>  $results
     * @param  list<string>  $names
     * @return array<string, ResourceResult>
     */
    private function inDeclarationOrder(array $results, array $names): array
    {
        $ordered = [];

        foreach ($names as $name) {
            $ordered[$name] = $results[$name];
        }

        return $ordered;
    }
}
