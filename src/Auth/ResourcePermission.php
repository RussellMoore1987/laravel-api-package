<?php

namespace CoreIntegration\LaravelApi\Auth;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;

/** The effective access of an actor to one resource (config maximum narrowed by group and token). */
final readonly class ResourcePermission
{
    /**
     * @param  list<Action>  $actions
     * @param  list<string>  $readable
     * @param  list<string>  $writable
     * @param  list<string>  $relationships
     * @param  list<string>  $methodCalls
     * @param  list<string>  $customActions
     */
    public function __construct(
        public string $resource,
        public array $actions,
        public array $readable,
        public array $writable,
        public array $relationships,
        public array $methodCalls,
        public array $customActions,
        public FilterGroup $constraints,
        public int $maxRelationshipDepth,
    ) {}

    public function allows(Action $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    public function canRead(string $field): bool
    {
        return in_array($field, $this->readable, true);
    }

    public function canWrite(string $field): bool
    {
        return in_array($field, $this->writable, true);
    }

    public function canInclude(string $relationship): bool
    {
        return in_array($relationship, $this->relationships, true);
    }
}
