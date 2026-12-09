<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Contracts\CustomAction;
use CoreIntegration\LaravelApi\Contracts\MethodCall;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\InvalidConfigurationException;
use CoreIntegration\LaravelApi\Exceptions\UnsafeModeException;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Support\ColumnInfo;
use CoreIntegration\LaravelApi\Support\SchemaInspector;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/** Turns one entry of the "models" configuration into a validated ResourceDefinition. */
class ResourceFactory
{
    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/';

    private const RESERVED_NAMES = ['context'];

    public function __construct(
        private readonly SchemaInspector $schema,
        private readonly ApiConfig $config,
        private readonly Application $app,
    ) {}

    public function build(string $name, mixed $spec): ResourceDefinition
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || in_array(strtolower($name), self::RESERVED_NAMES, true)) {
            throw new InvalidConfigurationException("Invalid resource name [{$name}].");
        }

        $spec = is_string($spec) ? ['model' => $spec] : $spec;

        if (! is_array($spec) || ! isset($spec['model']) || ! is_string($spec['model'])) {
            throw new InvalidConfigurationException("Resource [{$name}] must define a 'model'.");
        }

        $modelClass = $spec['model'];

        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidConfigurationException("Resource [{$name}] model [{$modelClass}] is not an Eloquent model.");
        }

        /** @var Model $model */
        $model = new $modelClass;
        $columns = $this->schema->columns($model);
        $softDeletes = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true);
        $unsafe = ! array_key_exists('fields', $spec);

        if ($unsafe) {
            $this->assertUnsafeModeAllowed($name);
            $fields = $this->deriveUnsafeFields($model, $columns);
        } else {
            $fields = $this->parseFields($name, $model, $columns, (array) $spec['fields']);
        }

        $relationships = $unsafe && ! array_key_exists('relationships', $spec)
            ? $this->discoverRelationships($modelClass)
            : $this->parseRelationships($name, $modelClass, (array) ($spec['relationships'] ?? []));

        return new ResourceDefinition(
            name: $name,
            modelClass: $modelClass,
            table: $model->getTable(),
            primaryKey: $model->getKeyName(),
            fields: $fields,
            actions: $this->parseActions($name, (array) ($spec['actions'] ?? []), $softDeletes),
            relationships: $relationships,
            methodCalls: $this->parseMethodCalls($name, $modelClass, (array) ($spec['method_calls'] ?? [])),
            customActions: $this->parseCustomActions($name, (array) ($spec['custom_actions'] ?? [])),
            rules: (array) ($spec['rules'] ?? []),
            softDeletes: $softDeletes,
            allowMassUpdate: (bool) ($spec['allow_mass_update'] ?? false),
            defaultPerPage: isset($spec['default_per_page']) ? (int) $spec['default_per_page'] : null,
            maxPerPage: isset($spec['max_per_page']) ? (int) $spec['max_per_page'] : null,
            unsafe: $unsafe,
        );
    }

    private function assertUnsafeModeAllowed(string $name): void
    {
        if (! $this->config->unsafeModeOn()) {
            throw new InvalidConfigurationException(
                "Resource [{$name}] has no 'fields'. Define its exposed fields or enable 'unsafeModeOn' (non-production only)."
            );
        }

        if ($this->app->environment('production')) {
            throw new UnsafeModeException("Resource [{$name}] relies on unsafe mode, which is refused when APP_ENV=production.");
        }
    }

    /**
     * @param  array<string, ColumnInfo>  $columns
     * @return array<string, FieldDefinition>
     */
    private function deriveUnsafeFields(Model $model, array $columns): array
    {
        $hidden = $model->getHidden();
        $protected = array_filter([
            $model->getKeyName(),
            $model->getCreatedAtColumn(),
            $model->getUpdatedAtColumn(),
            method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null,
        ]);

        $fields = [];

        foreach ($columns as $column) {
            $never = in_array($column->name, $hidden, true);
            $fields[$column->name] = $this->makeField(
                $column,
                $model,
                readable: ! $never,
                writable: ! $never && ! in_array($column->name, $protected, true),
                neverExposed: $never,
            );
        }

        return $fields;
    }

    /**
     * @param  array<string, ColumnInfo>  $columns
     * @param  array<int|string, mixed>  $specs
     * @return array<string, FieldDefinition>
     */
    private function parseFields(string $resource, Model $model, array $columns, array $specs): array
    {
        $fields = [];

        foreach ($specs as $key => $value) {
            if (is_int($key)) {
                if (! is_string($value)) {
                    throw new InvalidConfigurationException("Resource [{$resource}] has an invalid field entry.");
                }

                [$name, $options] = $this->splitFieldShorthand($value);
            } elseif (is_array($value)) {
                $name = $key;
                $options = $value;
            } elseif (is_string($value)) {
                $name = $key;
                $options = $this->parseTokens($resource, $key, $value);
            } else {
                $name = $key;
                $options = [];
            }

            if (! isset($columns[$name])) {
                throw new InvalidConfigurationException("Resource [{$resource}] field [{$name}] does not exist on table [{$model->getTable()}].");
            }

            $fields[$name] = $this->fieldFromOptions($resource, $columns[$name], $model, $options);
        }

        return $fields;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function splitFieldShorthand(string $value): array
    {
        if (! str_contains($value, '::')) {
            return [trim($value), []];
        }

        [$name, $tokens] = explode('::', $value, 2);

        return [trim($name), $this->parseTokens('', trim($name), $tokens)];
    }

    /**
     * "r,w,eq,in" shorthand. When r/w are present, unspecified flags are switched off.
     *
     * @return array<string, mixed>
     */
    private function parseTokens(string $resource, string $field, string $tokens): array
    {
        $options = [];
        $operators = [];
        $hasAccessFlag = false;
        $readable = false;
        $writable = false;

        foreach (array_filter(array_map('trim', explode(',', $tokens)), fn ($t) => $t !== '') as $token) {
            if ($token === 'r') {
                $hasAccessFlag = $readable = true;
            } elseif ($token === 'w') {
                $hasAccessFlag = $writable = true;
            } elseif ($token === 'restricted') {
                $options['restricted'] = true;
            } elseif (Operator::tryFromInput($token) !== null) {
                $operators[] = $token;
            } else {
                throw new InvalidConfigurationException("Resource [{$resource}] field [{$field}] has unknown option [{$token}].");
            }
        }

        if ($hasAccessFlag) {
            $options['readable'] = $readable;
            $options['writable'] = $writable;
        }

        if ($operators !== []) {
            $options['operators'] = $operators;
        }

        return $options;
    }

    /** @param array<string, mixed> $options */
    private function fieldFromOptions(string $resource, ColumnInfo $column, Model $model, array $options): FieldDefinition
    {
        $never = (bool) ($options['never_expose'] ?? $options['neverExpose'] ?? false);
        $readable = ! $never && (bool) ($options['readable'] ?? true);
        $writable = ! $never && (bool) ($options['writable'] ?? ! $column->autoIncrement);

        $type = $this->resolveType($column, $model, $options['type'] ?? null);
        $operators = $this->resolveOperators($resource, $column->name, $type, $options['operators'] ?? null);

        return $this->makeField(
            $column,
            $model,
            $readable,
            $writable,
            $never,
            restricted: (bool) ($options['restricted'] ?? false),
            operators: $operators,
            sortable: (bool) ($options['sortable'] ?? true),
            form: (array) ($options['form'] ?? []),
            rules: $options['rules'] ?? null,
            type: $type,
        );
    }

    /**
     * @param  list<Operator>|null  $operators
     * @param  string|array<mixed>|null  $rules
     * @param  array<string, mixed>  $form
     */
    private function makeField(
        ColumnInfo $column,
        Model $model,
        bool $readable,
        bool $writable,
        bool $neverExposed,
        bool $restricted = false,
        ?array $operators = null,
        bool $sortable = true,
        array $form = [],
        string|array|null $rules = null,
        ?FieldType $type = null,
    ): FieldDefinition {
        $type ??= $this->resolveType($column, $model, null);

        return new FieldDefinition(
            name: $column->name,
            type: $type,
            readable: $readable,
            writable: $writable,
            restricted: $restricted,
            neverExposed: $neverExposed,
            operators: $neverExposed ? [] : ($operators ?? Operator::forType($type)),
            sortable: $sortable,
            nullable: $column->nullable,
            hasDefault: $column->hasDefault,
            autoIncrement: $column->autoIncrement,
            length: $column->length,
            options: $column->options,
            form: $form,
            rules: $rules,
        );
    }

    private function resolveType(ColumnInfo $column, Model $model, mixed $explicit): FieldType
    {
        if (is_string($explicit)) {
            return FieldType::tryFrom($explicit)
                ?? throw new InvalidConfigurationException("Unknown field type [{$explicit}] for [{$column->name}].");
        }

        $cast = $model->getCasts()[$column->name] ?? null;

        if (is_string($cast)) {
            $base = strtolower(explode(':', $cast)[0]);

            $fromCast = match (true) {
                in_array($base, ['int', 'integer'], true) => FieldType::Integer,
                in_array($base, ['real', 'float', 'double', 'decimal'], true) => FieldType::Numeric,
                in_array($base, ['bool', 'boolean'], true) => FieldType::Boolean,
                in_array($base, ['date', 'immutable_date'], true) => FieldType::Date,
                in_array($base, ['datetime', 'immutable_datetime', 'timestamp'], true) => FieldType::DateTime,
                in_array($base, ['array', 'json', 'object', 'collection'], true) => FieldType::Json,
                default => null,
            };

            if ($fromCast !== null) {
                return $fromCast;
            }
        }

        return $column->type;
    }

    /**
     * @param  array<mixed>|null  $configured
     * @return list<Operator>
     */
    private function resolveOperators(string $resource, string $field, FieldType $type, ?array $configured): array
    {
        if ($configured === null) {
            return Operator::forType($type);
        }

        $operators = [];

        foreach ($configured as $name) {
            $operator = is_string($name) ? Operator::tryFromInput($name) : null;

            if ($operator === null) {
                throw new InvalidConfigurationException("Resource [{$resource}] field [{$field}] has unknown operator.");
            }

            if (! $operator->appliesTo($type)) {
                throw new InvalidConfigurationException(
                    "Resource [{$resource}] field [{$field}]: operator [{$operator->value}] is not valid for type [{$type->value}]."
                );
            }

            $operators[] = $operator;
        }

        return array_values(array_unique($operators, SORT_REGULAR));
    }

    /**
     * @param  array<string, mixed>  $configured
     * @return list<Action>
     */
    private function parseActions(string $resource, array $configured, bool $softDeletes): array
    {
        $enabled = [
            Action::Read->value => true,
            Action::Create->value => true,
            Action::Update->value => true,
            Action::Delete->value => true,
            Action::Restore->value => $softDeletes,
        ];

        foreach ($configured as $name => $value) {
            $action = is_string($name) ? Action::fromInput($name) : null;

            if ($action === null || $action === Action::Custom) {
                throw new InvalidConfigurationException("Resource [{$resource}] has unknown action [{$name}].");
            }

            $enabled[$action->value] = (bool) $value;
        }

        return array_values(array_map(
            fn (string $value) => Action::from($value),
            array_keys(array_filter($enabled)),
        ));
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<int|string, mixed>  $configured
     * @return list<string>
     */
    private function parseRelationships(string $resource, string $modelClass, array $configured): array
    {
        $names = [];

        foreach ($configured as $name) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || ! method_exists($modelClass, $name)) {
                throw new InvalidConfigurationException("Resource [{$resource}] exposes an unknown relationship.");
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    private function discoverRelationships(string $modelClass): array
    {
        $names = [];

        foreach ((new ReflectionClass($modelClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $returnType = $method->getReturnType();

            if ($method->isStatic()
                || $method->getNumberOfRequiredParameters() > 0
                || $method->getDeclaringClass()->getName() === Model::class
                || ! $returnType instanceof ReflectionNamedType
                || ! is_a($returnType->getName(), Relation::class, true)) {
                continue;
            }

            $names[] = $method->getName();
        }

        return $names;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<int|string, mixed>  $configured
     * @return array<string, string>
     */
    private function parseMethodCalls(string $resource, string $modelClass, array $configured): array
    {
        $calls = [];

        foreach ($configured as $key => $value) {
            $name = is_int($key) ? $value : $key;
            $target = $value;

            if (! is_string($name) || ! is_string($target) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new InvalidConfigurationException("Resource [{$resource}] has an invalid method call.");
            }

            $isHandler = class_exists($target) && is_subclass_of($target, MethodCall::class);

            if (! $isHandler && ! method_exists($modelClass, $target)) {
                throw new InvalidConfigurationException("Resource [{$resource}] method call [{$name}] has no target.");
            }

            $calls[$name] = $target;
        }

        return $calls;
    }

    /**
     * @param  array<string, mixed>  $configured
     * @return array<string, CustomActionDefinition>
     */
    private function parseCustomActions(string $resource, array $configured): array
    {
        $actions = [];

        foreach ($configured as $name => $spec) {
            $spec = is_string($spec) ? ['handler' => $spec] : $spec;

            if (! is_string($name) || preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name) !== 1
                || ! is_array($spec) || ! isset($spec['handler']) || ! is_string($spec['handler'])
                || ! class_exists($spec['handler']) || ! is_subclass_of($spec['handler'], CustomAction::class)) {
                throw new InvalidConfigurationException("Resource [{$resource}] has an invalid custom action.");
            }

            $scope = $spec['scope'] ?? CustomActionDefinition::SCOPE_RECORD;

            if (! in_array($scope, [CustomActionDefinition::SCOPE_RECORD, CustomActionDefinition::SCOPE_COLLECTION], true)) {
                throw new InvalidConfigurationException("Custom action [{$name}] has an invalid scope.");
            }

            $actions[$name] = new CustomActionDefinition($name, $spec['handler'], $scope, (array) ($spec['rules'] ?? []));
        }

        return $actions;
    }
}
