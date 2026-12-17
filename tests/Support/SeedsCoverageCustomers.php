<?php

namespace CoreIntegration\LaravelApi\Tests\Support;

use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;

trait SeedsCoverageCustomers
{
    private function seedCoverageCustomers(): Customer
    {
        $base = [
            'first_name' => 'Ada', 'last_name' => 'Target', 'state' => 'UT',
            'status' => 'active', 'customer_type' => 'commercial',
            'orders_count' => 8, 'active' => true,
        ];
        $target = $this->makeCustomer($base);
        $this->makeOrder($target, ['status' => 'open']);
        $this->makeOrder($target, ['status' => 'shipped']);
        $target->delete();

        foreach ([
            ['state' => 'ID'],
            ['orders_count' => 2],
            ['status' => 'inactive'],
            ['customer_type' => 'residential'],
            ['active' => false],
            [],
        ] as $index => $difference) {
            $customer = $this->makeCustomer($difference + $base);
            $this->makeOrder($customer, ['status' => $index === 5 ? 'shipped' : 'open']);
            $customer->delete();
        }

        $live = $this->makeCustomer($base);
        $this->makeOrder($live, ['status' => 'open']);

        return $target;
    }
}
