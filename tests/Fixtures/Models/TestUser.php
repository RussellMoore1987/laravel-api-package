<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Models;

use CoreIntegration\LaravelApi\Contracts\HasPermissionGroup;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** A first-party browser user that is assigned a permission group. */
class TestUser extends Authenticatable implements HasPermissionGroup
{
    use HasApiTokens;

    protected $table = 'test_users';

    protected $guarded = [];

    protected $hidden = ['password'];

    public function apiPermissionGroup(): ?PermissionGroup
    {
        return $this->permission_group_id ? PermissionGroup::query()->find($this->permission_group_id) : null;
    }
}
