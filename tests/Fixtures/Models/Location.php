<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Models;

use CoreIntegration\LaravelApi\Contracts\ProvidesApiValidation;
use Illuminate\Database\Eloquent\Model;

class Location extends Model implements ProvidesApiValidation
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public static function apiValidationRules(string $action, ?Model $record = null): array
    {
        return $action === 'create'
            ? ['name' => ['required', 'string', 'min:3']]
            : ['name' => ['string', 'min:3']];
    }
}
