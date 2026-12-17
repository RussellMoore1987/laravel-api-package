<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Query\QueryScope;
use CoreIntegration\LaravelApi\Query\RecordSerializer;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Resources\CustomActionContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Factory;

/** Executes explicitly registered custom actions. Never dispatches arbitrary methods or controllers. */
class CustomActionRunner
{
    public function __construct(
        private readonly Container $container,
        private readonly QueryScope $scope,
        private readonly RecordSerializer $serializer,
        private readonly Factory $validation,
    ) {}

    public function handle(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $name = (string) $request->customAction;
        $definition = $resource->definition->customActions[$name] ?? null;

        if ($definition === null) {
            throw NotFoundException::because('action', "The custom action '{$name}' does not exist.");
        }

        if (! in_array($name, $resource->permission->customActions, true)) {
            throw ForbiddenException::because('authorization', "You do not have permission to run the action '{$name}'.");
        }

        $record = null;

        if ($definition->isRecordScoped()) {
            if (! $request->hasId()) {
                throw ValidationFailedException::because('id', "The action '{$name}' requires a record id.");
            }

            $record = $this->scope->build($resource, $api, $request->filters, $request->id)->first()
                ?? throw NotFoundException::because('resource', 'The record was not found.');
        } elseif ($request->hasId()) {
            throw ValidationFailedException::because('id', "The action '{$name}' does not operate on a single record.");
        }

        $input = $request->data;

        if ($definition->rules !== []) {
            $validator = $this->validation->make($input, $definition->rules);

            if ($validator->fails()) {
                throw new ValidationFailedException($validator->errors()->toArray());
            }

            $input = $validator->validated();
        }

        $result = $this->container->make($definition->handler)->handle(
            new CustomActionContext($resource->definition, $record, $input, $api->actor ?? throw ForbiddenException::because('authentication', 'Authentication is required.')),
        );

        $api->audit->record($resource->definition->name, Action::Custom->value, $record === null ? [] : [$record->getKey()], $name);

        return new ResourceResult($request->name, $resource->definition->name, true, 200, $this->present($result, $resource), action: Action::Custom, kind: ResultKind::Result);
    }

    private function present(mixed $result, ResourceContext $resource): mixed
    {
        return match (true) {
            $result instanceof Model && $result::class === $resource->definition->modelClass => $this->serializer->present($result, $resource),
            $result instanceof Arrayable => $result->toArray(),
            default => $result,
        };
    }
}
