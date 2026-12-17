# Architecture

```
REST request ──► RestRequestParser ─┐
                                     ├─► RequestNormalizer ─► InternalRequest ─► RequestExecutor ─► QueryEngine ─► Action handlers ─► Eloquent
Context request ─► (property bag) ──┘                                              │ graph, refs, atomic      │ permission + exposure checks
                                                                                   ▼                          ▼
                                                                          ResponseFactory ◄── ResourceResult / MetadataBuilder
```

REST and Context **never implement separate query logic**: the REST parser produces the same property bag a Context request already is, and the controllers hand both to `RequestExecutor`.

## Request pipeline

1. **Middleware** (`routes/api.php`): `HandleApiExceptions` (headers, error shape) → `AuditRequests` → configured extras (Sanctum stateful) → `Authenticate` (guard + permission resolution) → `EnforceRateLimit` → `EnforceQuota` → `HandleIdempotency`.
2. **Controllers** (`Http\Controllers`): `ContextController` decodes the body; `ResourceController` maps routes to actions. Both call `RequestExecutor::run()`.
3. **`RequestExecutor`**: validates the call shape, detects references, orders requests topologically, rejects cycles, opens the transaction for `atomic` calls, resolves references, normalises each request, checks complexity, and returns one `ResourceResult` per request.
4. **`RequestNormalizer` / `FilterParser` / `ValueGrammar`** (`Parsing`): turn shorthand and verbose syntax into an `InternalRequest` (`Request\*` value objects and a `FilterGroup` tree).
5. **`QueryEngine`**: resolves the resource for the caller, checks the action, and dispatches to `ReadAction`, `CreateAction`, `UpdateAction`, `DeleteAction` (delete/restore), `CustomActionRunner` or `BulkAction`. Caller faults are returned as failed results, never thrown.
6. **Query layer** (`Query`): `QueryScope` (permission constraints → id → trashed → client filters), `FilterApplier` (validation + SQL), `ValueCoercer`, `OrderApplier`, `IncludePlanner` (validates and builds eager loads), `RelationInspector`, `ResourceResolver`, `RecordSerializer`, `MethodCallInvoker`.
7. **`ResponseFactory`** assembles the `results` envelope using each `ResourceResult`'s explicit kind (`records`, `record`, or `result`); `MetadataBuilder` produces `form`, `endpoint`, `columns`, `defaultParameters`. References use the same kind and successful bulk items contain `record`.

Per-request state lives in `ApiContext` (stored on the HTTP request), never in singletons, so the package is safe under long-lived workers (Octane) and test suites that reuse an application instance.

## Exposure and permissions

`Resources\ResourceFactory` turns a `models` entry into an immutable `ResourceDefinition` (fields with type, flags, operators; actions; relationships; method calls; custom actions) using the database schema (`Support\SchemaInspector`) and model casts. `ResourceRegistry` builds definitions lazily and resolves related models back to resources.

`Auth\EffectivePermissions` intersects the definition with each layer (`AccessRules`/`ResourceRules`) into a `ResourcePermission` (actions, readable/writable fields, relationships, method calls, custom actions, constraints, depth). Placeholders such as `@actor.id` are substituted as explicit `eq` operands so values can never become operators.

## Extension points

| Extension point | How |
|---|---|
| Authorization source | Implement `Contracts\PermissionResolver`, set `core-api.permissions.resolver`. The default reads permission groups and token restrictions from the database. |
| Users as callers | Implement `Contracts\HasPermissionGroup` on your user model. |
| Audit sink | Implement `Contracts\AuditLogger`, set `core-api.audit.driver` to the class (or `null`). |
| Custom actions | Implement `Contracts\CustomAction`, register under `custom_actions`. |
| Computed values | Name a model method, or implement `Contracts\MethodCall`, register under `method_calls`. |
| Validation | `rules` in config or fields, or implement `Contracts\ProvidesApiValidation` on the model. |
| Exception rendering | `Exceptions\ApiException` subclasses render themselves; other throwables on package routes are rendered by `Http\ErrorRenderer`. |
| Events | `Events\ApiTokenNearingExpiration`. |
| Tokens | `Auth\ApiTokenManager` (issue, rotate, revoke, notify, prune). |

## Directory map

```
config/core-api.php            routes/api.php            database/migrations/
src/
  Actions/       read/create/update/delete/custom/bulk handlers, rule building, ResourceResult
  Audit/         AuditRecord, collector, database/null loggers
  Auth/          Actor, AccessRules, EffectivePermissions, resolver, token manager, quota manager, ApiContext
  Console/       artisan commands
  Contracts/     extension interfaces
  Enums/         Action, Operator, FieldType, ResponseMode, ResultKind
  Events/        ApiTokenNearingExpiration
  Exceptions/    ApiException hierarchy, configuration exceptions
  Execution/     RequestExecutor, QueryEngine, ReferenceResolver, ComplexityCalculator
  Http/          controllers, middleware, ErrorRenderer, Json
  Models/        ApiClient, PermissionGroup, ApiTokenSetting, AuditLog, IdempotencyKey
  Parsing/       ValueGrammar, FilterParser, RequestNormalizer, RestRequestParser, RequestBody
  Query/         scope, filters, ordering, includes, serialization
  Request/       InternalRequest, filter tree, include/order/bulk value objects
  Resources/     ResourceFactory, ResourceRegistry, definitions
  Response/      ResponseFactory, MetadataBuilder, ResponseOptions
  Support/       ApiConfig, SchemaInspector, ListSplitter
```

## Data model

| Table | Purpose |
|---|---|
| `core_api_permission_groups` | Named groups with a JSON `rules` document |
| `core_api_clients` | API clients (non-human identities); `is_active`, `metadata`, creator reference |
| `core_api_token_settings` | Per-token restrictions, `revoked_at`, rotation link, expiry-notice marker (complements Sanctum's `personal_access_tokens`) |
| `core_api_audit_logs` | One row per request |
| `core_api_idempotency_keys` | Idempotency fingerprints and stored responses |
| `core_api_quota_usage` | Daily/monthly counters (UTC periods) |
