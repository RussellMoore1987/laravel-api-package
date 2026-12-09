<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Query\RecordSerializer;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Request\Filter\FilterCondition;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\InternalRequest;

class CreateAction
{
    public function __construct(
        private readonly WriteValidator $validator,
        private readonly RecordSerializer $serializer,
    ) {}

    public function handle(InternalRequest $request, ResourceContext $resource, ApiContext $api): ResourceResult
    {
        $validated = $this->validator->validate($resource, $request->data, RuleBuilder::MODE_CREATE);

        // Equality constraints of the permission group are forced onto new records; clients cannot override them.
        $values = [...$validated, ...$this->forcedValues($resource->permission->constraints)];

        $model = $resource->definition->newModel();
        $model->forceFill($values)->save();
        $model = $model->fresh() ?? $model;

        $api->audit->record($resource->definition->name, Action::Create->value, [$model->getKey()]);

        return new ResourceResult(
            $request->name,
            $resource->definition->name,
            true,
            201,
            $this->serializer->present($model, $resource),
            action: Action::Create,
        );
    }

    /** @return array<string, mixed> */
    private function forcedValues(FilterGroup $constraints): array
    {
        $values = [];

        if ($constraints->boolean !== FilterGroup::AND) {
            return $values;
        }

        foreach ($constraints->nodes as $node) {
            $nodes = $node instanceof FilterGroup && $node->boolean === FilterGroup::AND ? $node->nodes : [$node];

            foreach ($nodes as $condition) {
                if ($condition instanceof FilterCondition && $condition->operator === Operator::Eq) {
                    $values[$condition->field] = $condition->value;
                }
            }
        }

        return $values;
    }
}
