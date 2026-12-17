# Laravel API Package (Core Integration API)

A secure, self-describing API engine for Laravel. Expose Eloquent models through **two interfaces that share one engine**:

* a conventional **REST API** (`GET /api/v1/customers?status=active&orderBy=last_name`), and
* a **Context API** (`POST /api/v1/context`) that runs many named, related operations in one JSON request, with cross-request references, atomic transactions and bulk operations.

Everything is deny-by-default: models, fields, operators, relationships, actions and custom actions are exposed explicitly in configuration, and permission groups and tokens can only *narrow* that maximum.

| | |
|---|---|
| Composer package | `core-integration/laravel-api-package` |
| Namespace | `CoreIntegration\LaravelApi` |
| PHP | 8.2, 8.3, 8.4 (8.3+ for Laravel 13) |
| Laravel | 12 and 13 |
| Auth | Laravel Sanctum (bearer tokens + first-party SPA sessions) |
| Database | MySQL (tested); any database supported by Eloquent's schema builder should work |

## Contents

* [Installation](#installation) · [Quick start](#quick-start) · [Configuration](#configuration)
* [Using the API](docs/usage.md) (filters, includes, writes, bulk, Context calls, responses, errors)
* [Security model](docs/security.md) · [Architecture and extension points](docs/architecture.md)
* [Design decisions and assumptions](docs/decisions.md) · [Specification traceability checklist](docs/spec-traceability.md)
* [Development environment, tests and quality checks](docs/development.md)

## Installation

```bash
composer require core-integration/laravel-api-package
```

The package registers itself through Laravel package discovery. Then:

```bash
php artisan install:api                                   # Sanctum (migration + config), skip if already installed
php artisan vendor:publish --tag=core-api-config          # optional: config/core-api.php
php artisan migrate                                       # package tables (clients, groups, audit, quotas, idempotency)
```

Package migrations are loaded automatically. To own them instead, set `core-api.migrations.load` to `false` and run
`php artisan vendor:publish --tag=core-api-migrations`.

> **Routes.** Routes are registered as `{prefix}/{version}/…` (default `api/v1`). The `{resource}` routes claim every path below the prefix, so use a dedicated prefix (`core-api.routes.prefix`) if your application has its own `api/v1` routes.

## Quick start

**1. Expose a model** in `config/core-api.php`:

```php
'models' => [
    'customers' => [
        'model' => App\Models\Customer::class,
        'fields' => [
            'id::r',                                   // read only
            'first_name',                              // readable + writable
            'email' => ['operators' => ['eq', 'contains']],
            'internal_score' => ['readable' => true, 'writable' => false, 'restricted' => true],
            'password' => ['never_expose' => true],
        ],
        'relationships' => ['orders'],                 // unlisted relationships are NOT exposed
    ],
],
```

**2. Create a permission group, an API client and a token** (the token is shown once):

```bash
php artisan core-api:client:create "Warehouse" --group="Warehouse API"
php artisan core-api:token:create 1 "primary" --expires="+90 days"
```

```php
PermissionGroup::where('name', 'Warehouse API')->update(['rules' => [
    'resources' => ['customers' => ['actions' => ['read'], 'readable' => ['id', 'first_name']]],
    'rateLimit' => ['perMinute' => 60],
]]);
```

**3. Call it:**

```bash
curl -H "Authorization: Bearer 1|…" "https://example.com/api/v1/customers?state=UT&orderBy=last_name::desc&include=orders"
```

```bash
curl -X POST https://example.com/api/v1/context -H "Authorization: Bearer 1|…" -H "Content-Type: application/json" -d '{
  "atomic": true,
  "requests": {
    "customer": { "resource": "customers", "action": "create", "data": { "first_name": "John", "last_name": "Smith" } },
    "order":    { "resource": "orders", "action": "create", "data": { "customer_id": "@customer.record.id", "status": "open" } }
  }
}'
```

Responses group named requests under `results`: list reads and bulk operations use `records`, single-record operations use `record`, and mass updates and custom actions use `result`. Input payloads still use `data`.

## Configuration

All options live in [`config/core-api.php`](config/core-api.php) and are documented inline. Highlights:

| Key | Default | Meaning |
|---|---|---|
| `models` | `[]` | The exposure ceiling of every model (see below). |
| `maxRelationshipDepth` | `6` | Maximum `include` nesting. Groups/tokens may only lower it. |
| `unsafeModeOn` | `false` | Exposes models without `fields` (everything except hidden attributes). **Refused when `APP_ENV=production`.** |
| `routes.prefix` / `routes.context_path` | `api` / `context` | URL layout: `{prefix}/{version}/{context_path}`. |
| `versions` | `v1` | One entry per served version, with `deprecated` and `support_ends_at`. |
| `default_response_mode` | `fullInfo` | `fullInfo`, `columnData`, `formData`, `dataOnly`, `dataOnlySlim`. |
| `pagination.*` | 25 / 100 | Default and maximum page size (overridable per model). |
| `limits.*` | see file | Requests per Context call, complexity budget, filter depth/nodes, includes, bulk items, mass-update cap. |
| `rest.enable_put` / `rest.delete_response` | `true` / `no_content` | PUT routes; `204` or JSON answers for `DELETE`. |
| `rate_limit.per_minute` | `120` | Maximum per-minute rate (`null` = unlimited). |
| `quota.daily` / `quota.monthly` | `null` | Maximum quotas (`null` = unlimited). |
| `idempotency.ttl_hours` | `24` | Replay window for `Idempotency-Key`. |
| `audit.*` | enabled | Driver (`database`, `null`, or your class), IP, payload (opt-in, redacted), retention. |
| `tokens.*` | 2 years / 60 min / 14 days | Prune retention, rotation overlap, expiry notice window. |
| `permissions.resolver` | `DatabasePermissionResolver` | Replace to plug in your own authorization source. |

### Model exposure

Fields accept shorthand or arrays:

```php
'id::r'                              // read only
'customer_id::r,w,eq,in,notIn'       // read + write, only these operators
'other'                              // readable, writable, every operator valid for its type
'status' => ['operators' => ['eq', 'in'], 'rules' => 'in:active,inactive', 'sortable' => false]
'internal_score' => ['readable' => true, 'writable' => false, 'restricted' => true]   // needs an explicit group grant
'password' => ['never_expose' => true]
```

Other per-model options: `actions` (`read`, `create`, `update`, `delete`, `restore`: open by default, set `false` to close),
`relationships`, `method_calls`, `custom_actions`, `rules`, `allow_mass_update`, `default_per_page`, `max_per_page`.
Validation rules are derived from the database schema, then overridden by field `rules`, model `rules`, and finally a
`CoreIntegration\LaravelApi\Contracts\ProvidesApiValidation` implementation on the model.

### Permission groups and tokens

Permission groups (table `core_api_permission_groups`) and token restrictions (`core_api_token_settings`) share one JSON schema.
Each layer can only narrow the one above it: **model config → permission group → token**.

```json
{
  "resources": {
    "customers": {
      "actions": ["read", "update"],
      "readable": ["id", "first_name", "internal_score"],
      "writable": ["first_name"],
      "relationships": ["orders"],
      "methodCalls": ["fullName"],
      "customActions": ["archive"],
      "constraints": { "assigned_user_id": "@actor.id" },
      "maxRelationshipDepth": 3
    },
    "*": { "actions": ["read"] }
  },
  "rateLimit": { "perMinute": 60 },
  "quota": { "daily": 10000, "monthly": 500000 }
}
```

* Omit `resources` to leave resources unrestricted; list them and unlisted resources are denied (`"*"` is a fallback entry).
* `constraints` are **automatic filters** the client cannot remove or override (also forced onto created records).
* Restricted fields and custom actions need an explicit grant.

## Console commands

| Command | Purpose |
|---|---|
| `core-api:client:create {name} {--group=}` | Create an API client (and its permission group). |
| `core-api:token:create {client} {name} {--expires=}` | Issue a token (shown once). |
| `core-api:token:rotate {token} {--overlap=}` | Issue a replacement; the old token stays valid for the overlap. |
| `core-api:token:revoke {token}` | Revoke immediately. |
| `core-api:tokens:notify-expiring {--days=}` | Dispatch `ApiTokenNearingExpiration` events (listen and notify an admin; never email secrets). |
| `core-api:prune` | Apply retention: expired tokens, idempotency keys, audit logs, old quota counters. Schedule it daily. |

## Development

Everything runs in Docker (PHP, Composer, MySQL, a Laravel dev app that consumes the package as a path dependency):

```powershell
./dev.ps1 install      # or: make install
./dev.ps1 test         # all suites against MySQL
./dev.ps1 quality      # composer validate + Pint + PHPStan
./dev.ps1 dev-install; docker compose up -d app; ./dev.ps1 dev-test   # end-to-end over real HTTP

docker-compose up # Start all services defined in the Docker Compose file
docker-compose down # Stop and remove all services defined in the Docker Compose file
```

See [docs/development.md](docs/development.md).

## License

MIT. See [LICENSE](LICENSE).
