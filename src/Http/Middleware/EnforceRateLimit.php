<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Closure;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Auth\RateLimitStatus;
use CoreIntegration\LaravelApi\Exceptions\TooManyRequestsException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Per-minute rate limit: min(config default, permission group, token). */
class EnforceRateLimit
{
    private const WINDOW_SECONDS = 60;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = ApiContext::for($request);
        $limit = $context->permissions?->rateLimitPerMinute();

        if ($limit === null) {
            return $next($request);
        }

        $key = 'core-api:rate:'.sha1($context->limiterKey());

        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, $this->limiter->availableIn($key));
            $context->rateLimit = new RateLimitStatus($limit, 0, now()->addSeconds($retryAfter));

            throw new TooManyRequestsException(
                ['rateLimit' => ['The API rate limit has been exceeded.']],
                ['Retry-After' => (string) $retryAfter],
            );
        }

        $this->limiter->hit($key, self::WINDOW_SECONDS);

        $context->rateLimit = new RateLimitStatus(
            $limit,
            $this->limiter->remaining($key, $limit),
            now()->addSeconds($this->limiter->availableIn($key)),
        );

        return $next($request);
    }
}
