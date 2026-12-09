<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Closure;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Http\ErrorRenderer;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Outermost package middleware: guarantees JSON errors in the documented shape and decorates every response
 * with rate-limit, quota, deprecation and security headers.
 */
class HandleApiExceptions
{
    public function __construct(
        private readonly ApiConfig $config,
        private readonly ErrorRenderer $errors,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = ApiContext::for($request);
        $context->version = (string) ($request->route('version') ?? $this->config->get('default_version', 'v1'));

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $response = $this->errors->render($exception);
        }

        return $this->decorate($response, $context);
    }

    private function decorate(Response $response, ApiContext $context): Response
    {
        $headers = $response->headers;

        if ($context->rateLimit !== null) {
            $headers->set('X-RateLimit-Limit', (string) $context->rateLimit->limit);
            $headers->set('X-RateLimit-Remaining', (string) $context->rateLimit->remaining);
            $headers->set('X-RateLimit-Reset', (string) $context->rateLimit->resetAt->getTimestamp());
        }

        if ($context->quota !== null) {
            $headers->set('X-Quota-Used', (string) $context->quota->used);

            if ($context->quota->limit !== null) {
                $headers->set('X-Quota-Limit', (string) $context->quota->limit);
                $headers->set('X-Quota-Remaining', (string) $context->quota->remaining());
                $headers->set('X-Quota-Reset', (string) $context->quota->resetAt?->getTimestamp());
            }
        }

        $version = (array) $this->config->get("versions.{$context->version}", []);

        if (($version['deprecated'] ?? false) === true) {
            $headers->set('Deprecation', 'true');

            if (! empty($version['support_ends_at'])) {
                $headers->set('Sunset', Carbon::parse($version['support_ends_at'])->utc()->toRfc7231String());
            }
        }

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
