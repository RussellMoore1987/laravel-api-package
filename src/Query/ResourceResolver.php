<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Resources\ResourceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/** Resolves exposed resources and relationships for the current caller, failing closed. */
class ResourceResolver
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly RelationInspector $relations,
    ) {}

    public function resolve(string $name, ApiContext $api): ResourceContext
    {
        $definition = $this->registry->get($name);
        $permission = $api->permissions?->for($definition);

        if ($permission === null) {
            throw ForbiddenException::because('authorization', "You do not have permission to access the resource '{$name}'.");
        }

        return new ResourceContext($definition, $permission);
    }

    /**
     * @return array{0: ResourceContext, 1: Relation<Model, Model, mixed>}
     */
    public function related(ResourceContext $parent, string $relationship, ApiContext $api, bool $enforceExposure = true, string $errorKey = 'include'): array
    {
        if ($enforceExposure && ! $parent->permission->canInclude($relationship)) {
            throw ValidationFailedException::because($errorKey, "The relationship '{$relationship}' is not exposed for this resource.");
        }

        $relation = $this->relations->inspect($parent->definition->modelClass, $relationship);
        $relatedDefinition = $this->registry->forModel($relation->getRelated()::class);

        if ($relatedDefinition === null) {
            throw ValidationFailedException::because($errorKey, "The relationship '{$relationship}' is not exposed for this resource.");
        }

        $permission = $api->permissions?->for($relatedDefinition);

        if ($permission === null || ! $permission->allows(Action::Read)) {
            throw ForbiddenException::because($errorKey, "You do not have permission to read the related resource '{$relatedDefinition->name}'.");
        }

        return [new ResourceContext($relatedDefinition, $permission), $relation];
    }
}
