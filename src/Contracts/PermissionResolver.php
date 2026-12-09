<?php

namespace CoreIntegration\LaravelApi\Contracts;

use CoreIntegration\LaravelApi\Auth\EffectivePermissions;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

/** Extension point: decides what an authenticated caller may do. */
interface PermissionResolver
{
    /**
     * @throws ForbiddenException when the caller has no API access at all
     */
    public function resolve(Authenticatable $subject, ?PersonalAccessToken $token): EffectivePermissions;
}
