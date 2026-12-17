<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Query\IncludePlanner;
use CoreIntegration\LaravelApi\Query\OrderApplier;
use CoreIntegration\LaravelApi\Query\QueryScope;
use CoreIntegration\LaravelApi\Query\RecordSerializer;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Database\Eloquent\Model;

class ReadAction
{
    public function __construct(
        private readonly QueryScope $scope,
        private readonly IncludePlanner $includes,
        private readonly OrderApplier $order,
        private readonly RecordSerializer $serializer,
        private readonly ApiConfig $config,
    ) {}

    public function handle(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $permission = $resource->permission;
        $definition = $resource->definition;

        $columns = $request->columns ?? $permission->readable;

        foreach ($columns as $column) {
            if (! $permission->canRead($column)) {
                throw ValidationFailedException::because('columns', "The column '{$column}' is not available.");
            }
        }

        foreach ($request->methodCalls as $call) {
            if (! in_array($call, $permission->methodCalls, true)) {
                throw ValidationFailedException::because('methodCalls', "The method call '{$call}' is not available.");
            }
        }

        $this->order->validate($request->orderBy, $resource);
        $plans = $this->includes->plan($resource, $request->includes, $api);

        $query = $this->scope->build($resource, $api, $request->filters, $request->id, $request->trashed);

        $parentKeys = array_merge([], ...array_map(fn ($plan) => $plan->parentKeys, $plans));
        $select = array_values(array_unique([...$columns, $definition->primaryKey, ...$parentKeys]));

        // Method calls may read any attribute, so the model is hydrated fully; only readable columns are returned.
        $query->select($request->methodCalls !== []
            ? [$definition->table.'.*']
            : array_map(fn (string $column) => $definition->qualify($column), $select));

        if ($plans !== []) {
            $query->with($this->includes->eagerLoads($plans, $api));
        }

        $this->order->apply($query, $request->orderBy, $resource);

        $row = fn (Model $model) => $this->serializer->serialize($model, $resource, $columns, $plans, $request->methodCalls);

        if ($request->hasId()) {
            $model = $query->first() ?? throw NotFoundException::because('resource', 'The record was not found.');
            $api->audit->record($definition->name, Action::Read->value, [$request->id]);

            return new ResourceResult($request->name, $definition->name, true, 200, $row($model), action: Action::Read);
        }

        $api->audit->record($definition->name, Action::Read->value);

        if ($request->single) {
            $model = $query->first();

            return new ResourceResult($request->name, $definition->name, true, 200, $model === null ? null : $row($model), action: Action::Read);
        }

        $max = $definition->maxPerPage ?? $this->config->int('pagination.max_per_page', 100);

        if ($request->usesPaginator()) {
            $perPage = $request->perPage ?? $definition->defaultPerPage ?? $this->config->int('pagination.default_per_page', 25);
            $this->assertWithinMax('perPage', $perPage, $max);

            $paginator = $query->paginate($perPage, ['*'], 'page', $request->page ?? 1);

            return new ResourceResult(
                $request->name,
                $definition->name,
                true,
                200,
                $paginator->getCollection()->map($row)->values()->all(),
                pagination: ResourceResult::paginationOf($paginator),
                action: Action::Read,
                kind: ResultKind::Records,
            );
        }

        $limit = $request->limit ?? $definition->defaultPerPage ?? $this->config->int('pagination.default_per_page', 25);
        $this->assertWithinMax('limit', $limit, $max);

        $models = $query->limit($limit)->offset($request->offset ?? 0)->get();

        return new ResourceResult($request->name, $definition->name, true, 200, $models->map($row)->values()->all(), action: Action::Read, kind: ResultKind::Records);
    }

    private function assertWithinMax(string $key, int $value, int $max): void
    {
        if ($value > $max) {
            throw ValidationFailedException::because($key, "The {$key} may not be greater than {$max}.");
        }
    }
}
