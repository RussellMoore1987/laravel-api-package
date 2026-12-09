<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\OrderBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrderApplier
{
    /** @param  list<OrderBy>  $order */
    public function validate(array $order, ResourceContext $resource, string $errorKey = 'orderBy'): void
    {
        foreach ($order as $entry) {
            $field = $resource->definition->field($entry->field);

            if ($field === null || ! $field->sortable || ! $resource->permission->canRead($entry->field)) {
                throw ValidationFailedException::because($errorKey, "Results cannot be ordered by '{$entry->field}'.");
            }
        }
    }

    /**
     * Always ends with the primary key so pagination is deterministic.
     *
     * @param  Builder<Model>  $query
     * @param  list<OrderBy>  $order
     */
    public function apply(Builder $query, array $order, ResourceContext $resource): void
    {
        $definition = $resource->definition;

        foreach ($order as $entry) {
            $query->orderBy($definition->qualify($entry->field), $entry->direction);
        }

        $orderedByKey = array_filter($order, fn (OrderBy $o) => $o->field === $definition->primaryKey) !== [];

        if (! $orderedByKey) {
            $query->orderBy($definition->qualify($definition->primaryKey));
        }
    }
}
