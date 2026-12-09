<?php

namespace CoreIntegration\LaravelApi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Package-owned settings that complement a Sanctum personal access token.
 *
 * @property int $id
 * @property int $token_id
 * @property array<string, mixed>|null $restrictions
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expiry_notified_at
 */
class ApiTokenSetting extends Model
{
    protected $table = 'core_api_token_settings';

    protected $fillable = ['token_id', 'restrictions', 'revoked_at', 'rotated_from_token_id', 'expiry_notified_at'];

    protected function casts(): array
    {
        return [
            'restrictions' => 'array',
            'revoked_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
        ];
    }
}
