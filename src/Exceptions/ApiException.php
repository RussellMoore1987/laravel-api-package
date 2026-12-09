<?php

namespace CoreIntegration\LaravelApi\Exceptions;

use CoreIntegration\LaravelApi\Http\Json;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/** An error that is safe to show to API clients and maps to an HTTP status. */
abstract class ApiException extends RuntimeException
{
    /** @var array<string, list<string>> */
    protected array $errors;

    /**
     * @param  array<string, list<string>|string>  $errors
     * @param  array<string, string>  $headers
     */
    final public function __construct(array $errors, protected array $headers = [], ?Throwable $previous = null)
    {
        $this->errors = array_map(fn ($messages) => array_values((array) $messages), $errors);

        $first = $this->errors === [] ? '' : (string) (reset($this->errors)[0] ?? '');

        parent::__construct($first, $this->status(), $previous);
    }

    abstract public function status(): int;

    public static function because(string $key, string $message): static
    {
        return new static([$key => [$message]]);
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Laravel's pipeline converts exceptions to responses at the layer that throws them, so render here. */
    public function render(): JsonResponse
    {
        return Json::response(['errors' => $this->errors], $this->status(), $this->headers);
    }

    /** Client errors are expected outcomes and are not written to the application log. */
    public function report(): void {}

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }
}
