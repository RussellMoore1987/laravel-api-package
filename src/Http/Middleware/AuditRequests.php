<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Carbon\CarbonInterface;
use Closure;
use CoreIntegration\LaravelApi\Audit\AuditRecord;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Contracts\AuditLogger;
use CoreIntegration\LaravelApi\Http\ErrorRenderer;
use CoreIntegration\LaravelApi\Parsing\RequestBody;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Records one audit entry per handled request. Never stores credentials; payload logging is opt-in and redacted. */
class AuditRequests
{
    private const MAX_PAYLOAD_BYTES = 65536;

    public function __construct(
        private readonly AuditLogger $logger,
        private readonly ApiConfig $config,
        private readonly ErrorRenderer $errors,
        private readonly RequestBody $body,
        private readonly ExceptionHandler $handler,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = now();
        $start = hrtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->record($request, $this->errors->render($exception, false)->getStatusCode(), $startedAt, $start);

            throw $exception;
        }

        $this->record($request, $response->getStatusCode(), $startedAt, $start);

        return $response;
    }

    private function record(Request $request, int $status, CarbonInterface $startedAt, int|float $start): void
    {
        if (! $this->config->bool('audit.enabled', true)) {
            return;
        }

        $context = ApiContext::for($request);

        if (! $context->isAuthenticated() && ! $this->config->bool('audit.log_unauthenticated')) {
            return;
        }

        try {
            $this->logger->log(new AuditRecord(
                httpMethod: $request->method(),
                path: $request->path(),
                responseStatus: $status,
                requestedAt: $startedAt,
                durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
                apiClientId: $context->apiClientId,
                userId: $context->userId,
                tokenId: $context->token?->getKey(),
                tokenName: $context->token?->getAttribute('name'),
                permissionGroupId: $context->permissionGroupId,
                version: $context->version,
                resources: $context->audit->resources(),
                operations: $context->audit->operations(),
                ipAddress: $this->config->bool('audit.log_ip', true) ? $request->ip() : null,
                rateLimitRemaining: $context->rateLimit?->remaining,
                quotaUsed: $context->quota?->used,
                payload: $this->payload($request),
            ));
        } catch (Throwable $exception) {
            $this->handler->report($exception);
        }
    }

    /** @return array<string, mixed>|null */
    private function payload(Request $request): ?array
    {
        if (! $this->config->bool('audit.log_payload') || strlen($request->getContent()) > self::MAX_PAYLOAD_BYTES) {
            return null;
        }

        try {
            $payload = $this->body->decode($request);
        } catch (Throwable) {
            return null;
        }

        $redact = array_map('strtolower', array_map('strval', $this->config->array('audit.redact')));

        return $this->redact($payload, $redact);
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $keys
     * @return array<mixed>
     */
    private function redact(array $data, array $keys): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $keys, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value, $keys);
            }
        }

        return $data;
    }
}
