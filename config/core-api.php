<?php

use CoreIntegration\LaravelApi\Auth\DatabasePermissionResolver;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return [

    /*
    |--------------------------------------------------------------------------
    | Global API Settings
    |--------------------------------------------------------------------------
    */

    // Maximum relationship nesting for "include" (groups and tokens may only lower it).
    'maxRelationshipDepth' => 6,

    // Exposes models that define no "fields" with every column except hidden ones. Refused when APP_ENV=production.
    'unsafeModeOn' => env('CORE_API_UNSAFE_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Routing
    |--------------------------------------------------------------------------
    | Routes are registered as {prefix}/{version}/... for every configured version.
    | Use a dedicated prefix: the {resource} routes claim every path below it.
    */

    'routes' => [
        'enabled' => true,
        'prefix' => 'api',
        'context_path' => 'context',
    ],

    // Extra middleware that runs after the package's error handling and before authentication.
    'middleware' => [
        EnsureFrontendRequestsAreStateful::class,
    ],

    'auth' => [
        'guard' => 'sanctum',
    ],

    'default_version' => 'v1',

    'versions' => [
        'v1' => [
            'deprecated' => false,
            'support_ends_at' => null, // e.g. '2027-06-01'
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Exposed Models
    |--------------------------------------------------------------------------
    | The maximum possible exposure of each model. Permission groups and tokens can only narrow it.
    |
    | 'customers' => [
    |     'model' => App\Models\Customer::class,                       // required
    |     'fields' => [                                                // required (unless unsafe mode)
    |         'id::r',                                                 // read only
    |         'first_name',                                            // readable, writable, all operators for its type
    |         'email::r,w,eq,contains',                                // limited operators
    |         'status' => ['writable' => true, 'operators' => ['eq', 'in']],
    |         'internal_score' => ['readable' => true, 'writable' => false, 'restricted' => true],
    |         'password' => ['never_expose' => true],
    |     ],
    |     'actions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => false],
    |     'relationships' => ['orders'],                                // unlisted relationships are not exposed
    |     'method_calls' => ['fullName', 'lifetime' => 'lifetimeValue'],
    |     'custom_actions' => ['archive' => ['handler' => ArchiveCustomer::class, 'scope' => 'record', 'rules' => [...]]],
    |     'rules' => ['email' => 'required|email'],
    |     'allow_mass_update' => false,
    |     'default_per_page' => 25,
    |     'max_per_page' => 100,
    | ],
    */

    'models' => [],

    'default_response_mode' => 'fullInfo', // fullInfo | columnData | formData | dataOnly | dataOnlySlim

    'pagination' => [
        'default_per_page' => 25,
        'max_per_page' => 100,
    ],

    'limits' => [
        'max_context_requests' => 25,
        'max_complexity' => 500,
        'max_filter_depth' => 8,
        'max_filter_nodes' => 100,
        'max_includes' => 20,
        'max_bulk_items' => 100,
        'max_mass_update' => 1000,
    ],

    'rest' => [
        'enable_put' => true,
        // "no_content" answers DELETE with 204; "json" answers with {"data": {...: {"data": {"id", "deleted"}}}}.
        'delete_response' => 'no_content',
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits and quotas
    |--------------------------------------------------------------------------
    | Defaults/maximums. Permission groups and tokens may lower them. Null means unlimited.
    */

    'rate_limit' => [
        'per_minute' => 120,
    ],

    'quota' => [
        'daily' => null,
        'monthly' => null,
    ],

    'idempotency' => [
        'ttl_hours' => 24,
    ],

    'audit' => [
        'enabled' => true,
        'driver' => 'database', // database | null | a class implementing CoreIntegration\LaravelApi\Contracts\AuditLogger
        'log_ip' => true,
        'log_unauthenticated' => false,
        'log_payload' => false,
        'redact' => ['password', 'password_confirmation', 'token', 'secret', 'api_key', 'authorization'],
        'retention_days' => null, // null keeps audit logs forever
    ],

    'tokens' => [
        'retention_years' => 2,
        'rotation_overlap_minutes' => 60,
        'expiry_notice_days' => 14,
    ],

    'permissions' => [
        'resolver' => DatabasePermissionResolver::class,
    ],

    'migrations' => [
        'load' => true,
    ],
];
