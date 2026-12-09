<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Closure;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Auth\QuotaManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Daily/monthly request quotas: min(config, permission group, token). Default is unlimited. */
class EnforceQuota
{
    public function __construct(private readonly QuotaManager $quotas) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = ApiContext::for($request);

        if ($context->permissions !== null) {
            $context->quota = $this->quotas->consume(
                $context->limiterKey(),
                $context->permissions->quotaDaily(),
                $context->permissions->quotaMonthly(),
            );
        }

        return $next($request);
    }
}
