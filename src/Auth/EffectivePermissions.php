<?php

namespace CoreIntegration\LaravelApi\Auth;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Parsing\FilterParser;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Resources\FieldDefinition;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;
use CoreIntegration\LaravelApi\Support\ApiConfig;

/**
 * Hierarchy: model/API config -> permission group -> token restrictions.
 * Every layer can only narrow what the previous one allows; restricted fields must be granted explicitly by the group.
 */
class EffectivePermissions
{
    /** @var array<string, ResourcePermission|null> */
    private array $cache = [];

    /** @param list<AccessRules> $layers ordered: permission group first, then token restrictions */
    public function __construct(
        public readonly Actor $actor,
        private readonly array $layers,
        private readonly FilterParser $filters,
        private readonly ApiConfig $config,
        public readonly ?int $permissionGroupId = null,
    ) {}

    /** @return ResourcePermission|null null when any layer denies the resource entirely */
    public function for(ResourceDefinition $definition): ?ResourcePermission
    {
        if (! array_key_exists($definition->name, $this->cache)) {
            $this->cache[$definition->name] = $this->compute($definition);
        }

        return $this->cache[$definition->name];
    }

    public function rateLimitPerMinute(): ?int
    {
        return $this->minimum($this->config->nullableInt('rate_limit.per_minute'), fn (AccessRules $r) => $r->rateLimitPerMinute);
    }

    public function quotaDaily(): ?int
    {
        return $this->minimum($this->config->nullableInt('quota.daily'), fn (AccessRules $r) => $r->quotaDaily);
    }

    public function quotaMonthly(): ?int
    {
        return $this->minimum($this->config->nullableInt('quota.monthly'), fn (AccessRules $r) => $r->quotaMonthly);
    }

    private function compute(ResourceDefinition $definition): ?ResourcePermission
    {
        $rules = [];

        foreach ($this->layers as $layer) {
            $resourceRules = $layer->forResource($definition->name);

            if ($resourceRules === null) {
                return null;
            }

            $rules[] = $resourceRules;
        }

        $groupRules = $rules[0] ?? new ResourceRules;

        $actions = array_values(array_filter(
            $definition->actions,
            fn (Action $action) => $this->allowedByAll($rules, fn (ResourceRules $r) => $r->actions, $action->value),
        ));

        $readable = $this->fieldNames($definition, $rules, $groupRules->readable, fn ($f) => $f->readable, fn (ResourceRules $r) => $r->readable);
        $writable = $this->fieldNames($definition, $rules, $groupRules->writable, fn ($f) => $f->writable, fn (ResourceRules $r) => $r->writable);

        $relationships = array_values(array_filter(
            $definition->relationships,
            fn (string $name) => $this->allowedByAll($rules, fn (ResourceRules $r) => $r->relationships, $name),
        ));

        $methodCalls = array_values(array_filter(
            array_keys($definition->methodCalls),
            fn (string $name) => $this->allowedByAll($rules, fn (ResourceRules $r) => $r->methodCalls, $name),
        ));

        $customActions = array_values(array_filter(
            array_keys($definition->customActions),
            fn (string $name) => $this->allowedByAll($rules, fn (ResourceRules $r) => $r->customActions, $name),
        ));

        $depth = $this->config->maxRelationshipDepth();
        foreach ($rules as $r) {
            if ($r->maxRelationshipDepth !== null) {
                $depth = min($depth, max(0, $r->maxRelationshipDepth));
            }
        }

        return new ResourcePermission(
            resource: $definition->name,
            actions: $actions,
            readable: $readable,
            writable: $writable,
            relationships: $relationships,
            methodCalls: $methodCalls,
            customActions: $customActions,
            constraints: $this->constraints($rules),
            maxRelationshipDepth: $depth,
        );
    }

    /**
     * @param  list<ResourceRules>  $rules
     * @param  list<string>|null  $groupExplicit
     * @param  callable(FieldDefinition): bool  $isAllowed
     * @param  callable(ResourceRules): ?list<string>  $selector
     * @return list<string>
     */
    private function fieldNames(ResourceDefinition $definition, array $rules, ?array $groupExplicit, callable $isAllowed, callable $selector): array
    {
        $names = [];

        foreach ($definition->fields as $name => $field) {
            if ($field->neverExposed || ! $isAllowed($field)) {
                continue;
            }

            if ($field->restricted && ($groupExplicit === null || ! in_array($name, $groupExplicit, true))) {
                continue;
            }

            if ($this->allowedByAll($rules, $selector, $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  list<ResourceRules>  $rules
     * @param  callable(ResourceRules): ?list<string>  $selector
     */
    private function allowedByAll(array $rules, callable $selector, string $value): bool
    {
        foreach ($rules as $r) {
            $allowed = $selector($r);

            if ($allowed !== null && ! in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<ResourceRules> $rules */
    private function constraints(array $rules): FilterGroup
    {
        $groups = [];

        foreach ($rules as $r) {
            if ($r->constraints !== []) {
                $groups[] = $this->filters->parse($this->substitute($r->constraints));
            }
        }

        return new FilterGroup(FilterGroup::AND, $groups);
    }

    /**
     * "@actor.x" placeholders become explicit {eq} operands so a resolved value can never be parsed as an operator.
     */
    private function substitute(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        $plain = array_is_list($node) || (isset($node['field']) && array_key_exists('value', $node));
        $result = [];

        foreach ($node as $key => $value) {
            if (is_string($value) && preg_match('/^@actor\.([A-Za-z0-9_.]+)$/', $value, $m) === 1) {
                $resolved = $this->actor->value($m[1]);

                if ($resolved === null) {
                    throw ForbiddenException::because('authorization', 'An access constraint could not be resolved for this account.');
                }

                $inPlace = $plain && ($key === 'value' || is_int($key));
                $result[$key] = match (true) {
                    $inPlace => $resolved,
                    is_array($resolved) => ['operator' => 'in', 'value' => $resolved],
                    default => ['operator' => 'eq', 'value' => $resolved],
                };

                continue;
            }

            $result[$key] = $this->substitute($value);
        }

        return $result;
    }

    /** @param  callable(AccessRules): ?int  $selector */
    private function minimum(?int $configured, callable $selector): ?int
    {
        $values = array_filter(
            [$configured, ...array_map($selector, $this->layers)],
            fn ($value) => $value !== null,
        );

        return $values === [] ? null : min($values);
    }
}
