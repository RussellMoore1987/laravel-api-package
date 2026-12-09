<?php

namespace CoreIntegration\LaravelApi\Query;

use CoreIntegration\LaravelApi\Contracts\MethodCall;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;

/** Runs allow-listed computed values. Clients only ever supply a name, never a method. */
class MethodCallInvoker
{
    public function __construct(private readonly Container $container) {}

    public function call(ResourceDefinition $definition, string $name, Model $record): mixed
    {
        $target = $definition->methodCalls[$name] ?? throw ValidationFailedException::because('methodCalls', "The method call '{$name}' is not available.");

        $result = class_exists($target) && is_subclass_of($target, MethodCall::class)
            ? $this->container->make($target)->handle($record)
            : $record->{$target}();

        return $result instanceof Arrayable ? $result->toArray() : $result;
    }
}
