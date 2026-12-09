<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Support;

use CoreIntegration\LaravelApi\Auth\AccessRules;
use CoreIntegration\LaravelApi\Auth\Actor;
use CoreIntegration\LaravelApi\Auth\EffectivePermissions;
use CoreIntegration\LaravelApi\Contracts\PermissionResolver;
use CoreIntegration\LaravelApi\Parsing\FilterParser;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

/** A custom permission resolver: every authenticated caller may read orders only. */
class OrdersOnlyResolver implements PermissionResolver
{
    public function __construct(private readonly FilterParser $filters, private readonly ApiConfig $config) {}

    public function resolve(Authenticatable $subject, ?PersonalAccessToken $token): EffectivePermissions
    {
        return new EffectivePermissions(
            new Actor(Actor::TYPE_USER, $subject->getAuthIdentifier(), 'custom'),
            [AccessRules::fromArray(['resources' => ['orders' => ['actions' => ['read']]]])],
            $this->filters,
            $this->config,
        );
    }
}
