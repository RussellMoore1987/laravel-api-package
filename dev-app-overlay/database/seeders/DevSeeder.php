<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\PermissionGroup;
use Illuminate\Database\Seeder;

class DevSeeder extends Seeder
{
    public function run(ApiTokenManager $tokens): void
    {
        $group = PermissionGroup::query()->firstOrCreate(['name' => 'Dev full access'], ['rules' => []]);
        $client = ApiClient::query()->firstOrCreate(['name' => 'Dev client'], ['permission_group_id' => $group->id]);

        foreach ([['Ada', 'Lovelace', 'ada@example.com'], ['Grace', 'Hopper', 'grace@example.com'], ['Linus', 'Torvalds', 'linus@example.com']] as [$first, $last, $email]) {
            $customer = Customer::query()->firstOrCreate(['email' => $email], ['first_name' => $first, 'last_name' => $last]);
            Order::query()->firstOrCreate(['customer_id' => $customer->id, 'status' => 'open'], ['total' => 100]);
        }

        Product::query()->firstOrCreate(['sku' => 'DEV-1'], ['name' => 'Dev product', 'price' => 9.99]);

        if ($client->tokens()->count() === 0) {
            $token = $tokens->issue($client, 'dev')->plainText;
            $this->command?->info("Dev API token (shown once): {$token}");
            $this->command?->line('Try: curl -H "Authorization: Bearer <token>" http://localhost:8088/api/v1/customers');
        }
    }
}
