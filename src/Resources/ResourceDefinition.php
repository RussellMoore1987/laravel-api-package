<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Enums\Action;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The absolute maximum API exposure of one model. Permissions can only narrow it. */
final readonly class ResourceDefinition
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, FieldDefinition>  $fields
     * @param  list<Action>  $actions
     * @param  list<string>  $relationships
     * @param  array<string, string>  $methodCalls  public name => model method name or MethodCall class
     * @param  array<string, CustomActionDefinition>  $customActions
     * @param  array<string, mixed>  $rules  validation rules, flat or keyed by action ("create"/"update")
     */
    public function __construct(
        public string $name,
        public string $modelClass,
        public string $table,
        public string $primaryKey,
        public array $fields,
        public array $actions,
        public array $relationships = [],
        public array $methodCalls = [],
        public array $customActions = [],
        public array $rules = [],
        public bool $softDeletes = false,
        public bool $allowMassUpdate = false,
        public ?int $defaultPerPage = null,
        public ?int $maxPerPage = null,
        public bool $unsafe = false,
    ) {}

    public function newModel(): Model
    {
        return new $this->modelClass;
    }

    /** @return Builder<Model> */
    public function newQuery(): Builder
    {
        return $this->newModel()->newQuery();
    }

    public function field(string $name): ?FieldDefinition
    {
        return $this->fields[$name] ?? null;
    }

    public function allows(Action $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    public function qualify(string $column): string
    {
        return $this->table.'.'.$column;
    }

    /** @return list<string> */
    public function readableFieldNames(): array
    {
        return array_keys(array_filter($this->fields, fn (FieldDefinition $f) => $f->readable && ! $f->neverExposed));
    }
}
