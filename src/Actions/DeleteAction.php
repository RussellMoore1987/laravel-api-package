<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Query\QueryScope;
use CoreIntegration\LaravelApi\Query\RecordSerializer;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Support\ApiConfig;

/** Deletes (soft or hard, following the model) or restores a single record. */
class DeleteAction
{
    public function __construct(
        private readonly QueryScope $scope,
        private readonly RecordSerializer $serializer,
        private readonly ApiConfig $config,
    ) {}

    public function delete(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $this->assertId($request);

        $record = $this->scope->build($resource, $api, $request->filters, $request->id)->first()
            ?? throw NotFoundException::because('resource', 'The record was not found.');

        $key = $record->getKey();
        $record->delete();

        $api->audit->record($resource->definition->name, Action::Delete->value, [$key]);

        $noContent = ! $request->bulk
            && $request->transport === InternalRequest::TRANSPORT_REST
            && $this->config->get('rest.delete_response', 'no_content') === 'no_content';

        return new ResourceResult(
            $request->name,
            $resource->definition->name,
            true,
            $noContent ? 204 : 200,
            ['id' => $key, 'deleted' => true],
            noContent: $noContent,
            action: Action::Delete,
        );
    }

    public function restore(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $this->assertId($request);

        if (! $resource->definition->softDeletes) {
            throw ValidationFailedException::because('action', 'This resource does not support soft deletes.');
        }

        $record = $this->scope->build($resource, $api, $request->filters, $request->id, 'only')->first()
            ?? throw NotFoundException::because('resource', 'The record was not found.');

        /** @phpstan-ignore method.notFound */
        $record->restore();

        $api->audit->record($resource->definition->name, Action::Restore->value, [$record->getKey()]);

        return new ResourceResult(
            $request->name,
            $resource->definition->name,
            true,
            200,
            $this->serializer->present($record->fresh() ?? $record, $resource),
            action: Action::Restore,
        );
    }

    private function assertId(InternalRequest $request): void
    {
        if (! $request->hasId()) {
            throw ValidationFailedException::because('id', 'An id is required for this action.');
        }
    }
}
