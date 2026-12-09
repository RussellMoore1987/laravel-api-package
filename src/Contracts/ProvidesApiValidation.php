<?php

namespace CoreIntegration\LaravelApi\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Optional: models may add or override the API validation rules for write actions. */
interface ProvidesApiValidation
{
    /**
     * @param  string  $action  "create" or "update"
     * @return array<string, mixed> Laravel validation rules keyed by field
     */
    public static function apiValidationRules(string $action, ?Model $record = null): array;
}
