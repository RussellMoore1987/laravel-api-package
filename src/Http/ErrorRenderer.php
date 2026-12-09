<?php

namespace CoreIntegration\LaravelApi\Http;

use CoreIntegration\LaravelApi\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Converts any throwable into the documented JSON error shape without leaking internals. */
class ErrorRenderer
{
    public function __construct(private readonly ExceptionHandler $handler) {}

    public function render(Throwable $exception, bool $report = true): Response
    {
        return match (true) {
            $exception instanceof ApiException => Json::response(['errors' => $exception->errors()], $exception->status(), $exception->headers()),
            $exception instanceof AuthenticationException => Json::response(['errors' => ['authentication' => ['Authentication is required.']]], 401),
            $exception instanceof AuthorizationException => Json::response(['errors' => ['authorization' => ['You do not have permission to access this resource.']]], 403),
            $exception instanceof ModelNotFoundException => Json::response(['errors' => ['resource' => ['The record was not found.']]], 404),
            $exception instanceof ValidationException => Json::response(['errors' => $exception->errors()], 422),
            $exception instanceof TokenMismatchException => Json::response(['errors' => ['csrf' => ['The CSRF token is missing or invalid.']]], 419),
            $exception instanceof ThrottleRequestsException => Json::response(['errors' => ['rateLimit' => ['The API rate limit has been exceeded.']]], 429, $exception->getHeaders()),
            $exception instanceof HttpExceptionInterface => $this->renderHttpException($exception),
            default => $this->serverError($exception, $report),
        };
    }

    /** Laravel turns CSRF, authorization and missing-model exceptions into HttpExceptions before custom renderers run. */
    private function renderHttpException(HttpExceptionInterface $exception): Response
    {
        $status = $exception->getStatusCode();

        [$key, $message] = match (true) {
            $status === 419 => ['csrf', 'The CSRF token is missing or invalid.'],
            $status === 403 => ['authorization', 'You do not have permission to access this resource.'],
            $status === 401 => ['authentication', 'Authentication is required.'],
            $status === 429 => ['rateLimit', 'The API rate limit has been exceeded.'],
            $status === 404 && $exception->getPrevious() instanceof ModelNotFoundException => ['resource', 'The record was not found.'],
            default => ['request', $this->httpMessage($status)],
        };

        return Json::response(['errors' => [$key => [$message]]], $status, $exception->getHeaders());
    }

    private function serverError(Throwable $exception, bool $report): Response
    {
        if ($report) {
            $this->handler->report($exception);
        }

        return Json::response(['errors' => ['server' => ['An unexpected error occurred.']]], 500);
    }

    private function httpMessage(int $status): string
    {
        return match ($status) {
            404 => 'The requested endpoint was not found.',
            405 => 'The HTTP method is not allowed for this endpoint.',
            413 => 'The request is too large.',
            default => 'The request could not be processed.',
        };
    }
}
