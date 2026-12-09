<?php

namespace CoreIntegration\LaravelApi\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A non-human integration identity that owns API tokens and belongs to one permission group.
 *
 * @property int $id
 * @property string $name
 * @property int|null $permission_group_id
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 * @property PermissionGroup|null $permissionGroup
 */
class ApiClient extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'core_api_clients';

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'description', 'permission_group_id', 'created_by_type', 'created_by_id', 'is_active', 'metadata'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata' => 'array'];
    }

    /** @return BelongsTo<PermissionGroup, $this> */
    public function permissionGroup(): BelongsTo
    {
        return $this->belongsTo(PermissionGroup::class, 'permission_group_id');
    }
}
