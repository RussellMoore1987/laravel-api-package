<?php

namespace CoreIntegration\LaravelApi\Tests\Component;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\FieldType;
use CoreIntegration\LaravelApi\Enums\Operator;
use CoreIntegration\LaravelApi\Exceptions\InvalidConfigurationException;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Exceptions\UnsafeModeException;
use CoreIntegration\LaravelApi\Resources\ResourceDefinition;
use CoreIntegration\LaravelApi\Resources\ResourceFactory;
use CoreIntegration\LaravelApi\Resources\ResourceRegistry;
use CoreIntegration\LaravelApi\Tests\Fixtures\Actions\ArchiveCustomer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Location;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Product;
use CoreIntegration\LaravelApi\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

class ResourceFactoryTest extends TestCase
{
    private function factory(): ResourceFactory
    {
        return $this->app->make(ResourceFactory::class);
    }

    /** @param array<string, mixed> $spec */
    private function build(array $spec, string $name = 'things'): ResourceDefinition
    {
        return $this->factory()->build($name, $spec + ['model' => Customer::class]);
    }

    public function test_types_are_taken_from_casts_and_the_schema(): void
    {
        $definition = $this->factory()->build('customers', static::resources()['customers']);

        $this->assertSame(FieldType::Integer, $definition->field('id')->type);
        $this->assertSame(FieldType::String, $definition->field('first_name')->type);
        $this->assertSame(100, $definition->field('first_name')->length);
        $this->assertSame(FieldType::Boolean, $definition->field('active')->type);
        $this->assertSame(FieldType::Numeric, $definition->field('lifetime_value')->type);
        $this->assertSame(FieldType::Text, $definition->field('notes')->type);
        $this->assertSame(FieldType::DateTime, $definition->field('last_order_at')->type);
        $this->assertFalse($definition->field('first_name')->nullable);
        $this->assertTrue($definition->field('email')->nullable);
        $this->assertTrue($definition->field('status')->hasDefault);
    }

    public function test_enum_columns_expose_their_options(): void
    {
        $definition = $this->factory()->build('locations', static::resources()['locations']);

        $this->assertSame(['small', 'large'], $definition->field('size')->options);
        $this->assertTrue($definition->field('size')->nullable);
    }

    public function test_primary_keys_are_read_only_by_default(): void
    {
        $definition = $this->build(['fields' => ['id', 'first_name']]);

        $this->assertTrue($definition->field('id')->autoIncrement);
        $this->assertTrue($definition->field('id')->readable);
        $this->assertFalse($definition->field('id')->writable);
        $this->assertTrue($definition->field('first_name')->writable);
    }

    public function test_field_shorthand_flags(): void
    {
        $definition = $this->build(['fields' => [
            'id::r',
            'first_name::w',
            'last_name::r,w,eq,in',
            'email::eq,contains',
            'state::restricted',
        ]]);

        $this->assertSame([true, false], [$definition->field('id')->readable, $definition->field('id')->writable]);
        $this->assertSame([false, true], [$definition->field('first_name')->readable, $definition->field('first_name')->writable]);
        $this->assertSame([true, true], [$definition->field('last_name')->readable, $definition->field('last_name')->writable]);
        $this->assertSame([Operator::Eq, Operator::In], $definition->field('last_name')->operators);
        $this->assertSame([Operator::Eq, Operator::Contains], $definition->field('email')->operators);
        $this->assertTrue($definition->field('state')->restricted);
    }

    public function test_fields_default_to_all_operators_for_their_type(): void
    {
        $definition = $this->build(['fields' => ['lifetime_value', 'first_name']]);

        $this->assertSame(Operator::forType(FieldType::Numeric), $definition->field('lifetime_value')->operators);
        $this->assertSame(Operator::forType(FieldType::String), $definition->field('first_name')->operators);
    }

    public function test_array_field_options(): void
    {
        $definition = $this->build(['fields' => [
            'first_name' => ['readable' => true, 'writable' => false, 'operators' => ['eq'], 'sortable' => false, 'rules' => 'required|max:5', 'form' => ['label' => 'Given name']],
            'password' => ['never_expose' => true],
            'notes' => ['neverExpose' => true],
            'internal_score' => ['restricted' => true],
            'active' => ['type' => 'string'],
        ]]);

        $name = $definition->field('first_name');
        $this->assertFalse($name->writable);
        $this->assertFalse($name->sortable);
        $this->assertSame('required|max:5', $name->rules);
        $this->assertSame(['label' => 'Given name'], $name->form);

        $this->assertTrue($definition->field('password')->neverExposed);
        $this->assertFalse($definition->field('password')->readable);
        $this->assertSame([], $definition->field('password')->operators);
        $this->assertTrue($definition->field('notes')->neverExposed);
        $this->assertSame(FieldType::String, $definition->field('active')->type);
        $this->assertNotContains('password', $definition->readableFieldNames());
        $this->assertNotContains('notes', $definition->readableFieldNames());
    }

