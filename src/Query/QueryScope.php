<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Builds the base query for a resource: permission constraints first, then the caller's own filters. */
class QueryScope
{
    public function __construct(private readonly FilterApplier $filters) {}

    /** @return Builder<Model> */
    public function build(ResourceContext $resource, ApiContext $api, ?FilterGroup $filters = null, mixed $id = null, ?string $trashed = null): Builder
    {
        $definition = $resource->definition;
        $query = $definition->newQuery();

        $this->filters->apply($query, $resource->permission->constraints, $resource, $api, true);

        if ($id !== null) {
            $query->where($definition->qualify($definition->primaryKey), $this->normalizeId($definition->newModel(), $id));
        }

        $this->applyTrashed($query, $resource, $trashed);

        if ($filters !== null) {
            $this->filters->apply($query, $filters, $resource, $api);
        }

        return $query;
    }

    /** Integer keys must be integers; otherwise MySQL would compare "1abc" as 1. */
    private function normalizeId(Model $model, mixed $id): int|string
    {
        if (! is_scalar($id)) {
            throw NotFoundException::because('resource', 'The record was not found.');
        }

        if ($model->getKeyType() === 'int') {
            if (! is_int($id) && preg_match('/^\d{1,18}$/', (string) $id) !== 1) {
                throw NotFoundException::because('resource', 'The record was not found.');
            }

            return (int) $id;
        }

        return (string) $id;
    }

    /** @param  Builder<Model>  $query */
    private function applyTrashed(Builder $query, ResourceContext $resource, ?string $trashed): void
    {
        if ($trashed === null) {
            return;
        }

        if (! $resource->definition->softDeletes) {
            throw ValidationFailedException::because('trashed', 'This resource does not support soft deletes.');
        }

        if (! $resource->permission->allows(Action::Restore)) {
            throw ForbiddenException::because('trashed', 'You do not have permission to see deleted records.');
        }

        // @phpstan-ignore-next-line SoftDeletes macros are only present on soft-deleting models
        $trashed === 'only' ? $query->onlyTrashed() : $query->withTrashed();
    }
}
