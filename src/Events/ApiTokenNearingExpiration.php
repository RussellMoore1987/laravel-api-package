<?php

namespace CoreIntegration\LaravelApi\Events;

use Laravel\Sanctum\PersonalAccessToken;

/** Dispatched by "core-api:tokens:notify-expiring". Listen to it to notify an administrator (never email the secret). */
final readonly class ApiTokenNearingExpiration
{
    public function __construct(public PersonalAccessToken $token) {}
}
