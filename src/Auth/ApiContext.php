<?php

namespace CoreIntegration\LaravelApi\Auth;

use CoreIntegration\LaravelApi\Audit\AuditCollector;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** Mutable per-HTTP-request state shared by the package middleware and controllers. */
class ApiContext
{
    public const ATTRIBUTE = 'core-api.context';

    public ?Actor $actor = null;

    public ?EffectivePermissions $permissions = null;

    public ?PersonalAccessToken $token = null;

    public ?int $apiClientId = null;

    public int|string|null $userId = null;

    public ?int $permissionGroupId = null;

    public ?RateLimitStatus $rateLimit = null;

    public ?QuotaStatus $quota = null;

    public string $version = 'v1';

    public readonly AuditCollector $audit;

    public function __construct()
    {
        $this->audit = new AuditCollector;
    }

    public static function for(Request $request): self
    {
        $context = $request->attributes->get(self::ATTRIBUTE);

        if (! $context instanceof self) {
            $context = new self;
            $request->attributes->set(self::ATTRIBUTE, $context);
        }

        return $context;
    }

    public function isAuthenticated(): bool
    {
        return $this->actor !== null && $this->permissions !== null;
    }

    /** The key under which rate limits and quotas are tracked: the token when present, else the actor. */
    public function limiterKey(): string
    {
        return $this->token !== null ? 'token:'.$this->token->getKey() : ($this->actor?->key() ?? 'anonymous');
    }
}
