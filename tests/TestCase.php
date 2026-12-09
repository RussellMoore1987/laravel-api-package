<?php

namespace CoreIntegration\LaravelApi\Tests;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Auth\AccessRules;
use CoreIntegration\LaravelApi\Auth\Actor;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Auth\EffectivePermissions;
use CoreIntegration\LaravelApi\Execution\QueryEngine;
use CoreIntegration\LaravelApi\LaravelApiServiceProvider;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use CoreIntegration\LaravelApi\Parsing\FilterParser;
use CoreIntegration\LaravelApi\Parsing\RequestNormalizer;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Resources\ResourceRegistry;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Tests\Fixtures\Actions\ArchiveCustomer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Actions\MergeDuplicates;
use CoreIntegration\LaravelApi\Tests\Fixtures\Actions\OrderCountCall;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Address;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Location;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Order;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\OrderItem;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Product;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Tag;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [SanctumServiceProvider::class, LaravelApiServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];

        $config->set('database.default', 'mysql');
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        $config->set('auth.providers.users.model', TestUser::class);
        $config->set('core-api.models', static::resources());
        $config->set('core-api.rate_limit.per_minute', 120);

        // Registered on the migrator (not via loadMigrationsFrom) so the schema is built once per run, not per test.
        $app->afterResolving('migrator', function ($migrator) {
            $migrator->path(__DIR__.'/../vendor/laravel/sanctum/database/migrations');
            $migrator->path(__DIR__.'/Fixtures/database/migrations');
        });
    }

    /** @return array<string, mixed> */
    public static function resources(): array
    {
        return [
            'customers' => [
                'model' => Customer::class,
                'fields' => [
                    'id::r',
                    'first_name',
                    'last_name',
                    'email' => ['operators' => ['eq', 'contains', 'null', 'notNull']],
                    'status' => ['operators' => ['eq', 'neq', 'in', 'notIn'], 'rules' => 'in:active,inactive,archived'],
                    'state',
                    'customer_type',
                    'active',
                    'lifetime_value',
                    'orders_count',
                    'last_order_at',
                    'assigned_user_id',
                    'internal_score' => ['readable' => true, 'writable' => false, 'restricted' => true],
                    'notes',
                    'password' => ['never_expose' => true],
                    'created_at::r',
                    'updated_at::r',
                    'deleted_at::r',
                ],
                'relationships' => ['addresses', 'orders'],
                'method_calls' => ['fullName', 'lifetime' => 'lifetimeValueTotal', 'orderCount' => OrderCountCall::class],
                'custom_actions' => [
                    'archive' => ['handler' => ArchiveCustomer::class, 'scope' => 'record', 'rules' => ['reason' => 'nullable|string|max:200']],
                    'mergeDuplicates' => [
                        'handler' => MergeDuplicates::class,
                        'scope' => 'collection',
                        'rules' => ['primaryCustomerId' => 'required|integer', 'duplicateCustomerId' => 'required|integer'],
                    ],
                ],
                'allow_mass_update' => true,
            ],
            'addresses' => [
                'model' => Address::class,
                'fields' => ['id::r', 'customer_id', 'line1', 'city', 'state', 'postal_code'],
            ],
            'orders' => [
                'model' => Order::class,
                'fields' => ['id::r', 'customer_id', 'status', 'total', 'created_at::r', 'updated_at::r'],
                'relationships' => ['customer', 'items'],
                'rules' => ['status' => 'in:pending,open,processing,shipped,cancelled'],
            ],
            'orderItems' => [
                'model' => OrderItem::class,
                'fields' => ['id::r', 'order_id', 'product_id', 'quantity', 'price'],
                'relationships' => ['order', 'product'],
            ],
            'products' => [
                'model' => Product::class,
                'fields' => ['id::r', 'name', 'sku', 'price', 'quantity', 'active'],
                'relationships' => ['tags'],
                'max_per_page' => 50,
            ],
            'tags' => [
                'model' => Tag::class,
                'fields' => ['id::r', 'name'],
            ],
            'locations' => [
                'model' => Location::class,
                'fields' => ['id::r', 'name', 'type', 'size', 'active'],
            ],
        ];
    }

    /** Rebuilds exposure definitions after a test changed the configuration. */
    protected function useResources(array $resources): void
    {
        config()->set('core-api.models', $resources);
        $this->app->forgetInstance(ResourceRegistry::class);
    }

    /** @param array<string, mixed> $rules permission group rules; an empty array means "no narrowing" */
    protected function createGroup(array $rules = [], string $name = 'Test group'): PermissionGroup
    {
        return PermissionGroup::query()->create(['name' => $name.'-'.uniqid(), 'rules' => $rules]);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $restrictions  token restrictions
     * @return array{0: ApiClient, 1: string} client and plain text token
     */
    protected function createClient(array $rules = [], array $restrictions = [], ?PermissionGroup $group = null): array
    {
        $client = ApiClient::query()->create([
            'name' => 'Integration '.uniqid(),
            'permission_group_id' => ($group ?? $this->createGroup($rules))->getKey(),
        ]);

        $issued = $this->app->make(ApiTokenManager::class)->issue($client, 'test token', null, $restrictions);

        return [$client, $issued->plainText];
    }

    /** Authenticates subsequent requests with a fresh API client token. */
    protected function actAsClient(array $rules = [], array $restrictions = []): string
    {
        [, $token] = $this->createClient($rules, $restrictions);
        $this->useToken($token);

        return $token;
    }

    protected function useToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    /**
     * An in-process request context (no HTTP) for component tests.
     *
     * @param  array<string, mixed>  $rules  permission group rules
     * @param  array<string, mixed>|null  $restrictions  token restrictions
     */
    protected function apiContext(array $rules = [], ?array $restrictions = null, ?Actor $actor = null): ApiContext
    {
        $layers = [AccessRules::fromArray($rules)];

        if ($restrictions !== null) {
            $layers[] = AccessRules::fromArray($restrictions);
        }

        $context = new ApiContext;
        $context->actor = $actor ?? new Actor(Actor::TYPE_CLIENT, 1, 'Test client');
        $context->permissions = new EffectivePermissions(
            $context->actor,
            $layers,
            $this->app->make(FilterParser::class),
            $this->app->make(ApiConfig::class),
        );

        return $context;
    }

    /** @param array<string, mixed> $raw */
    protected function runRequest(array $raw, string $name = 'customers', ?ApiContext $context = null, string $transport = InternalRequest::TRANSPORT_CONTEXT): ResourceResult
    {
        $request = $this->app->make(RequestNormalizer::class)->normalize($name, $raw, $transport);

        return $this->app->make(QueryEngine::class)->execute($request, $context ?? $this->apiContext());
    }

    protected function makeCustomer(array $attributes = []): Customer
    {
        return Customer::query()->create($attributes + [
            'first_name' => 'John',
            'last_name' => 'Smith',
            'email' => 'john'.uniqid().'@example.com',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    protected function makeOrder(Customer $customer, array $attributes = []): Order
    {
        return Order::query()->create($attributes + ['customer_id' => $customer->getKey(), 'status' => 'open', 'total' => 100]);
    }

    protected function makeProduct(array $attributes = []): Product
    {
        return Product::query()->create($attributes + ['name' => 'Widget', 'sku' => 'SKU-'.uniqid(), 'price' => 9.99]);
    }
}
