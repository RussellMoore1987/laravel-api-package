<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Auth\AccessRules;
use CoreIntegration\LaravelApi\Auth\Actor;
use CoreIntegration\LaravelApi\Auth\EffectivePermissions;
use CoreIntegration\LaravelApi\Auth\ResourceRules;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\ForbiddenException;
use CoreIntegration\LaravelApi\Resources\CustomActionDefinition;
use CoreIntegration\LaravelApi\Resources\FieldDefinition;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class PermissionsTest extends TestCase
{
    private function definition(): ResourceDefinition
    {
        $field = fn (string $name, array $overrides = []) => new FieldDefinition(...[
            'name' => $name,
            'type' => FieldType::String,
            'operators' => Operator::forType(FieldType::String),
        ] + $overrides);

        return new ResourceDefinition(
            name: 'customers',
            modelClass: Customer::class,
            table: 'customers',
            primaryKey: 'id',
            fields: [
                'id' => $field('id', ['writable' => false]),
                'first_name' => $field('first_name'),
                'email' => $field('email'),
                'assigned_user_id' => $field('assigned_user_id'),
                'internal_score' => $field('internal_score', ['writable' => false, 'restricted' => true]),
                'password' => $field('password', ['readable' => false, 'writable' => false, 'neverExposed' => true]),
            ],
            actions: [Action::Read, Action::Create, Action::Update, Action::Delete],
            relationships: ['orders', 'addresses'],
            methodCalls: ['fullName' => 'fullName'],
            customActions: ['archive' => new CustomActionDefinition('archive', 'X')],
        );
    }

    /** @param list<array<string, mixed>|null> $layers */
    private function permissions(array $layers, ?Actor $actor = null, array $config = []): EffectivePermissions
    {
        return new EffectivePermissions(
            $actor ?? new Actor(Actor::TYPE_CLIENT, 7, 'Client', ['region' => 'west']),
            array_map(fn ($layer) => AccessRules::fromArray($layer), $layers),
            Factory::filterParser(),
            Factory::config($config),
            3,
        );
    }

    public function test_an_unrestricted_layer_grants_the_config_maximum_except_restricted_fields(): void
    {
        $permission = $this->permissions([[]])->for($this->definition());

        $this->assertSame(['id', 'first_name', 'email', 'assigned_user_id'], $permission->readable);
        $this->assertSame(['first_name', 'email', 'assigned_user_id'], $permission->writable);
        $this->assertSame([Action::Read, Action::Create, Action::Update, Action::Delete], $permission->actions);
        $this->assertSame(['orders', 'addresses'], $permission->relationships);
        $this->assertSame(['fullName'], $permission->methodCalls);
        $this->assertSame(['archive'], $permission->customActions);
        $this->assertSame(6, $permission->maxRelationshipDepth);
        $this->assertTrue($permission->constraints->isEmpty());
    }

    public function test_never_exposed_fields_cannot_be_granted_by_any_layer(): void
    {
        $permission = $this->permissions([['resources' => ['customers' => ['readable' => ['password', 'id'], 'writable' => ['password']]]]])->for($this->definition());

        $this->assertSame(['id'], $permission->readable);
        $this->assertSame([], $permission->writable);
    }

    public function test_groups_narrow_the_config(): void
    {
        $permission = $this->permissions([[
            'resources' => ['customers' => [
                'actions' => ['read', 'update'],
                'readable' => ['id', 'email'],
                'writable' => ['email'],
                'relationships' => ['orders'],
                'methodCalls' => [],
                'customActions' => [],
                'maxRelationshipDepth' => 2,
            ]],
        ]])->for($this->definition());

        $this->assertSame([Action::Read, Action::Update], $permission->actions);
        $this->assertSame(['id', 'email'], $permission->readable);
        $this->assertSame(['email'], $permission->writable);
        $this->assertSame(['orders'], $permission->relationships);
        $this->assertSame([], $permission->methodCalls);
        $this->assertSame([], $permission->customActions);
        $this->assertSame(2, $permission->maxRelationshipDepth);
    }

    public function test_a_group_cannot_grant_what_the_config_does_not_allow(): void
    {
        $permission = $this->permissions([[
            'resources' => ['customers' => ['actions' => ['read', 'restore', 'custom'], 'relationships' => ['orders', 'internalLogs'], 'readable' => ['id', 'nope']]],
        ]])->for($this->definition());

        $this->assertSame([Action::Read], $permission->actions);
        $this->assertSame(['orders'], $permission->relationships);
        $this->assertSame(['id'], $permission->readable);
    }

    public function test_tokens_can_narrow_a_group_but_never_widen_it(): void
    {
        $group = ['resources' => ['customers' => ['readable' => ['id', 'email'], 'actions' => ['read']]]];
        $token = ['resources' => ['customers' => ['readable' => ['id', 'first_name'], 'actions' => ['read', 'delete']]]];

        $permission = $this->permissions([$group, $token])->for($this->definition());

        $this->assertSame(['id'], $permission->readable);
        $this->assertSame([Action::Read], $permission->actions);
    }

    public function test_depth_is_never_increased_by_a_layer(): void
    {
        $permission = $this->permissions([
            ['resources' => ['customers' => ['maxRelationshipDepth' => 2]]],
            ['resources' => ['customers' => ['maxRelationshipDepth' => 5]]],
        ])->for($this->definition());

        $this->assertSame(2, $permission->maxRelationshipDepth);
    }

    public function test_restricted_fields_must_be_granted_explicitly_by_the_group(): void
    {
        $definition = $this->definition();

        $wildcard = $this->permissions([['resources' => ['customers' => ['readable' => '*']]]])->for($definition);
        $this->assertNotContains('internal_score', $wildcard->readable);

        $explicit = $this->permissions([['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]]])->for($definition);
        $this->assertSame(['id', 'internal_score'], $explicit->readable);

        $tokenOnly = $this->permissions([[], ['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]]])->for($definition);
        $this->assertNotContains('internal_score', $tokenOnly->readable);

        $tokenNarrows = $this->permissions([
            ['resources' => ['customers' => ['readable' => ['id', 'internal_score']]]],
            ['resources' => ['customers' => ['readable' => ['id']]]],
        ])->for($definition);
        $this->assertSame(['id'], $tokenNarrows->readable);
    }

    public function test_resources_not_listed_by_a_layer_are_denied(): void
    {
        $this->assertNull($this->permissions([['resources' => ['orders' => []]]])->for($this->definition()));
        $this->assertNull($this->permissions([[], ['resources' => ['orders' => []]]])->for($this->definition()));
    }

    public function test_the_wildcard_entry_applies_to_unlisted_resources(): void
    {
        $permission = $this->permissions([['resources' => ['*' => ['actions' => ['read']]]]])->for($this->definition());

        $this->assertSame([Action::Read], $permission->actions);
    }

    public function test_an_explicit_entry_beats_the_wildcard(): void
    {
        $permission = $this->permissions([['resources' => ['*' => ['actions' => ['read']], 'customers' => ['actions' => ['delete']]]]])->for($this->definition());

        $this->assertSame([Action::Delete], $permission->actions);
    }

    public function test_actor_placeholders_become_forced_equality_constraints(): void
    {
        $permission = $this->permissions([['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id', 'email' => '@actor.region']]]]])->for($this->definition());

        $conditions = $permission->constraints->nodes[0]->nodes;
        $this->assertSame('assigned_user_id', $conditions[0]->field);
        $this->assertSame(Operator::Eq, $conditions[0]->operator);
        $this->assertSame(7, $conditions[0]->value);
        $this->assertSame('west', $conditions[1]->value);
    }

    public function test_resolved_placeholder_values_are_never_parsed_as_operators(): void
    {
        $actor = new Actor(Actor::TYPE_CLIENT, 1, 'x', ['code' => 'a::null']);
        $permission = $this->permissions([['resources' => ['customers' => ['constraints' => ['email' => '@actor.code']]]]], $actor)->for($this->definition());

        $condition = $permission->constraints->nodes[0]->nodes[0];
        $this->assertSame(Operator::Eq, $condition->operator);
        $this->assertSame('a::null', $condition->value);
    }

    public function test_array_placeholders_become_in_lists(): void
    {
        $actor = new Actor(Actor::TYPE_CLIENT, 1, 'x', ['ids' => [1, 2]]);
        $permission = $this->permissions([['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.ids']]]]], $actor)->for($this->definition());

        $condition = $permission->constraints->nodes[0]->nodes[0];
        $this->assertSame(Operator::In, $condition->operator);
        $this->assertSame([1, 2], $condition->value);
    }

    public function test_unresolvable_placeholders_deny_access(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->permissions([['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.missing']]]]])->for($this->definition());
    }

    public function test_constraints_of_every_layer_are_combined(): void
    {
        $permission = $this->permissions([
            ['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]],
            ['resources' => ['customers' => ['constraints' => ['email' => 'a@b.c']]]],
        ])->for($this->definition());

        $this->assertCount(2, $permission->constraints->nodes);
    }

    public function test_listing_a_resource_grants_no_custom_actions_unless_they_are_named(): void
    {
        $definition = $this->definition();

        $implicit = $this->permissions([['resources' => ['customers' => ['actions' => ['read']]]]])->for($definition);
        $this->assertSame([], $implicit->customActions);

        $wildcard = $this->permissions([['resources' => ['customers' => ['customActions' => '*']]]])->for($definition);
        $this->assertSame(['archive'], $wildcard->customActions);

        $named = $this->permissions([['resources' => ['customers' => ['customActions' => ['archive', 'nope']]]]])->for($definition);
        $this->assertSame(['archive'], $named->customActions);

        $unrestricted = $this->permissions([[]])->for($definition);
        $this->assertSame(['archive'], $unrestricted->customActions);

        $tokenOnly = $this->permissions([[], ['resources' => ['customers' => ['actions' => ['read']]]]])->for($definition);
        $this->assertSame([], $tokenOnly->customActions, 'a token that lists a resource must name the custom actions it keeps');
    }

    public function test_permissions_are_cached_per_resource(): void
    {
        $permissions = $this->permissions([[]]);
        $definition = $this->definition();

        $this->assertSame($permissions->for($definition), $permissions->for($definition));
    }

    public function test_rate_limits_and_quotas_use_the_lowest_value(): void
    {
        $permissions = $this->permissions(
            [['rateLimit' => ['perMinute' => 60], 'quota' => ['daily' => 1000]], ['rateLimit' => ['perMinute' => 90], 'quota' => ['daily' => 500, 'monthly' => 9000]]],
            config: ['rate_limit' => ['per_minute' => 120], 'quota' => ['daily' => 2000, 'monthly' => null]],
        );

        $this->assertSame(60, $permissions->rateLimitPerMinute());
        $this->assertSame(500, $permissions->quotaDaily());
        $this->assertSame(9000, $permissions->quotaMonthly());
    }

    public function test_limits_can_be_unlimited(): void
    {
        $permissions = $this->permissions([[]], config: ['rate_limit' => ['per_minute' => null], 'quota' => ['daily' => null, 'monthly' => null]]);

        $this->assertNull($permissions->rateLimitPerMinute());
        $this->assertNull($permissions->quotaDaily());
        $this->assertNull($permissions->quotaMonthly());
    }

    public function test_the_permission_group_id_is_exposed_for_auditing(): void
    {
        $this->assertSame(3, $this->permissions([[]])->permissionGroupId);
    }

    public function test_resource_permission_helpers(): void
    {
        $permission = $this->permissions([[]])->for($this->definition());

        $this->assertTrue($permission->allows(Action::Delete));
        $this->assertFalse($permission->allows(Action::Restore));
        $this->assertTrue($permission->canRead('email'));
        $this->assertFalse($permission->canRead('password'));
        $this->assertTrue($permission->canWrite('email'));
        $this->assertFalse($permission->canWrite('id'));
        $this->assertTrue($permission->canInclude('orders'));
        $this->assertFalse($permission->canInclude('internalLogs'));
    }

    public function test_access_rules_defaults(): void
    {
        $rules = AccessRules::fromArray(null);

        $this->assertInstanceOf(ResourceRules::class, $rules->forResource('anything'));
        $this->assertNull($rules->rateLimitPerMinute);
        $this->assertNull(AccessRules::unrestricted()->quotaDaily);
        $this->assertNull(AccessRules::fromArray(['resources' => []])->forResource('customers'));
    }

    public function test_resource_rules_accept_the_nested_field_syntax(): void
    {
        $rules = ResourceRules::fromArray(['fields' => ['read' => ['id'], 'write' => ['email']], 'actions' => '*']);

        $this->assertSame(['id'], $rules->readable);
        $this->assertSame(['email'], $rules->writable);
        $this->assertNull($rules->actions);
    }

    public function test_actor_values(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 5, 'Bob', ['team' => ['id' => 9]]);

        $this->assertSame('user:5', $actor->key());
        $this->assertSame(5, $actor->value('id'));
        $this->assertSame('Bob', $actor->value('name'));
        $this->assertSame(Actor::TYPE_USER, $actor->value('type'));
        $this->assertSame(9, $actor->value('team.id'));
        $this->assertNull($actor->value('unknown'));
        $this->assertSame('user:anonymous', (new Actor(Actor::TYPE_USER, null))->key());
    }
}
