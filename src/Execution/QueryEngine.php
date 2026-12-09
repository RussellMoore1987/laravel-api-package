<?php

namespace CoreIntegration\LaravelApi\Execution;

use CoreIntegration\LaravelApi\Actions\BulkAction;
use CoreIntegration\LaravelApi\Actions\CreateAction;
use CoreIntegration\LaravelApi\Actions\CustomActionRunner;
use CoreIntegration\LaravelApi\Actions\DeleteAction;
use CoreIntegration\LaravelApi\Actions\ReadAction;
use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Actions\UpdateAction;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use CoreIntegration\LaravelApi\Exceptions\ConflictException;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Query\ResourceResolver;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use Illuminate\Database\QueryException;

/**
 * The shared engine. REST and Context requests both arrive here as InternalRequests.
 * Failures that are the caller's fault are returned as failed results, never thrown.
 */
class QueryEngine
{
    public function __construct(
        private readonly ResourceResolver $resolver,
        private readonly ReadAction $read,
        private readonly CreateAction $create,
        private readonly UpdateAction $update,
        private readonly DeleteAction $delete,
        private readonly CustomActionRunner $custom,
        private readonly BulkAction $bulk,
    ) {}

    public function execute(InternalRequest $request, ApiContext $api): ResourceResult
    {
        try {
            $resource = $this->context($request, $api);

            if ($request->bulk) {
                return $this->bulk->handle($request, $resource, $api, fn (InternalRequest $single) => $this->dispatch($single, $resource, $api));
            }

            return $this->dispatch($request, $resource, $api);
        } catch (ApiException $exception) {
            $api->audit->record($request->resource, $request->action->value, [], $request->customAction, false);

            return ResourceResult::failed($request->name, $request->resource, $exception, $request->action);
        }
    }

    /** Resolves the resource and checks that the caller may perform the requested action on it. */
    public function context(InternalRequest $request, ApiContext $api): ResourceContext
    {
        $resource = $this->resolver->resolve($request->resource, $api);

        if ($request->action !== Action::Custom && ! $resource->permission->allows($request->action)) {
            throw ForbiddenException::because('authorization', "You do not have permission to {$request->action->value} the resource '{$request->resource}'.");
        }

        return $resource;
    }

    private function dispatch(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        try {
            return match ($request->action) {
                Action::Read => $this->read->handle($request, $resource, $api),
                Action::Create => $this->create->handle($request, $resource, $api),
                Action::Update => $this->update->handle($request, $resource, $api, $request->replace),
                Action::Delete => $this->delete->delete($request, $resource, $api),
                Action::Restore => $this->delete->restore($request, $resource, $api),
                Action::Custom => $this->custom->handle($request, $resource, $api),
            };
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23000') {
                throw ConflictException::because('conflict', 'The request conflicts with existing data.');
            }

            throw $exception;
        }
    }
}
