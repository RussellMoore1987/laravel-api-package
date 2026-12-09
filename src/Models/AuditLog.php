<?php

namespace CoreIntegration\LaravelApi\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'core_api_audit_logs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'resources' => 'array',
            'operations' => 'array',
            'payload' => 'array',
            'requested_at' => 'datetime',
        ];
    }
}
