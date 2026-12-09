<?php

namespace CoreIntegration\LaravelApi\Query;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Converts models to arrays containing only what the caller may read. */
class RecordSerializer
{
    public function __construct(private readonly MethodCallInvoker $methods) {}

    /**
     * A single record as returned by write actions: every column the caller may read.
     *
     * @return array<string, mixed>
     */
    public function present(Model $model, ResourceContext $resource): array
    {
        return $this->serialize($model, $resource, $resource->permission->readable);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<IncludePlan>  $plans
     * @param  list<string>  $methodCalls
     * @return array<string, mixed>
     */
    public function serialize(Model $model, ResourceContext $resource, array $columns, array $plans = [], array $methodCalls = []): array
    {
        $attributes = $model->makeVisible($columns)->attributesToArray();

        $row = [];
        foreach ($columns as $column) {
            $row[$column] = $attributes[$column] ?? null;
        }

        foreach ($methodCalls as $name) {
            $row[$name] = $this->methods->call($resource->definition, $name, $model);
        }

        foreach ($plans as $plan) {
            $row[$plan->name] = $this->serializeRelation($model, $plan);
        }

        return $row;
    }

    /** @return array<string, mixed>|list<array<string, mixed>>|null */
    private function serializeRelation(Model $model, IncludePlan $plan): ?array
    {
        $related = $model->getRelation($plan->name);

        if ($related instanceof Collection) {
            return $related->map(fn (Model $item) => $this->serialize($item, $plan->related, $plan->columns, $plan->children))->values()->all();
        }

        return $related instanceof Model
            ? $this->serialize($related, $plan->related, $plan->columns, $plan->children)
            : null;
    }
}
