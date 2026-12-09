<?php

namespace CoreIntegration\LaravelApi\Response;

use CoreIntegration\LaravelApi\Actions\RuleBuilder;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Support\Str;

/** Builds the self-describing metadata (form, endpoint, columns, defaultParameters) for a resource and caller. */
class MetadataBuilder
{
    public function __construct(
        private readonly RuleBuilder $rules,
        private readonly ApiConfig $config,
    ) {}

    /**
     * @param  list<string>  $sections
     * @return array<string, mixed>
     */
    public function describe(ResourceContext $resource, array $sections): array
    {
        $info = [];

        foreach ($sections as $section) {
            $info[$section] = match ($section) {
                'form' => $this->form($resource),
                'endpoint' => $this->endpoint($resource),
                'columns' => $this->columns($resource),
                'defaultParameters' => $this->defaultParameters($resource),
                default => null,
            };
        }

        return array_filter($info, fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private function endpoint(ResourceContext $resource): array
    {
        $permission = $resource->permission;

        return [
            'resource' => $resource->definition->name,
            'actions' => array_map(fn ($action) => $action->value, $permission->actions),
            'relationships' => $permission->relationships,
            'methodCalls' => $permission->methodCalls,
            'customActions' => $permission->customActions,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function columns(ResourceContext $resource): array
    {
        $columns = [];

        foreach ($resource->definition->fields as $name => $field) {
            $readable = $resource->permission->canRead($name);
            $writable = $resource->permission->canWrite($name);

            if (! $readable && ! $writable) {
                continue;
            }

            $columns[$name] = [
                'type' => $field->type->value,
                'readable' => $readable,
                'writable' => $writable,
                'operators' => $readable ? array_map(fn ($operator) => $operator->value, $field->operators) : [],
            ];
        }

        return $columns;
    }

    /** @return array<string, array<string, mixed>> */
    private function form(ResourceContext $resource): array
    {
        $definition = $resource->definition;
        $rules = $this->rules->build($definition, $resource->permission->writable, RuleBuilder::MODE_CREATE);
        $form = [];

        foreach ($resource->permission->writable as $name) {
            $field = $definition->field($name);

            if ($field === null) {
                continue;
            }

            $fieldRules = $rules[$name] ?? [];
            $stringRules = array_filter($fieldRules, 'is_string');

            $type = match (true) {
                $field->options !== [] => 'select',
                in_array('email', $stringRules, true) => 'email',
                default => match ($field->type) {
                    FieldType::String => 'text',
                    FieldType::Text => 'textarea',
                    FieldType::Integer, FieldType::Numeric => 'number',
                    FieldType::Boolean => 'checkbox',
                    FieldType::Date => 'date',
                    FieldType::DateTime => 'datetime-local',
                    FieldType::Json => 'json',
                },
            };

            $entry = [
                'type' => $type,
                'label' => Str::headline($name),
                'required' => in_array('required', $stringRules, true),
            ];

            if ($field->length !== null) {
                $entry['maxLength'] = $field->length;
            }

            if ($field->options !== []) {
                $entry['options'] = array_map(fn (string $option) => ['value' => $option, 'label' => Str::headline($option)], $field->options);
            }

            $form[$name] = [...$entry, ...$field->form];
        }

        return $form;
    }

    /** @return array<string, array<string, mixed>> */
    private function defaultParameters(ResourceContext $resource): array
    {
        $definition = $resource->definition;
        $permission = $resource->permission;

        $sortable = array_values(array_filter(
            $permission->readable,
            fn (string $name) => $definition->field($name)?->sortable === true,
        ));

        return [
            'page' => ['type' => 'integer', 'default' => 1],
            'perPage' => [
                'type' => 'integer',
                'default' => $definition->defaultPerPage ?? $this->config->int('pagination.default_per_page', 25),
                'min' => 1,
                'max' => $definition->maxPerPage ?? $this->config->int('pagination.max_per_page', 100),
            ],
            'columns' => ['type' => 'string', 'allowed' => $permission->readable],
            'orderBy' => ['type' => 'string', 'allowed' => $sortable],
        ];
    }
}
