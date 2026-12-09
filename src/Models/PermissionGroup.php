<?php

namespace CoreIntegration\LaravelApi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property array<string, mixed>|null $rules
 */
class PermissionGroup extends Model
{
    protected $table = 'core_api_permission_groups';

    protected $fillable = ['name', 'description', 'rules'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    /** @return HasMany<ApiClient, $this> */
    public function clients(): HasMany
    {
        return $this->hasMany(ApiClient::class, 'permission_group_id');
    }
}
