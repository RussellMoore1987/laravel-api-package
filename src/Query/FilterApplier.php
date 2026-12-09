<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\Filter\FilterNode;
use CoreIntegration\LaravelApi\Request\Filter\RelationshipFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Validates a filter tree against the caller's exposure and applies it to an Eloquent builder.
 * "Trusted" trees (automatic permission constraints) skip exposure checks but are still bound as parameters.
 */
class FilterApplier
{
    private const LIKE_ESCAPE = '|';

    public function __construct(
        private readonly ValueCoercer $coercer,
        private readonly ResourceResolver $resolver,
    ) {}

    /** @param  Builder<Model>  $query */
    public function apply(Builder $query, FilterGroup $group, ResourceContext $resource, ApiContext $api, bool $trusted = false): void
    {
        if ($group->isEmpty()) {
            return;
        }

        $this->applyNode($query, $group, $resource, $api, $trusted, 'and');
    }

    /** @param  Builder<Model>  $query */
    private function applyNode(Builder $query, FilterNode $node, ResourceContext $resource, ApiContext $api, bool $trusted, string $boolean): void
    {
        match (true) {
            $node instanceof FilterGroup => $this->applyGroup($query, $node, $resource, $api, $trusted, $boolean),
            $node instanceof FilterCondition => $this->applyCondition($query, $node, $resource, $trusted, $boolean),
            $node instanceof RelationshipFilter => $this->applyRelationship($query, $node, $resource, $api, $trusted, $boolean),
            default => throw ValidationFailedException::because('filters', 'Unsupported filter node.'),
        };
    }

    /** @param  Builder<Model>  $query */
    private function applyGroup(Builder $query, FilterGroup $group, ResourceContext $resource, ApiContext $api, bool $trusted, string $boolean): void
    {
        if ($group->isEmpty()) {
            return;
        }

        $query->where(function (Builder $nested) use ($group, $resource, $api, $trusted) {
            foreach ($group->nodes as $index => $child) {
                $this->applyNode($nested, $child, $resource, $api, $trusted, $index === 0 ? 'and' : $group->boolean);
            }
        }, null, null, $boolean);
    }

    /** @param  Builder<Model>  $query */
    private function applyCondition(Builder $query, FilterCondition $condition, ResourceContext $resource, bool $trusted, string $boolean): void
    {
        $name = $condition->field;
        $field = $resource->definition->field($name);

        if (! $trusted) {
            if ($field === null || ! $resource->permission->canRead($name)) {
                throw ValidationFailedException::because($name, "The field '{$name}' cannot be used in filters.");
            }

            if (! $field->allows($condition->operator)) {
                throw ValidationFailedException::because($name, "The operator '{$condition->operator->value}' is not allowed for '{$name}'.");
            }
        }

        $value = $this->coercer->coerce($field->type ?? FieldType::String, $condition->operator, $condition->value, $name);
        $column = $resource->definition->qualify($name);

        match ($condition->operator) {
            Operator::Eq, Operator::Neq, Operator::Gt, Operator::Gte, Operator::Lt, Operator::Lte => $query->where($column, $condition->operator->sqlComparison(), $value, $boolean),
            Operator::In => $query->whereIn($column, $value, $boolean),
            Operator::NotIn => $query->whereNotIn($column, $value, $boolean),
            Operator::Between => $query->whereBetween($column, $value, $boolean),
            Operator::Like => $query->where($column, 'like', $value, $boolean),
            Operator::Null => $query->whereNull($column, $boolean),
            Operator::NotNull => $query->whereNotNull($column, $boolean),
            Operator::Contains => $this->applyLike($query, $column, '%'.$this->escapeLike($value).'%', $boolean),
            Operator::StartsWith => $this->applyLike($query, $column, $this->escapeLike($value).'%', $boolean),
            Operator::EndsWith => $this->applyLike($query, $column, '%'.$this->escapeLike($value), $boolean),
        };
    }

    /** @param  Builder<Model>  $query */
    private function applyLike(Builder $query, string $column, string $pattern, string $boolean): void
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);

        $query->whereRaw($wrapped." like ? escape '".self::LIKE_ESCAPE."'", [$pattern], $boolean);
    }

    private function escapeLike(string $value): string
    {
        return strtr($value, [self::LIKE_ESCAPE => self::LIKE_ESCAPE.self::LIKE_ESCAPE, '%' => self::LIKE_ESCAPE.'%', '_' => self::LIKE_ESCAPE.'_']);
    }

    /** @param  Builder<Model>  $query */
    private function applyRelationship(Builder $query, RelationshipFilter $filter, ResourceContext $resource, ApiContext $api, bool $trusted, string $boolean): void
    {
        [$related] = $this->resolver->related($resource, $filter->relationship, $api, ! $trusted, 'whereHas');

        $callback = function (Builder $sub) use ($filter, $related, $api) {
            $this->apply($sub, $related->permission->constraints, $related, $api, true);
            $this->apply($sub, $filter->where, $related, $api);
        };

        $query->has(
            $filter->relationship,
            $filter->countOperator?->sqlComparison() ?? '>=',
            $filter->count ?? 1,
            $boolean,
            $callback,
        );
    }
}
