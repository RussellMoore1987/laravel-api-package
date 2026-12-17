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
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;

class UpdateAction
{
    public function __construct(
        private readonly QueryScope $scope,
        private readonly WriteValidator $validator,
        private readonly RecordSerializer $serializer,
        private readonly ApiConfig $config,
    ) {}

    /** @param  bool  $replace  PUT semantics: complete validation and absent nullable fields are cleared */
    public function handle(InternalRequest $request, ResourceContext $resource, ApiContext $api, bool $replace = false): ResourceResult
    {
        if ($request->data === []) {
            throw ValidationFailedException::because('data', 'No data was provided to update.');
        }

        return $request->hasId()
            ? $this->updateOne($request, $resource, $api, $replace)
            : $this->updateMany($request, $resource, $api);
    }

    private function updateOne(InternalRequest $request, ResourceContext $resource, ApiContext $api, bool $replace): ResourceResult
    {
        $record = $this->scope->build($resource, $api, $request->filters, $request->id)->first()
            ?? throw NotFoundException::because('resource', 'The record was not found.');

        $values = $this->validator->validate(
            $resource,
            $request->data,
            $replace ? RuleBuilder::MODE_REPLACE : RuleBuilder::MODE_UPDATE,
            $record,
        );

        if ($replace) {
            $values = [...$this->clearedFields($resource, $values), ...$values];
        }

        $record->forceFill($values)->save();
        $record = $record->fresh() ?? $record;

        $api->audit->record($resource->definition->name, Action::Update->value, [$record->getKey()]);

        return new ResourceResult(
            $request->name,
            $resource->definition->name,
            true,
            200,
            $this->serializer->present($record, $resource),
            action: Action::Update,
        );
    }

    private function updateMany(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $definition = $resource->definition;

        if (! $definition->allowMassUpdate) {
            throw ForbiddenException::because('authorization', 'Mass updates are not enabled for this resource.');
        }

        if ($request->filters->isEmpty()) {
            throw ValidationFailedException::because('filters', 'A mass update requires at least one filter.');
        }

        $values = $this->validator->validate($resource, $request->data, RuleBuilder::MODE_UPDATE);
        $cap = $this->config->int('limits.max_mass_update', 1000);

        $records = $this->scope->build($resource, $api, $request->filters)
            ->orderBy($definition->qualify($definition->primaryKey))
            ->limit($cap + 1)
            ->get();

        if ($records->count() > $cap) {
            throw ValidationFailedException::because('filters', "A mass update may affect at most {$cap} records.");
        }

        /** @var ConnectionInterface $connection */
        $connection = $definition->newModel()->getConnection();

        $connection->transaction(function () use ($records, $values) {
            $records->each(fn (Model $record) => $record->forceFill($values)->save());
        });

        $ids = $records->map(fn (Model $record) => $record->getKey())->all();
        $api->audit->record($definition->name, Action::Update->value, $ids);

        return new ResourceResult(
            $request->name,
            $definition->name,
            true,
            200,
            ['affected' => count($ids)],
            action: Action::Update,
            kind: ResultKind::Result,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, null>
     */
    private function clearedFields(ResourceContext $resource, array $values): array
    {
        $cleared = [];

        foreach ($resource->permission->writable as $name) {
            $field = $resource->definition->field($name);

            if ($field !== null && $field->nullable && ! array_key_exists($name, $values)) {
                $cleared[$name] = null;
            }
        }

        return $cleared;
    }
}
