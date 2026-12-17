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
        $response->assertOk()->assertJsonCount(1, 'results.list.records')
            ->assertJsonPath('results.list.records.0.id', $target->id)
            ->assertJsonPath('results.list.records.0.fullName', 'Ada Target')
            ->assertJsonCount(1, 'results.list.records.0.orders')
            ->assertJsonPath('results.list.records.0.orders.0.status', 'open')
            ->assertJsonPath('results.list.info.pagination.totalItems', 1)
            ->assertJsonPath('results.single.record.id', $target->id)
            ->assertJsonCount(1, 'results.aliases.records')
            ->assertJsonPath('results.aliases.records.0.first_name', 'Bo')
            ->assertJsonStructure(['results' => ['list' => ['info' => ['columns']]]]);
        $this->assertSame(['id', 'status'], array_keys($response->json('results.list.records.0.orders.0')));
        $this->assertSame(['id', 'first_name'], array_keys($response->json('results.aliases.records.0')));
        $this->assertArrayNotHasKey('state', $response->json('results.list.records.0'));
    }

    public function test_coverage_context_write_lifecycle(): void
    {
        $response = $this->context(['responseMode' => 'dataOnlySlim', 'requests' => [
            'create' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => 'A', 'last_name' => 'One', 'notes' => 'old']],
            'update' => ['resource' => 'customers', 'action' => 'update', 'id' => '@create.record.id', 'data' => ['first_name' => 'B']],
            'replace' => ['resource' => 'customers', 'action' => 'update', 'replace' => true, 'id' => '@update.record.id', 'data' => ['first_name' => 'C', 'last_name' => 'Three', 'state' => 'UT']],
            'archive' => ['resource' => 'customers', 'action' => 'custom', 'customAction' => 'archive', 'id' => '@replace.record.id', 'data' => ['reason' => 'coverage']],
            'duplicate' => ['resource' => 'customers', 'action' => 'create', 'data' => ['first_name' => '@archive.result.first_name', 'last_name' => 'Duplicate']],
            'merge' => ['resource' => 'customers', 'action' => 'custom', 'customAction' => 'mergeDuplicates', 'data' => ['primaryCustomerId' => '@archive.result.id', 'duplicateCustomerId' => '@duplicate.record.id']],
            'mass' => ['resource' => 'customers', 'action' => 'update', 'state' => '@replace.record.state', 'data' => ['status' => 'inactive']],
            'delete' => ['resource' => 'customers', 'action' => 'delete', 'id' => '@archive.result.id'],
            'restore' => ['resource' => 'customers', 'action' => 'restore', 'id' => '@delete.record.id'],
            'bulkCreate' => ['resource' => 'customers', 'action' => 'create', 'bulk' => true, 'allOrNothing' => true, 'data' => [
                ['first_name' => '@restore.record.first_name', 'last_name' => 'BulkOne'],
                ['first_name' => '@restore.record.first_name', 'last_name' => 'BulkTwo'],
            ]],
            'bulkUpdate' => ['resource' => 'customers', 'action' => 'update', 'bulk' => true, 'data' => [
                ['id' => '@bulkCreate.records.0.record.id', 'data' => ['status' => 'archived']],
                ['id' => '@bulkCreate.records.1.record.id', 'data' => ['status' => 'archived']],
            ]],
            'bulkDelete' => ['resource' => 'customers', 'action' => 'delete', 'bulk' => true, 'ids' => ['@bulkUpdate.records.0.record.id', '@bulkUpdate.records.1.record.id']],
            'final' => ['resource' => 'customers', 'id' => '@bulkDelete.records.0.record.id', 'trashed' => 'only'],
            'restored' => ['resource' => 'customers', 'id' => '@restore.record.id'],
        ]]);

        $response->assertCreated()->assertJsonPath('results.update.record.first_name', 'B')
            ->assertJsonPath('results.replace.record.first_name', 'C')
            ->assertJsonPath('results.replace.record.notes', null)
            ->assertJsonPath('results.archive.result.status', 'archived')
            ->assertJsonPath('results.merge.result.merged', true)
            ->assertJsonPath('results.mass.result.affected', 1)
            ->assertJsonPath('results.delete.record.deleted', true)
            ->assertJsonPath('results.restore.success', true)
            ->assertJsonPath('results.bulkCreate.info.successful', 2)
            ->assertJsonPath('results.bulkUpdate.info.successful', 2)
            ->assertJsonPath('results.bulkDelete.info.successful', 2)
            ->assertJsonPath('results.final.record.status', 'archived')
            ->assertJsonPath('results.restored.record.status', 'inactive');
        $this->assertSoftDeleted('customers', ['id' => $response->json('results.bulkDelete.records.1.record.id')]);
    }
}
