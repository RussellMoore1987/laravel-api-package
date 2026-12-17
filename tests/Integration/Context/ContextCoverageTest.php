<?php

namespace CoreIntegration\LaravelApi\Tests\Integration\Context;

use CoreIntegration\LaravelApi\Tests\Integration\ApiIntegrationTestCase;
use CoreIntegration\LaravelApi\Tests\Support\SeedsCoverageCustomers;

class ContextCoverageTest extends ApiIntegrationTestCase
{
    use SeedsCoverageCustomers;

    public function test_coverage_combined_read_properties(): void
    {
        $target = $this->seedCoverageCustomers();
        foreach (['Bo', 'Cy'] as $name) {
            $customer = $this->makeCustomer([
                'first_name' => $name, 'state' => 'UT', 'status' => 'active',
                'customer_type' => 'commercial', 'orders_count' => 8, 'active' => true,
            ]);
            $this->makeOrder($customer, ['status' => 'open']);
        }
        $response = $this->context(['responseMode' => 'dataOnly', 'responseMeta' => ['columns'], 'requests' => [
            'list' => [
                'resource' => 'customers', 'action' => 'get', 'state' => 'UT', 'orders_count' => '5::gte',
                'filter' => ['status' => 'active'], 'filters' => ['customer_type' => 'commercial'],
                'or' => [['active' => true], ['first_name' => 'Nobody']],
                'whereHas' => ['orders' => ['status' => 'open']],
                'include' => ['orders'], 'relationships' => ['orders' => ['status' => 'open', 'columns' => ['id', 'status']]],
                'columns' => ['id', 'first_name', 'last_name'], 'orderBy' => 'first_name::desc',
                'methodCalls' => ['fullName'], 'trashed' => 'only', 'page' => 1, 'perPage' => 2,
            ],
            'single' => ['resource' => 'customers', 'action' => 'get', 'id' => $target->id, 'single' => true, 'trashed' => 'only'],
            'aliases' => ['resource' => 'customers', 'fields' => ['id', 'first_name'], 'sort' => '-first_name', 'limit' => 1, 'offset' => 1],
        ]]);
        $response->assertOk()->assertJsonCount(1, 'data.list.data')
            ->assertJsonPath('data.list.data.0.id', $target->id)
            ->assertJsonPath('data.list.data.0.fullName', 'Ada Target')
            ->assertJsonCount(1, 'data.list.data.0.orders')
            ->assertJsonPath('data.list.data.0.orders.0.status', 'open')
            ->assertJsonPath('data.list.info.pagination.totalItems', 1)
            ->assertJsonPath('data.single.data.id', $target->id)
            ->assertJsonCount(1, 'data.aliases.data')
            ->assertJsonPath('data.aliases.data.0.first_name', 'Bo')
            ->assertJsonStructure(['data' => ['list' => ['info' => ['columns']]]]);
        $this->assertSame(['id', 'status'], array_keys($response->json('data.list.data.0.orders.0')));
        $this->assertSame(['id', 'first_name'], array_keys($response->json('data.aliases.data.0')));
        $this->assertArrayNotHasKey('state', $response->json('data.list.data.0'));
    }

    public function test_coverage_context_write_lifecycle(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'create' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'One', 'notes' => 'old']],
            'update' => ['resource' => 'customers', 'action' => 'update', 'id' => '@create.data.id', 'data' => ['first_name' => 'B']],
            'replace' => ['resource' => 'customers', 'action' => 'update', 'replace' => true, 'id' => '@update.data.id', 'data' => ['first_name' => 'C', 'last_name' => 'Three', 'state' => 'UT']],
            'archive' => ['resource' => 'customers', 'action' => 'custom', 'customAction' => 'archive', 'id' => '@replace.data.id', 'data' => ['reason' => 'coverage']],
            'duplicate' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => '@archive.data.first_name', 'last_name' => 'Duplicate']],
            'merge' => ['resource' => 'customers', 'action' => 'custom', 'customAction' => 'mergeDuplicates', 'data' => ['primaryCustomerId' => '@archive.data.id', 'duplicateCustomerId' => '@duplicate.data.id']],
            'mass' => ['resource' => 'customers', 'action' => 'update', 'state' => '@replace.data.state', 'data' => ['status' => 'inactive']],
            'delete' => ['resource' => 'customers', 'action' => 'delete', 'id' => '@archive.data.id'],
            'restore' => ['resource' => 'customers', 'action' => 'restore', 'id' => '@delete.data.id'],
            'bulkCreate' => ['resource' => 'customers', 'action' => 'create', 'bulk' => true, 'allOrNothing' => true, 'data' => [
                ['first_name' => '@restore.data.first_name', 'last_name' => 'BulkOne'],
                ['first_name' => '@restore.data.first_name', 'last_name' => 'BulkTwo'],
            ]],
            'bulkUpdate' => ['resource' => 'customers', 'action' => 'update', 'bulk' => true, 'data' => [
                ['id' => '@bulkCreate.data.0.data.id', 'data' => ['status' => 'archived']],
                ['id' => '@bulkCreate.data.1.data.id', 'data' => ['status' => 'archived']],
            ]],
            'bulkDelete' => ['resource' => 'customers', 'action' => 'delete', 'bulk' => true, 'ids' => ['@bulkUpdate.data.0.data.id', '@bulkUpdate.data.1.data.id']],
            'final' => ['resource' => 'customers', 'id' => '@bulkDelete.data.0.data.id', 'trashed' => 'only'],
            'restored' => ['resource' => 'customers', 'id' => '@restore.data.id'],
        ]]);

        $response->assertCreated()->assertJsonPath('data.update.data.first_name', 'B')
            ->assertJsonPath('data.replace.data.first_name', 'C')
            ->assertJsonPath('data.replace.data.notes', null)
            ->assertJsonPath('data.archive.data.status', 'archived')
            ->assertJsonPath('data.merge.data.merged', true)
            ->assertJsonPath('data.mass.data.affected', 1)
            ->assertJsonPath('data.delete.data.deleted', true)
            ->assertJsonPath('data.restore.success', true)
            ->assertJsonPath('data.bulkCreate.info.successful', 2)
            ->assertJsonPath('data.bulkUpdate.info.successful', 2)
            ->assertJsonPath('data.bulkDelete.info.successful', 2)
            ->assertJsonPath('data.final.data.status', 'archived')
            ->assertJsonPath('data.restored.data.status', 'inactive');
        $this->assertSoftDeleted('customers', ['id' => $response->json('data.bulkDelete.data.1.data.id')]);
    }
}
