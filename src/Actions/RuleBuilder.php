<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Contracts\ProvidesApiValidation;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Resources\FieldDefinition;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Validation rules for write requests, layered (later layers replace earlier ones per field):
 * schema-derived -> field "rules" -> resource "rules" -> model hook (ProvidesApiValidation).
 */
class RuleBuilder
{
    public const MODE_CREATE = 'create';

    public const MODE_UPDATE = 'update';

    public const MODE_REPLACE = 'replace';

    /**
     * @param  list<string>  $writable
     * @return array<string, array<mixed>>
     */
    public function build(ResourceDefinition $definition, array $writable, string $mode, ?Model $record = null): array
    {
        $rules = [];

        foreach ($writable as $name) {
            $field = $definition->field($name);

            if ($field !== null) {
                $rules[$name] = $this->fromSchema($field, $mode);
            }
        }

        foreach ($definition->fields as $name => $field) {
            if (isset($rules[$name]) && $field->rules !== null) {
                $rules[$name] = $this->normalize($field->rules);
            }
        }

        foreach ($definition->rules as $name => $override) {
            if (isset($rules[$name])) {
                $rules[$name] = $this->normalize($override);
            }
        }

        $hookClass = $definition->modelClass;
        if (is_subclass_of($hookClass, ProvidesApiValidation::class)) {
            $action = $mode === self::MODE_CREATE ? 'create' : 'update';

            foreach ($hookClass::apiValidationRules($action, $record) as $name => $override) {
                if (isset($rules[$name])) {
                    $rules[$name] = $this->normalize($override);
                }
            }
        }

        if ($mode === self::MODE_UPDATE) {
            $rules = array_map(fn (array $set) => $this->relaxForPartialUpdate($set), $rules);
        }

        return $rules;
    }

    /** @return array<mixed> */
    private function fromSchema(FieldDefinition $field, string $mode): array
    {
        $mustBePresent = ! $field->nullable && ! $field->hasDefault && ! $field->autoIncrement && $field->type !== FieldType::Boolean;

        $rules = match (true) {
            $mode === self::MODE_UPDATE && $mustBePresent => ['sometimes', 'filled'],
            $mode === self::MODE_UPDATE => ['sometimes'],
            $mustBePresent => ['required'],
            default => ['sometimes'],
        };

        if ($field->nullable) {
            $rules[] = 'nullable';
        }

        $rules = [...$rules, ...match ($field->type) {
            FieldType::String => array_filter(['string', $field->length !== null ? 'max:'.$field->length : null]),
            FieldType::Text => ['string'],
            FieldType::Integer => ['integer'],
            FieldType::Numeric => ['numeric'],
            FieldType::Boolean => ['boolean'],
            FieldType::Date, FieldType::DateTime => ['date'],
            FieldType::Json => [],
        }];

        if ($field->options !== []) {
            $rules[] = Rule::in($field->options);
        }

        return $rules;
    }

    /**
     * @param  string|array<mixed>  $rules
     * @return array<mixed>
     */
    private function normalize(string|array $rules): array
    {
        return is_string($rules) ? explode('|', $rules) : array_values($rules);
    }

    /**
     * "required" becomes "filled" so a partial update may omit a field but can never blank it.
     *
     * @param  array<mixed>  $rules
     * @return array<mixed>
     */
    private function relaxForPartialUpdate(array $rules): array
    {
        $relaxed = array_map(fn ($rule) => $rule === 'required' ? 'filled' : $rule, $rules);

        return in_array('sometimes', $relaxed, true) ? $relaxed : ['sometimes', ...$relaxed];
    }
}
