<?php

namespace CoreIntegration\LaravelApi\Auth;

use CoreIntegration\LaravelApi\Contracts\HasPermissionGroup;
use CoreIntegration\LaravelApi\Contracts\PermissionResolver;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\ApiTokenSetting;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use CoreIntegration\LaravelApi\Parsing\FilterParser;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

/** Default resolver: API clients (and users implementing HasPermissionGroup) are bound to a database permission group. */
class DatabasePermissionResolver implements PermissionResolver
{
    public function __construct(
        private readonly FilterParser $filters,
        private readonly ApiConfig $config,
    ) {}

    public function resolve(Authenticatable $subject, ?PersonalAccessToken $token): EffectivePermissions
    {
        if ($subject instanceof ApiClient) {
            if ($subject->getAttribute('is_active') === false) {
                throw ForbiddenException::because('authorization', 'This API client is disabled.');
            }

            $group = $subject->permissionGroup;
            $actor = new Actor(Actor::TYPE_CLIENT, $subject->getKey(), $subject->name, (array) ($subject->metadata ?? []));
        } elseif ($subject instanceof HasPermissionGroup) {
            $group = $subject->apiPermissionGroup();
            $attributes = $this->userAttributes($subject);
            $actor = new Actor(Actor::TYPE_USER, $subject->getAuthIdentifier(), (string) ($attributes['name'] ?? ''), $attributes);
        } else {
            throw ForbiddenException::because('authorization', 'This account has no API access.');
        }

        if (! $group instanceof PermissionGroup) {
            throw ForbiddenException::because('authorization', 'This account has no permission group.');
        }

        $layers = [AccessRules::fromArray($group->rules)];

        if ($token !== null) {
            $setting = ApiTokenSetting::query()->where('token_id', $token->getKey())->first();

            if ($setting !== null && $setting->restrictions !== null) {
                $layers[] = AccessRules::fromArray($setting->restrictions);
            }
        }

        return new EffectivePermissions($actor, $layers, $this->filters, $this->config, $group->getKey());
    }

    /** @return array<string, mixed> */
    private function userAttributes(Authenticatable $user): array
    {
        return method_exists($user, 'toArray') ? array_diff_key($user->toArray(), array_flip(['password', 'remember_token'])) : [];
    }
}
