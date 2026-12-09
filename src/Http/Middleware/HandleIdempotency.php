<?php

namespace CoreIntegration\LaravelApi\Http\Middleware;

use Closure;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ConflictException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Models\IdempotencyKey;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Idempotency-Key" support for write requests. A retry with the same key and identical request replays the
 * original response; the same key with a different request is rejected.
 */
class HandleIdempotency
{
    public const HEADER = 'Idempotency-Key';

    private const KEY_PATTERN = '/^[A-Za-z0-9._:\-]{8,191}$/';

    public function __construct(private readonly ApiConfig $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER);

        if ($key === null || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw BadRequestException::because('idempotency', 'The Idempotency-Key header must be 8 to 191 characters (letters, numbers, . _ : -).');
        }

        $scope = (ApiContext::for($request)->actor?->key()) ?? 'anonymous';
        $fingerprint = hash('sha256', $request->method()."\n".$request->getRequestUri()."\n".$request->getContent());

        $existing = $this->findActive($scope, $key);

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        [$won, $record] = $this->claim($scope, $key, $fingerprint);

        return $won ? $this->process($request, $next, $record) : $this->replay($record, $fingerprint);
    }

    private function findActive(string $scope, string $key): ?IdempotencyKey
    {
        $record = IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->first();

        if ($record !== null && $record->expires_at->isPast()) {
            $record->delete();

            return null;
        }

        return $record;
    }

    /** @return array{0: bool, 1: IdempotencyKey} whether this request won the claim, and the winning record */
    private function claim(string $scope, string $key, string $fingerprint): array
    {
        try {
            return [true, IdempotencyKey::query()->create([
                'scope' => $scope,
                'key' => $key,
                'fingerprint' => $fingerprint,
                'state' => IdempotencyKey::STATE_PROCESSING,
                'expires_at' => now()->addHours($this->config->int('idempotency.ttl_hours', 24)),
            ])];
        } catch (UniqueConstraintViolationException) {
            return [false, IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->firstOrFail()];
        }
    }

    private function process(Request $request, Closure $next, IdempotencyKey $record): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $record->delete();

            throw $exception;
        }

        if ($response->getStatusCode() >= 500) {
            $record->delete();

            return $response;
        }

        $record->forceFill([
            'state' => IdempotencyKey::STATE_COMPLETED,
            'response_status' => $response->getStatusCode(),
            'response_body' => (string) $response->getContent(),
        ])->save();

        return $response;
    }

    private function replay(IdempotencyKey $record, string $fingerprint): Response
    {
        if (! hash_equals($record->fingerprint, $fingerprint)) {
            throw ValidationFailedException::because('idempotency', 'This Idempotency-Key was already used with a different request.');
        }

        if ($record->state !== IdempotencyKey::STATE_COMPLETED) {
            throw ConflictException::because('idempotency', 'A request with this Idempotency-Key is still being processed.');
        }

        return response((string) $record->response_body, (int) $record->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
