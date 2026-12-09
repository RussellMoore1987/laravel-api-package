<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\IncludeSpec;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Database\Eloquent\Relations\Relation;

/** Validates include requests against exposure and depth limits, and turns them into eager-load constraints. */
class IncludePlanner
{
    public function __construct(
        private readonly ResourceResolver $resolver,
        private readonly RelationInspector $relations,
        private readonly FilterApplier $filters,
        private readonly OrderApplier $order,
        private readonly ApiConfig $config,
    ) {}

    /**
     * @param  list<IncludeSpec>  $specs
     * @return list<IncludePlan>
     */
    public function plan(ResourceContext $root, array $specs, ApiContext $api): array
    {
        if ($specs === []) {
            return [];
        }

        $total = array_sum(array_map(fn (IncludeSpec $s) => $s->count(), $specs));

        if ($total > $this->config->int('limits.max_includes', 20)) {
            throw ValidationFailedException::because('include', 'Too many relationships were requested.');
        }

        $maxDepth = $root->permission->maxRelationshipDepth;

        foreach ($specs as $spec) {
            if ($spec->depth() > $maxDepth) {
                throw ValidationFailedException::because('include', "Relationships may be nested at most {$maxDepth} levels deep.");
            }
        }

        return $this->buildLevel($root, $specs, $api);
    }

    /**
     * @param  list<IncludePlan>  $plans
     * @return array<string, \Closure>
     */
    public function eagerLoads(array $plans, ApiContext $api): array
    {
        $loads = [];

        foreach ($plans as $plan) {
            $loads[$plan->name] = function (Relation $relation) use ($plan, $api) {
                $builder = $relation->getQuery();
                $definition = $plan->related->definition;

                $this->filters->apply($builder, $plan->related->permission->constraints, $plan->related, $api, true);
                $this->filters->apply($builder, $plan->filters, $plan->related, $api);
                $builder->select(array_map(fn (string $c) => $definition->qualify($c), $plan->select));
                $this->order->apply($builder, $plan->orderBy, $plan->related);

                if ($plan->children !== []) {
                    $builder->with($this->eagerLoads($plan->children, $api));
                }
            };
        }

        return $loads;
    }

    /**
     * @param  list<IncludeSpec>  $specs
     * @return list<IncludePlan>
     */
    private function buildLevel(ResourceContext $parent, array $specs, ApiContext $api): array
    {
        $plans = [];

        foreach ($specs as $spec) {
            [$related, $relation] = $this->resolver->related($parent, $spec->name, $api);

            $columns = $spec->columns ?? $related->permission->readable;

            foreach ($columns as $column) {
                if (! $related->permission->canRead($column)) {
                    throw ValidationFailedException::because('include', "The column '{$column}' is not available on the relationship '{$spec->name}'.");
                }
            }

            $this->order->validate($spec->orderBy, $related, 'include');
            $this->filters->apply($related->definition->newQuery(), $spec->filters, $related, $api);

            $children = $this->buildLevel($related, $spec->children, $api);
            $childKeys = array_merge([], ...array_map(fn (IncludePlan $c) => $c->parentKeys, $children));

            $plans[] = new IncludePlan(
                name: $spec->name,
                related: $related,
                columns: $columns,
                select: array_values(array_unique([...$columns, ...$this->relations->relatedKeys($relation), ...$childKeys])),
                parentKeys: $this->relations->parentKeys($relation),
                filters: $spec->filters,
                orderBy: $spec->orderBy,
                children: $children,
            );
        }

        return $plans;
    }
}