    public function test_actions_default_to_open_and_restore_follows_soft_deletes(): void
    {
        $customers = $this->build(['fields' => ['id']]);
        $this->assertSame([Action::Read, Action::Create, Action::Update, Action::Delete, Action::Restore], $customers->actions);

        $addresses = $this->factory()->build('addresses', ['model' => Address::class, 'fields' => ['id']]);
        $this->assertSame([Action::Read, Action::Create, Action::Update, Action::Delete], $addresses->actions);
    }

    public function test_actions_can_be_disabled_individually(): void
    {
        $definition = $this->build(['fields' => ['id'], 'actions' => ['delete' => false, 'create' => false, 'get' => true]]);

        $this->assertTrue($definition->allows(Action::Read));
        $this->assertTrue($definition->allows(Action::Update));
        $this->assertFalse($definition->allows(Action::Delete));
        $this->assertFalse($definition->allows(Action::Create));
    }

    public function test_unlisted_relationships_are_not_exposed(): void
    {
        $this->assertSame([], $this->build(['fields' => ['id']])->relationships);
        $this->assertSame(['orders'], $this->build(['fields' => ['id'], 'relationships' => ['orders']])->relationships);
    }

    public function test_method_calls_custom_actions_and_options_are_parsed(): void
    {
        $definition = $this->build([
            'fields' => ['id'],
            'method_calls' => ['fullName', 'lifetime' => 'lifetimeValueTotal'],
            'custom_actions' => [
                'archive' => ['handler' => ArchiveCustomer::class, 'scope' => 'record', 'rules' => ['reason' => 'string']],
                'plain' => ArchiveCustomer::class,
            ],
            'rules' => ['first_name' => 'required'],
            'allow_mass_update' => true,
            'default_per_page' => 10,
            'max_per_page' => 20,
        ]);

        $this->assertSame(['fullName' => 'fullName', 'lifetime' => 'lifetimeValueTotal'], $definition->methodCalls);
        $this->assertTrue($definition->customActions['archive']->isRecordScoped());
        $this->assertSame(['reason' => 'string'], $definition->customActions['archive']->rules);
        $this->assertTrue($definition->customActions['plain']->isRecordScoped());
        $this->assertTrue($definition->allowMassUpdate);
        $this->assertSame([10, 20], [$definition->defaultPerPage, $definition->maxPerPage]);
        $this->assertSame(['first_name' => 'required'], $definition->rules);
        $this->assertFalse($definition->unsafe);
        $this->assertSame('customers', $definition->table);
        $this->assertSame('id', $definition->primaryKey);
        $this->assertSame('customers.id', $definition->qualify('id'));
    }

    public function test_mass_update_is_disabled_by_default(): void
    {
        $this->assertFalse($this->build(['fields' => ['id']])->allowMassUpdate);
    }

