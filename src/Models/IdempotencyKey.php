<?php

namespace CoreIntegration\LaravelApi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $scope
 * @property string $key
 * @property string $fingerprint
 * @property string $state
 * @property int|null $response_status
 * @property string|null $response_body
 * @property Carbon $expires_at
 */
class IdempotencyKey extends Model
{
    public const STATE_PROCESSING = 'processing';

    public const STATE_COMPLETED = 'completed';

    protected $table = 'core_api_idempotency_keys';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
