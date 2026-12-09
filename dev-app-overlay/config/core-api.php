<?php

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;

// Only the exposed models need to be listed; every other option falls back to the package defaults.
return [
    'models' => [
        'customers' => [
            'model' => Customer::class,
            'fields' => [
                'id::r',
                'first_name',
                'last_name',
                'email' => ['operators' => ['eq', 'contains', 'null', 'notNull']],
                'status' => ['rules' => 'in:active,inactive,archived'],
                'password' => ['never_expose' => true],
                'created_at::r',
                'updated_at::r',
            ],
            'relationships' => ['orders'],
            'method_calls' => ['fullName'],
        ],
        'orders' => [
            'model' => Order::class,
            'fields' => ['id::r', 'customer_id', 'status', 'total', 'created_at::r'],
            'relationships' => ['customer'],
            'rules' => ['status' => 'in:pending,open,shipped,cancelled'],
        ],
        'products' => [
            'model' => Product::class,
            'fields' => ['id::r', 'name', 'sku', 'price', 'active'],
        ],
    ],
];