    /** @param array<string, mixed> $spec */
    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configurations_are_rejected(array $spec, string $name = 'things'): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->factory()->build($name, $spec);
    }

    /** @return array<string, array{array<string, mixed>, 2?: string}> */
    public static function invalidConfigurations(): array
    {
        $base = ['model' => Customer::class, 'fields' => ['id']];

        return [
            'missing model' => [['fields' => ['id']]],
            'model is not a class' => [['model' => 'Nope\\Missing', 'fields' => ['id']]],
            'model is not eloquent' => [['model' => stdClass::class, 'fields' => ['id']]],
            'unknown column' => [['model' => Customer::class, 'fields' => ['id', 'not_a_column']]],
            'unknown option token' => [['model' => Customer::class, 'fields' => ['id::x']]],
            'operator not valid for type' => [['model' => Customer::class, 'fields' => ['id::contains']]],
            'unknown operator' => [['model' => Customer::class, 'fields' => ['first_name' => ['operators' => ['regexp']]]]],
            'unknown field type' => [['model' => Customer::class, 'fields' => ['first_name' => ['type' => 'blob']]]],
            'invalid field entry' => [['model' => Customer::class, 'fields' => [5]]],
            'unknown action' => [$base + ['actions' => ['truncate' => true]]],
            'custom is not a config action' => [$base + ['actions' => ['custom' => true]]],
            'relationship without method' => [$base + ['relationships' => ['nope']]],
            'relationship with unsafe name' => [$base + ['relationships' => ['orders;x']]],
            'method call without target' => [$base + ['method_calls' => ['x' => 'doesNotExist']]],
            'method call with unsafe name' => [$base + ['method_calls' => ['x y' => 'fullName']]],
            'custom action without handler' => [$base + ['custom_actions' => ['x' => ['scope' => 'record']]]],
            'custom action handler of wrong type' => [$base + ['custom_actions' => ['x' => ['handler' => stdClass::class]]]],
            'custom action bad scope' => [$base + ['custom_actions' => ['x' => ['handler' => ArchiveCustomer::class, 'scope' => 'galaxy']]]],
            'reserved resource name' => [$base, 'context'],
            'invalid resource name' => [$base, 'bad name'],
            'numeric resource name' => [$base, '1things'],
        ];
    }

    public function test_models_without_fields_require_unsafe_mode(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->factory()->build('customers', ['model' => Customer::class]);
    }

    public function test_a_bare_class_name_is_the_same_as_a_model_without_fields(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->factory()->build('customers', Customer::class);
    }

    public function test_unsafe_mode_exposes_everything_except_hidden_columns(): void
    {
        config()->set('core-api.unsafeModeOn', true);

        $definition = $this->factory()->build('customers', ['model' => Customer::class]);

        $this->assertTrue($definition->unsafe);
        $this->assertTrue($definition->field('first_name')->writable);
        $this->assertFalse($definition->field('id')->writable);
        $this->assertFalse($definition->field('created_at')->writable);
        $this->assertFalse($definition->field('deleted_at')->writable);
        $this->assertTrue($definition->field('password')->neverExposed);
        $this->assertNotContains('password', $definition->readableFieldNames());
        $this->assertEqualsCanonicalizing(['addresses', 'orders', 'internalLogs'], $definition->relationships);
        $this->assertContains(Action::Delete, $definition->actions);
    }

    public function test_unsafe_mode_can_still_restrict_relationships(): void
    {
        config()->set('core-api.unsafeModeOn', true);

        $definition = $this->factory()->build('customers', ['model' => Customer::class, 'relationships' => ['orders']]);

        $this->assertSame(['orders'], $definition->relationships);
    }

    public function test_unsafe_mode_is_refused_in_production(): void
    {
        config()->set('core-api.unsafeModeOn', true);
        $this->app['env'] = 'production';

        try {
            $this->factory()->build('customers', ['model' => Customer::class]);
            $this->fail('Expected UnsafeModeException');
        } catch (UnsafeModeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_explicit_resources_still_work_in_production_with_unsafe_mode_on(): void
    {
        config()->set('core-api.unsafeModeOn', true);
        $this->app['env'] = 'production';

        try {
            $definition = $this->factory()->build('addresses', ['model' => Address::class, 'fields' => ['id']]);
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertFalse($definition->unsafe);
    }

    public function test_registry_builds_lazily_and_caches(): void
    {
        $registry = $this->app->make(ResourceRegistry::class);

        $this->assertTrue($registry->has('customers'));
        $this->assertFalse($registry->has('ghosts'));
        $this->assertContains('orderItems', $registry->names());
        $this->assertSame($registry->get('customers'), $registry->get('customers'));
    }

    public function test_registry_reports_unknown_resources_as_not_found(): void
    {
        try {
            $this->app->make(ResourceRegistry::class)->get('ghosts');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException $e) {
            $this->assertSame(404, $e->status());
            $this->assertArrayHasKey('resource', $e->errors());
        }
    }

    public function test_registry_resolves_definitions_by_model_class(): void
    {
        $registry = $this->app->make(ResourceRegistry::class);

        $this->assertSame('orders', $registry->forModel(Order::class)->name);
        $this->assertSame('products', $registry->forModel(Product::class)->name);
    }

    public function test_registry_does_not_expose_unlisted_models(): void
    {
        $this->useResources(['customers' => static::resources()['customers']]);

        $this->assertNull($this->app->make(ResourceRegistry::class)->forModel(Location::class));
    }

    public function test_registry_creates_ad_hoc_definitions_for_unlisted_models_only_in_unsafe_mode(): void
    {
        config()->set('core-api.unsafeModeOn', true);
        $this->useResources(['customers' => static::resources()['customers']]);

        $definition = $this->app->make(ResourceRegistry::class)->forModel(Location::class);

        $this->assertSame('locations', $definition->name);
        $this->assertTrue($definition->unsafe);
    }

    public function test_registry_rejects_a_malformed_models_config(): void
    {
        config()->set('core-api.models', 'oops');
        $this->app->forgetInstance(ResourceRegistry::class);

        $this->expectException(InvalidConfigurationException::class);

        $this->app->make(ResourceRegistry::class)->names();
    }

    public function test_definitions_build_models_and_queries(): void
    {
        $definition = $this->factory()->build('customers', static::resources()['customers']);

        $this->assertInstanceOf(Customer::class, $definition->newModel());
        $this->assertSame('customers', $definition->newQuery()->getModel()->getTable());
    }
}
