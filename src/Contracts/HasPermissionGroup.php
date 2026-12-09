<?php

namespace CoreIntegration\LaravelApi\Contracts;

use CoreIntegration\LaravelApi\Models\PermissionGroup;

/** Implement on a first-party user model so session-authenticated users receive a permission group. */
interface HasPermissionGroup
{
    public function apiPermissionGroup(): ?PermissionGroup;
}
