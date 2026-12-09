<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Closure;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Contracts\PermissionResolver;
use CoreIntegration\LaravelApi\Exceptions\UnauthenticatedException;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\ApiTokenSetting;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Authenticates through Sanctum (session cookie or bearer token) and resolves the caller's effective permissions. */
class Authenticate
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly PermissionResolver $permissions,
        private readonly ApiConfig $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $subject = $this->auth->guard((string) $this->config->get('auth.guard', 'sanctum'))->user();

        if ($subject === null) {
            throw new UnauthenticatedException(['authentication' => ['Authentication is required.']], ['WWW-Authenticate' => 'Bearer']);
        }

        $token = method_exists($subject, 'currentAccessToken') ? $subject->currentAccessToken() : null;
        $token = $token instanceof PersonalAccessToken ? $token : null;

        if ($token !== null && ApiTokenSetting::query()->where('token_id', $token->getKey())->whereNotNull('revoked_at')->exists()) {
            throw new UnauthenticatedException(['authentication' => ['The token has been revoked.']], ['WWW-Authenticate' => 'Bearer']);
        }

        $permissions = $this->permissions->resolve($subject, $token);

        $context = ApiContext::for($request);
        $context->actor = $permissions->actor;
        $context->permissions = $permissions;
        $context->token = $token;
        $context->permissionGroupId = $permissions->permissionGroupId;

        if ($subject instanceof ApiClient) {
            $context->apiClientId = $subject->getKey();
        } else {
            $context->userId = $subject->getAuthIdentifier();
        }

        return $next($request);
    }
}
