<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/** Resolves Eloquent relations by (already allow-listed) name and knows which key columns eager loading needs. */
class RelationInspector
{
    /**
     * @param  class-string<Model>  $modelClass
     * @return Relation<Model, Model, mixed>
     */
    public function inspect(string $modelClass, string $name): Relation
    {
        $unavailable = ValidationFailedException::because('include', "The relationship '{$name}' is not available.");

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || ! method_exists($modelClass, $name)) {
            throw $unavailable;
        }

        $relation = (new $modelClass)->{$name}();

        if (! $relation instanceof HasOneOrMany && ! $relation instanceof BelongsTo && ! $relation instanceof BelongsToMany) {
            throw $unavailable;
        }

        return $relation;
    }

    /**
     * Columns the parent query must select so the relation can be matched.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return list<string>
     */
    public function parentKeys(Relation $relation): array
    {
        return match (true) {
            $relation instanceof HasOneOrMany => [$relation->getLocalKeyName()],
            $relation instanceof BelongsTo => [$relation->getForeignKeyName()],
            $relation instanceof BelongsToMany => [$relation->getParentKeyName()],
            default => [],
        };
    }

    /**
     * Columns the related query must select so results can be matched back to parents.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return list<string>
     */
    public function relatedKeys(Relation $relation): array
    {
        $keys = match (true) {
            $relation instanceof HasOneOrMany => [$relation->getForeignKeyName()],
            $relation instanceof BelongsTo => [$relation->getOwnerKeyName()],
            $relation instanceof BelongsToMany => [$relation->getRelatedKeyName()],
            default => [],
        };

        return [...$keys, $relation->getRelated()->getKeyName()];
    }
}
