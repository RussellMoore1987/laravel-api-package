<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Support;

use CoreIntegration\LaravelApi\Auth\EffectivePermissions;
use CoreIntegration\LaravelApi\Contracts\PermissionResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class ThrowingResolver implements PermissionResolver
{
    public function resolve(Authenticatable $subject, ?PersonalAccessToken $token): EffectivePermissions
    {
        throw new RuntimeException('SQLSTATE[HY000]: SECRET-DB-PASSWORD=hunter2 at /var/www/app/Secrets.php');
    }
}
