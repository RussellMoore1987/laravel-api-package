<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Auth\ResourcePermission;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;

/** A resource together with what the current caller may do with it. */
final readonly class ResourceContext
{
    public function __construct(
        public ResourceDefinition $definition,
        public ResourcePermission $permission,
    ) {}

    /** The columns a caller may see when no explicit selection is requested. */
    public function defaultColumns(): array
    {
        return $this->permission->readable;
    }
}
