<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\Actor;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Location;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class WriteActionsTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function create(array $data, string $resource = 'customers', ?ApiContext $context = null): ResourceResult
    {
        return $this->runRequest(['action' => 'create', 'data' => $data], $resource, $context);
    }

    // ---------------------------------------------------------------- create

    public function test_it_creates_a_record_and_returns_its_readable_columns(): void
    {
        $result = $this->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'active' => false, 'lifetime_value' => '12.5']);

        $this->assertTrue($result->success);
        $this->assertSame(201, $result->status);
        $this->assertSame('Ada', $result->data['first_name']);
        $this->assertSame('active', $result->data['status'], 'database defaults are loaded');
        $this->assertFalse($result->data['active']);
        $this->assertSame('12.50', $result->data['lifetime_value']);
        $this->assertArrayNotHasKey('password', $result->data);
        $this->assertArrayNotHasKey('internal_score', $result->data);

        $stored = Customer::query()->findOrFail($result->data['id']);
        $this->assertSame('ada@example.com', $stored->email);
        $this->assertFalse($stored->is_admin);
    }

    #[DataProvider('unwritableFields')]
    public function test_unwritable_fields_are_rejected_not_silently_ignored(string $field, mixed $value): void
    {
        $result = $this->create(['first_name' => 'A', 'last_name' => 'B', $field => $value]);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
        $this->assertSame(['This field is not writable.'], $result->errors[$field]);
        $this->assertSame(0, Customer::query()->count());
    }

    /** @return array<string, array{string, mixed}> */
    public static function unwritableFields(): array
    {
        return [
            'primary key' => ['id', 99],
            'read only timestamp' => ['created_at', '2020-01-01 00:00:00'],
            'soft delete column' => ['deleted_at', '2020-01-01 00:00:00'],
            'never exposed' => ['password', 'x'],
            'not configured (mass assignment)' => ['is_admin', true],
            'read only restricted' => ['internal_score', 5],
            'unknown' => ['nonsense', 1],
        ];
    }

    public function test_required_fields_and_types_are_validated(): void
    {
        $result = $this->create(['email' => 'not-an-email-but-fine', 'lifetime_value' => 'abc', 'orders_count' => 'x', 'active' => 'maybe', 'last_order_at' => 'never']);

        $this->assertSame(422, $result->status);
        foreach (['first_name', 'last_name', 'lifetime_value', 'orders_count', 'active', 'last_order_at'] as $field) {
            $this->assertArrayHasKey($field, $result->errors);
            $this->assertIsArray($result->errors[$field]);
        }
        $this->assertArrayNotHasKey('email', $result->errors);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_string_lengths_follow_the_schema(): void
    {
        $result = $this->create(['first_name' => str_repeat('a', 101), 'last_name' => 'B', 'state' => 'UTAH']);

        $this->assertArrayHasKey('first_name', $result->errors);
        $this->assertArrayHasKey('state', $result->errors);
    }

    public function test_array_values_are_rejected_for_scalar_fields(): void
    {
        $result = $this->create(['first_name' => ['a'], 'last_name' => 'B']);

        $this->assertArrayHasKey('first_name', $result->errors);
    }

    public function test_field_level_rules_replace_the_schema_rules(): void
    {
        $result = $this->create(['first_name' => 'A', 'last_name' => 'B', 'status' => 'weird']);
        $this->assertArrayHasKey('status', $result->errors);

        $this->assertTrue($this->create(['first_name' => 'A', 'last_name' => 'B', 'status' => 'archived'])->success);
    }

    public function test_resource_level_rules_apply(): void
    {
        $customer = $this->makeCustomer();

        $bad = $this->create(['customer_id' => $customer->id, 'status' => 'teleported'], 'orders');
        $this->assertArrayHasKey('status', $bad->errors);

        $good = $this->create(['customer_id' => $customer->id, 'status' => 'shipped', 'total' => 15.5], 'orders');
        $this->assertTrue($good->success);
        $this->assertSame('15.50', $good->data['total']);
    }

    public function test_enum_columns_only_accept_their_options(): void
    {
        $this->assertArrayHasKey('size', $this->create(['name' => 'Depot', 'size' => 'huge'], 'locations')->errors);
        $this->assertTrue($this->create(['name' => 'Depot', 'size' => 'small'], 'locations')->success);
    }

    public function test_models_can_add_validation_rules_through_the_contract(): void
    {
        $this->assertArrayHasKey('name', $this->create(['name' => 'ab'], 'locations')->errors);
        $this->assertArrayHasKey('name', $this->create([], 'locations')->errors);

        $location = $this->create(['name' => 'Main'], 'locations');
        $this->assertTrue($location->success);

        $update = $this->runRequest(['action' => 'update', 'id' => $location->data['id'], 'data' => ['name' => 'x']], 'locations');
        $this->assertArrayHasKey('name', $update->errors);
        $this->assertSame('Main', Location::query()->find($location->data['id'])->name);
    }

    public function test_nullable_and_defaulted_fields_are_optional(): void
    {
        $result = $this->create(['first_name' => 'A', 'last_name' => 'B', 'email' => null, 'notes' => null]);

        $this->assertTrue($result->success);
        $this->assertNull($result->data['email']);
    }

    public function test_database_conflicts_are_reported_without_leaking_sql(): void
    {
        $this->create(['first_name' => 'A', 'last_name' => 'B', 'email' => 'dup@example.com']);

        $result = $this->create(['first_name' => 'C', 'last_name' => 'D', 'email' => 'dup@example.com']);

        $this->assertSame(409, $result->status);
        $this->assertSame(['conflict' => ['The request conflicts with existing data.']], $result->errors);
        $this->assertStringNotContainsString('SQL', json_encode($result->errors));
        $this->assertStringNotContainsString('customers', json_encode($result->errors));
    }

    public function test_foreign_key_violations_are_conflicts(): void
    {
        $result = $this->create(['customer_id' => 987654, 'status' => 'open'], 'orders');

        $this->assertSame(409, $result->status);
    }

    public function test_group_equality_constraints_are_forced_onto_new_records(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 7, 'Rep');
        $context = $this->apiContext(['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]], actor: $actor);

        $result = $this->create(['first_name' => 'A', 'last_name' => 'B', 'assigned_user_id' => 999], context: $context);

        $this->assertTrue($result->success);
        $this->assertSame(7, Customer::query()->findOrFail($result->data['id'])->assigned_user_id);
    }

    public function test_creating_requires_the_create_action(): void
    {
        $this->useResources(['customers' => ['model' => Customer::class, 'fields' => ['first_name', 'last_name'], 'actions' => ['create' => false]]]);

        $result = $this->create(['first_name' => 'A', 'last_name' => 'B']);

        $this->assertSame(403, $result->status);
        $this->assertSame(0, Customer::query()->count());

        $this->useResources(static::resources());
        $groupDenied = $this->create(['first_name' => 'A', 'last_name' => 'B'], context: $this->apiContext(['resources' => ['customers' => ['actions' => ['read']]]]));
        $this->assertSame(403, $groupDenied->status);
    }

    public function test_group_writable_lists_limit_what_can_be_written(): void
    {
        $context = $this->apiContext(['resources' => ['customers' => ['writable' => ['first_name', 'last_name']]]]);

        $result = $this->create(['first_name' => 'A', 'last_name' => 'B', 'email' => 'x@y.z'], context: $context);

        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey('email', $result->errors);
    }

    public function test_creations_are_audited(): void
    {
        $context = $this->apiContext();
        $result = $this->create(['first_name' => 'A', 'last_name' => 'B'], context: $context);

        $this->assertSame(['resource' => 'customers', 'action' => 'create', 'ids' => [$result->data['id']], 'success' => true], $context->audit->operations()[0]);
    }

    public function test_failed_requests_are_audited_as_failed(): void
    {
        $context = $this->apiContext();
        $this->create([], context: $context);

        $this->assertFalse($context->audit->operations()[0]['success']);
    }

    // ---------------------------------------------------------------- update

    public function test_patch_changes_only_the_supplied_fields(): void
    {
        $customer = $this->makeCustomer(['first_name' => 'Old', 'last_name' => 'Name', 'state' => 'UT', 'email' => 'old@example.com']);

        $result = $this->runRequest(['action' => 'update', 'id' => $customer->id, 'data' => ['email' => 'new@example.com']]);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->status);
        $this->assertSame('new@example.com', $result->data['email']);

        $stored = $customer->fresh();
        $this->assertSame(['Old', 'Name', 'UT'], [$stored->first_name, $stored->last_name, $stored->state]);
    }

    public function test_patch_does_not_require_required_fields(): void
    {
        $customer = $this->makeCustomer();

        $this->assertTrue($this->runRequest(['action' => 'update', 'id' => $customer->id, 'data' => ['notes' => 'hi']])->success);
    }

    public function test_patch_still_validates_supplied_fields(): void
    {
        $customer = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'update', 'id' => $customer->id, 'data' => ['first_name' => '', 'orders_count' => 'x']]);

        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey('orders_count', $result->errors);
        $this->assertArrayHasKey('first_name', $result->errors);
    }

    public function test_updates_reject_unwritable_fields(): void
    {
        $customer = $this->makeCustomer(['is_admin' => false]);

        foreach (['id' => 5, 'is_admin' => true, 'password' => 'x', 'internal_score' => 1] as $field => $value) {
            $result = $this->runRequest(['action' => 'update', 'id' => $customer->id, 'data' => [$field => $value]]);

            $this->assertSame(422, $result->status, $field);
        }

        $this->assertFalse($customer->fresh()->is_admin);
    }

    public function test_updates_need_data(): void
    {
        $customer = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'update', 'id' => $customer->id]);

        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey('data', $result->errors);
    }

    public function test_updating_a_missing_record_is_not_found(): void
    {
        $this->assertSame(404, $this->runRequest(['action' => 'update', 'id' => 987654, 'data' => ['notes' => 'x']])->status);
    }

    public function test_updates_cannot_touch_records_outside_the_permission_constraints(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 7, 'Rep');
        $theirs = $this->makeCustomer(['assigned_user_id' => 8, 'notes' => 'untouched']);
        $context = $this->apiContext(['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]], actor: $actor);

        $result = $this->runRequest(['action' => 'update', 'id' => $theirs->id, 'data' => ['notes' => 'hacked']], context: $context);

        $this->assertSame(404, $result->status);
        $this->assertSame('untouched', $theirs->fresh()->notes);
    }

    public function test_put_requires_a_complete_representation_and_clears_absent_nullable_fields(): void
    {
        $customer = $this->makeCustomer([
            'state' => 'UT', 'notes' => 'note', 'email' => 'keep@example.com', 'status' => 'inactive',
            'password' => 'hash', 'is_admin' => true, 'customer_type' => 'commercial', 'assigned_user_id' => 3,
        ]);

        $incomplete = $this->runRequest(['action' => 'update', 'replace' => true, 'id' => $customer->id, 'data' => ['first_name' => 'Only']]);
        $this->assertSame(422, $incomplete->status);
        $this->assertArrayHasKey('last_name', $incomplete->errors);

        $result = $this->runRequest(['action' => 'update', 'replace' => true, 'id' => $customer->id, 'data' => ['first_name' => 'New', 'last_name' => 'Name']]);
        $this->assertTrue($result->success);

        $stored = Customer::query()->findOrFail($customer->id);
        $this->assertSame(['New', 'Name'], [$stored->first_name, $stored->last_name]);
        $this->assertNull($stored->state);
        $this->assertNull($stored->notes);
        $this->assertNull($stored->email);
        $this->assertNull($stored->customer_type);
        $this->assertNull($stored->assigned_user_id);
        $this->assertSame('inactive', $stored->status, 'non-nullable fields keep their value');
        $this->assertSame('hash', $stored->password, 'never exposed attributes are not overwritten');
        $this->assertTrue($stored->is_admin, 'unlisted attributes are not overwritten');
    }

    public function test_updates_report_unique_conflicts(): void
    {
        $this->makeCustomer(['email' => 'taken@example.com']);
        $other = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'update', 'id' => $other->id, 'data' => ['email' => 'taken@example.com']]);

        $this->assertSame(409, $result->status);
    }

    // ----------------------------------------------------------- mass update

    public function test_mass_updates_apply_to_filtered_records_only(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makeCustomer(['state' => 'UT']);
        }
        $other = $this->makeCustomer(['state' => 'ID', 'status' => 'active']);

        $result = $this->runRequest(['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'archived']]);

        $this->assertTrue($result->success);
        $this->assertSame(['affected' => 3], $result->data);
        $this->assertSame(3, Customer::query()->where('status', 'archived')->count());
        $this->assertSame('active', $other->fresh()->status);
    }

    public function test_mass_updates_are_disabled_unless_the_resource_allows_them(): void
    {
        $resources = static::resources();
        unset($resources['customers']['allow_mass_update']);
        $this->useResources($resources);
        $this->makeCustomer(['state' => 'UT']);

        $result = $this->runRequest(['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'archived']]);

        $this->assertSame(403, $result->status);
        $this->assertSame(0, Customer::query()->where('status', 'archived')->count());
    }

    public function test_mass_updates_require_a_filter(): void
    {
        $this->makeCustomer();

        $result = $this->runRequest(['action' => 'update', 'data' => ['status' => 'archived']]);

        $this->assertSame(422, $result->status);
        $this->assertArrayHasKey('filters', $result->errors);
        $this->assertSame(0, Customer::query()->where('status', 'archived')->count());
    }

    public function test_mass_updates_are_capped(): void
    {
        config()->set('core-api.limits.max_mass_update', 2);
        foreach (range(1, 3) as $i) {
            $this->makeCustomer(['state' => 'UT']);
        }

        $result = $this->runRequest(['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'archived']]);

        $this->assertSame(422, $result->status);
        $this->assertSame(0, Customer::query()->where('status', 'archived')->count());
    }

    public function test_mass_updates_validate_the_data_and_respect_constraints(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 7, 'Rep');
        $this->makeCustomer(['state' => 'UT', 'assigned_user_id' => 7]);
        $theirs = $this->makeCustomer(['state' => 'UT', 'assigned_user_id' => 8]);
        $context = $this->apiContext(['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]], actor: $actor);

        $invalid = $this->runRequest(['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'weird']], context: $context);
        $this->assertSame(422, $invalid->status);

        $valid = $this->runRequest(['action' => 'update', 'state' => 'UT', 'data' => ['status' => 'archived']], context: $context);
        $this->assertSame(['affected' => 1], $valid->data);
        $this->assertSame('active', $theirs->fresh()->status);
    }

    // ---------------------------------------------------------------- delete

    public function test_deleting_soft_deletes_models_that_use_soft_deletes(): void
    {
        $customer = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'delete', 'id' => $customer->id]);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->status);
        $this->assertSame(['id' => $customer->id, 'deleted' => true], $result->data);
        $this->assertFalse($result->noContent);
        $this->assertNotNull(Customer::withTrashed()->find($customer->id)->deleted_at);
        $this->assertNull(Customer::query()->find($customer->id));
    }

    public function test_deleting_hard_deletes_other_models(): void
    {
        $address = Address::query()->create(['customer_id' => $this->makeCustomer()->id, 'line1' => 'x', 'city' => 'y']);

        $this->runRequest(['action' => 'delete', 'id' => $address->id], 'addresses');

        $this->assertNull(Address::query()->find($address->id));
    }

    public function test_rest_deletes_report_no_content_by_default_and_json_when_configured(): void
    {
        $first = $this->makeCustomer();
        $second = $this->makeCustomer();

        $rest = $this->runRequest(['action' => 'delete', 'id' => $first->id], transport: InternalRequest::TRANSPORT_REST);
        $this->assertSame(204, $rest->status);
        $this->assertTrue($rest->noContent);

        config()->set('core-api.rest.delete_response', 'json');
        $json = $this->runRequest(['action' => 'delete', 'id' => $second->id], transport: InternalRequest::TRANSPORT_REST);
        $this->assertSame(200, $json->status);
        $this->assertFalse($json->noContent);
    }

    public function test_deleting_requires_an_id_and_an_existing_record(): void
    {
        $this->assertSame(422, $this->runRequest(['action' => 'delete'])->status);
        $this->assertSame(404, $this->runRequest(['action' => 'delete', 'id' => 987654])->status);
    }

    public function test_deleting_can_be_disabled_and_respects_constraints(): void
    {
        $actor = new Actor(Actor::TYPE_USER, 7, 'Rep');
        $theirs = $this->makeCustomer(['assigned_user_id' => 8]);

        $constrained = $this->apiContext(['resources' => ['customers' => ['constraints' => ['assigned_user_id' => '@actor.id']]]], actor: $actor);
        $this->assertSame(404, $this->runRequest(['action' => 'delete', 'id' => $theirs->id], context: $constrained)->status);

        $noDelete = $this->apiContext(['resources' => ['customers' => ['actions' => ['read', 'update']]]]);
        $this->assertSame(403, $this->runRequest(['action' => 'delete', 'id' => $theirs->id], context: $noDelete)->status);

        $this->assertNull($theirs->fresh()->deleted_at);
    }

    // --------------------------------------------------------------- restore

    public function test_soft_deleted_records_can_be_restored(): void
    {
        $customer = $this->makeCustomer(['last_name' => 'Back']);
        $customer->delete();

        $result = $this->runRequest(['action' => 'restore', 'id' => $customer->id]);

        $this->assertTrue($result->success);
        $this->assertSame('Back', $result->data['last_name']);
        $this->assertNull($result->data['deleted_at']);
        $this->assertNull($customer->fresh()->deleted_at);
    }

    public function test_only_deleted_records_can_be_restored(): void
    {
        $customer = $this->makeCustomer();

        $this->assertSame(404, $this->runRequest(['action' => 'restore', 'id' => $customer->id])->status);
        $this->assertSame(422, $this->runRequest(['action' => 'restore'])->status);
    }

    public function test_restore_is_unavailable_without_soft_deletes_or_permission(): void
    {
        $this->assertSame(403, $this->runRequest(['action' => 'restore', 'id' => 1], 'addresses')->status);

        $customer = $this->makeCustomer();
        $customer->delete();
        $context = $this->apiContext(['resources' => ['customers' => ['actions' => ['read', 'delete']]]]);

        $this->assertSame(403, $this->runRequest(['action' => 'restore', 'id' => $customer->id], context: $context)->status);
        $this->assertNotNull($customer->fresh()?->deleted_at ?? Customer::withTrashed()->find($customer->id)->deleted_at);
    }

    // --------------------------------------------------------- custom actions

    public function test_record_custom_actions(): void
    {
        $customer = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'custom', 'customAction' => 'archive', 'id' => $customer->id, 'data' => ['reason' => 'duplicate']]);

        $this->assertTrue($result->success, json_encode($result->errors));
        $this->assertSame('archived', $result->data['status']);
        $this->assertSame('duplicate', $customer->fresh()->notes);
    }

    public function test_collection_custom_actions_receive_validated_input_and_the_actor(): void
    {
        $primary = $this->makeCustomer();
        $duplicate = $this->makeCustomer();

        $result = $this->runRequest(['action' => 'custom', 'customAction' => 'mergeDuplicates', 'data' => [
            'primaryCustomerId' => $primary->id, 'duplicateCustomerId' => $duplicate->id, 'ignored' => 'extra',
        ]]);

        $this->assertSame(['merged' => true, 'primaryCustomerId' => $primary->id, 'actor' => 'api_client'], $result->data);
        $this->assertNotNull(Customer::withTrashed()->find($duplicate->id)->deleted_at);
    }

    public function test_custom_action_input_is_validated(): void
    {
        $missing = $this->runRequest(['action' => 'custom', 'customAction' => 'mergeDuplicates', 'data' => []]);
        $this->assertSame(422, $missing->status);
        $this->assertArrayHasKey('primaryCustomerId', $missing->errors);

        $customer = $this->makeCustomer();
        $tooLong = $this->runRequest(['action' => 'custom', 'customAction' => 'archive', 'id' => $customer->id, 'data' => ['reason' => str_repeat('x', 201)]]);
        $this->assertSame(422, $tooLong->status);
        $this->assertSame('active', $customer->fresh()->status);
    }

    public function test_custom_action_scope_is_enforced(): void
    {
        $customer = $this->makeCustomer();

        $this->assertArrayHasKey('id', $this->runRequest(['action' => 'custom', 'customAction' => 'archive'])->errors);
        $this->assertArrayHasKey('id', $this->runRequest(['action' => 'custom', 'customAction' => 'mergeDuplicates', 'id' => $customer->id, 'data' => ['primaryCustomerId' => 1, 'duplicateCustomerId' => 2]])->errors);
        $this->assertSame(404, $this->runRequest(['action' => 'custom', 'customAction' => 'archive', 'id' => 987654])->status);
    }

    public function test_unknown_and_unpermitted_custom_actions_are_refused(): void
    {
        $customer = $this->makeCustomer();

        $unknown = $this->runRequest(['action' => 'custom', 'customAction' => 'dropDatabase', 'id' => $customer->id]);
        $this->assertSame(404, $unknown->status);

        $context = $this->apiContext(['resources' => ['customers' => ['customActions' => ['mergeDuplicates']]]]);
        $forbidden = $this->runRequest(['action' => 'custom', 'customAction' => 'archive', 'id' => $customer->id], context: $context);
        $this->assertSame(403, $forbidden->status);
        $this->assertSame('active', $customer->fresh()->status);
    }

    public function test_custom_actions_are_audited_by_name(): void
    {
        $context = $this->apiContext();
        $customer = $this->makeCustomer();

        $this->runRequest(['action' => 'custom', 'customAction' => 'archive', 'id' => $customer->id], context: $context);

        $operation = $context->audit->operations()[0];
        $this->assertSame('custom', $operation['action']);
        $this->assertSame('archive', $operation['custom_action']);
    }

    // ------------------------------------------------------------------ bulk

    public function test_bulk_create_all_or_nothing_succeeds(): void
    {
        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One'],
            ['first_name' => 'B', 'last_name' => 'Two'],
        ]]);

        $this->assertTrue($result->success);
        $this->assertSame(201, $result->status);
        $this->assertSame([0, 1], array_column($result->data, 'index'));
        $this->assertSame('Two', $result->data[1]['record']['last_name']);
        $this->assertSame(['total' => 2, 'successful' => 2, 'failed' => 0, 'allOrNothing' => true], $result->summary);
        $this->assertSame(2, Customer::query()->count());
    }

    public function test_bulk_create_all_or_nothing_rolls_everything_back(): void
    {
        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One'],
            ['first_name' => 'B'],
            ['first_name' => 'C', 'last_name' => 'Three'],
        ]]);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->status);
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame([false, false, false], array_column($result->data, 'success'));
        $this->assertArrayHasKey('transaction', $result->data[0]['errors']);
        $this->assertArrayHasKey('last_name', $result->data[1]['errors']);
        $this->assertArrayHasKey('transaction', $result->data[2]['errors']);
        $this->assertSame(['total' => 3, 'successful' => 0, 'failed' => 3, 'allOrNothing' => true], $result->summary);
    }

    public function test_bulk_create_with_partial_success(): void
    {
        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'allOrNothing' => false, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One'],
            ['first_name' => 'B'],
        ]]);

        $this->assertFalse($result->success);
        $this->assertSame(200, $result->status);
        $this->assertTrue($result->data[0]['success']);
        $this->assertFalse($result->data[1]['success']);
        $this->assertArrayHasKey('last_name', $result->data[1]['errors']);
        $this->assertSame(['total' => 2, 'successful' => 1, 'failed' => 1, 'allOrNothing' => false], $result->summary);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_bulk_where_every_item_fails_reports_the_failure_status(): void
    {
        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'allOrNothing' => false, 'data' => [['first_name' => 'A'], ['first_name' => 'B']]]);

        $this->assertSame(422, $result->status);
        $this->assertSame(0, $result->summary['successful']);
    }

    public function test_bulk_conflicts_do_not_abort_partial_runs(): void
    {
        $this->makeCustomer(['email' => 'taken@example.com']);

        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'allOrNothing' => false, 'data' => [
            ['first_name' => 'A', 'last_name' => 'One', 'email' => 'taken@example.com'],
            ['first_name' => 'B', 'last_name' => 'Two', 'email' => 'free@example.com'],
        ]]);

        $this->assertArrayHasKey('conflict', $result->data[0]['errors']);
        $this->assertTrue($result->data[1]['success']);
    }

    public function test_bulk_update(): void
    {
        $a = $this->makeCustomer(['status' => 'active']);
        $b = $this->makeCustomer(['status' => 'active']);

        $result = $this->runRequest(['action' => 'update', 'bulk' => true, 'data' => [
            ['id' => $a->id, 'data' => ['status' => 'inactive']],
            ['id' => $b->id, 'data' => ['status' => 'archived']],
        ]]);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->status);
        $this->assertSame(['inactive', 'archived'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_bulk_update_all_or_nothing_rolls_back_on_a_missing_record(): void
    {
        $a = $this->makeCustomer(['status' => 'active']);

        $result = $this->runRequest(['action' => 'update', 'bulk' => true, 'data' => [
            ['id' => $a->id, 'data' => ['status' => 'inactive']],
            ['id' => 987654, 'data' => ['status' => 'inactive']],
        ]]);

        $this->assertSame(404, $result->status);
        $this->assertSame('active', $a->fresh()->status);
    }

    public function test_bulk_delete(): void
    {
        $ids = [$this->makeCustomer()->id, $this->makeCustomer()->id, $this->makeCustomer()->id];

        $result = $this->runRequest(['action' => 'delete', 'bulk' => true, 'ids' => $ids], transport: InternalRequest::TRANSPORT_REST);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->status, 'bulk deletes report per-item results instead of 204');
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(3, Customer::onlyTrashed()->count());
    }

    public function test_bulk_operations_check_the_action_permission_once(): void
    {
        $context = $this->apiContext(['resources' => ['customers' => ['actions' => ['read']]]]);

        $result = $this->runRequest(['action' => 'create', 'bulk' => true, 'data' => [['first_name' => 'A', 'last_name' => 'B']]], context: $context);

        $this->assertSame(403, $result->status);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_rolled_back_bulk_operations_are_marked_failed_in_the_audit_trail(): void
    {
        $context = $this->apiContext();

        $this->runRequest(['action' => 'create', 'bulk' => true, 'data' => [['first_name' => 'A', 'last_name' => 'B'], ['first_name' => 'C']]], context: $context);

        foreach ($context->audit->operations() as $operation) {
            $this->assertFalse($operation['success']);
        }
    }

    public function test_orders_can_be_created_with_related_ids(): void
    {
        $customer = $this->makeCustomer();

        $result = $this->create(['customer_id' => $customer->id, 'status' => 'open', 'total' => 10], 'orders');

        $this->assertTrue($result->success);
        $this->assertSame(1, Order::query()->where('customer_id', $customer->id)->count());
    }
}
