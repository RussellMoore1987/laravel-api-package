<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use Illuminate\Console\Command;

class CreateClientCommand extends Command
{
    protected $signature = 'core-api:client:create {name : Client name} {--group= : Permission group name (created empty when missing)}';

    protected $description = 'Create an API client (a non-human integration identity).';

    public function handle(): int
    {
        $group = null;

        if ($this->option('group')) {
            $group = PermissionGroup::query()->firstOrCreate(['name' => (string) $this->option('group')], ['rules' => []]);
        }

        $client = ApiClient::query()->create([
            'name' => (string) $this->argument('name'),
            'permission_group_id' => $group?->getKey(),
        ]);

        $this->info("Created API client #{$client->getKey()}.");

        return self::SUCCESS;
    }
}
