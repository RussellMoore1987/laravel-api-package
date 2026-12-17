# Design decisions, assumptions and specification resolutions

The two specifications (Context API, REST API) are the source of truth. Where they are silent, ambiguous or contradict each other, the decision taken is recorded here. User-confirmed choices are marked **(confirmed)**.

## Breaking change: response keys

The envelope now uses `results`, with `records`, `record`, or `result` for each payload and `record` for successful bulk items. This removes ambiguity between request input `data` and the different response levels. References use the new paths; no old-key aliases are provided. Existing idempotency entries replay their stored old response until expiry.

## Project decisions

| # | Decision |
|---|---|
| D1 | **(confirmed)** Composer name `core-integration/laravel-api-package`, namespace `CoreIntegration\LaravelApi`. |
| D2 | **(confirmed)** Supported: Laravel 12 and 13; PHP 8.2–8.4 (Laravel 13 requires 8.3+). CI and local runs cover 8.2/L12, 8.3/L13 and 8.4/L13 (see `docs/development.md`). |
| D3 | **(confirmed)** PHPUnit with Orchestra Testbench against a real MySQL database. |
| D4 | The package has no business logic of its own. It ships migrations for its operational tables only (`core_api_*`). Sanctum's `personal_access_tokens` migration comes from `php artisan install:api`. |
| D5 | Tokens use Sanctum personal access tokens; package-specific data (restrictions, revocation, rotation, notices) lives in a side table so Sanctum's schema is untouched. |
| D6 | The development app is generated (Laravel skeleton + `dev-app-overlay/`) into a Docker volume and requires the package through a Composer path repository, proving it works as an independent dependency. |
| D7 | The dev app is published on host port **8088** by default (`APP_PORT`), because 8000 is commonly occupied. |

## Resolved inconsistencies in the specifications

| # | Conflict / gap | Resolution |
|---|---|---|
| R1 | `fields` vs `columns`; `sort` vs `orderBy` | Canonical `columns` and `orderBy` (REST §2). `fields` and `sort` (`-col`) are accepted aliases everywhere. |
| R2 | §45 comment: unlisted relationships are "completely exposed" vs §43/§56: unlisted relationships are not exposed | **Deny by default.** Unlisted (or missing) `relationships` means none are exposed (REST §56 is explicit). |
| R3 | Action name `get` (Context) vs `read` (config/REST) | Canonical `read`; `get` is an alias. |
| R4 | Single-record response: flat (REST §10) vs keyed by resource (§33, §39) | Always keyed: `results.<name>.{success, record}` for a single record, `records` for a collection, and `result` for a non-record value. |
| R5 | Option lists: strings (`fullInfo`) vs `{value,label}` (`formData`) | Always `{value, label}` objects. |
| R6 | snake_case metadata (Context §15, §53) vs camelCase (REST §2, §60) | camelCase for all API controls and metadata; model columns are unchanged. |
| R7 | Error key `rate_limit` (Context §40) vs `rateLimit` (REST §53) | `rateLimit`; quota uses `quota`. |
| R8 | Failed single-resource REST responses (§51: `{errors}`) vs keyed result shape (§39) | REST single failures are `{"errors": …}` with the HTTP status; Context failures live inside `results.<name>`; whole-call failures are `{"errors": …}`. Bulk results always use the keyed shape (§47). |
| R9 | HTTP status for Context calls with mixed outcomes (§36) | All succeeded → `200`/`201`; all failed → the first failure's status; mixed → `200` with per-request flags. |
| R10 | Bulk default `allOrNothing` | `true` for REST (§46) and Context. |
| R11 | `unsafeModeOn` with `Order::class` and `['model' => …]` entries | Models without `fields` are only accepted in unsafe mode (all columns except model `$hidden`; keys/timestamps read-only; relationships discovered by return type). Refused in production. |
| R12 | `actions` "open by default" | Each action is enabled unless set to `false`; `restore` defaults to enabled only for soft-deleting models. Mass update is the exception: disabled unless `allow_mass_update` (§31). |
| R13 | Operators "all based on type" | Fixed type matrix in `Enums\Operator::forType()`; configuring an operator invalid for the type is a configuration error. |
| R14 | `in` shorthand and delimiter escaping (open item) | A JSON list is `in`; `a,b::in` splits on commas; `\,` and `\\` escape. |
| R15 | Cross-request reference grammar (open item) | `@name.path` with dot segments and `*` wildcards; `@@` escapes a literal; unresolved references fail. |
| R16 | Custom action syntax (open item) | Context `{action: "custom", customAction: "name", id?, data?}`; REST `/actions/{name}`; registered handler class + scope + rules. |
| R17 | Soft deletes / restore (open item) | Delete follows the model; `POST …/restore` (action `restore`); `trashed=with|only` requires the `restore` action. |
| R18 | Concurrency of independent branches (open item) | Sequential, in declaration order (deterministic). |
| R19 | Limits (open items) | 25 requests/call, complexity budget 500, depth 6, 20 includes, 100 bulk items, 100 per page (per-model override). All configurable. |
| R20 | Permission-group JSON schema (open item) | See README. `resources.<name>.{actions, readable, writable, relationships, methodCalls, customActions, constraints, maxRelationshipDepth}`, `rateLimit`, `quota`. |
| R21 | Audit retention (open item) | Kept indefinitely unless `audit.retention_days` is set; applied by `core-api:prune`. |
| R22 | Token retention | `tokens.retention_years` (2): only tokens whose expiry/revocation is older are deleted; tokens without expiry are never pruned. |
| R23 | DELETE response (open item) | `204` by default; `rest.delete_response = json` answers with `{id, deleted}`. Context deletes always answer with JSON. |
| R24 | PUT (open item) | Enabled by default (`rest.enable_put`), replaces the *writable* representation, clears absent nullable writable fields, never touches hidden attributes. |
| R25 | Partial bulk HTTP status (open item) | See R9. |
| R26 | Idempotency window / scope | 24 hours; per actor; any non-GET request with the header (no key is ever *required*). |
| R27 | Deprecation | Headers `Deprecation`, `Sunset` plus `info.api` in the body, per configured version. |
| R28 | Quota semantics | Daily and monthly UTC counters per token (or actor for sessions); the response reports the period with the least remaining allowance, or the day when unlimited. Counted per HTTP request, not per Context sub-request. |
| R29 | Rate limit semantics | Per-minute window per token (or actor), `min(config, group, token)`. |
| R30 | "Request complexity scoring" | `1 + filter nodes + 5 per include (+ its filters) + bulk items + 2 per method call`, summed across the call. |

## Security-driven decisions beyond the specifications

* **Custom actions need an explicit grant.** A permission layer that lists a resource and omits `customActions` grants none; they may write, so a "read only" group must not inherit them.
* **Filtering and ordering require readability.** Otherwise hidden columns could be probed.
* **Writes reject unknown/unwritable fields** instead of ignoring them.
* **Relationships require the related model to be an exposed resource**, so the related fields, operators and permission constraints always apply.
* **Constraints are scoped everywhere**, including eager loads and `whereHas` on related resources, and equality constraints are forced onto created records.
* **Out-of-scope records return `404`**, identical to missing records.
* **Resolved references and `@actor.*` values** are bound as explicit `eq` operands, never parsed as operator shorthand.
* **`PATCH` never blanks required fields** (`required` becomes `filled`).
* **JSON output escapes markup characters** (`JSON_HEX_*`).

## Known limitations

* Relationship types: `HasOne`, `HasMany`, `BelongsTo`, `BelongsToMany` and morph one/many are supported; `HasManyThrough`, `HasOneThrough` and `MorphTo` are not.
* `atomic` Context calls use the default database connection; models on other connections are not part of the transaction.
* `methodCalls` apply to the root resource, not to included relationships. A call hydrates all columns of the root model (values are still limited to readable columns), and may issue its own queries (no N+1 protection).
* REST has no mass update by filter (Context does, when enabled); REST pagination counts use a `COUNT(*)` query.
* `custom_actions` handlers are trusted code; their raw `data` is only validated when `rules` are configured.
* Audit "created/updated/deleted records" are recorded as operation + ids (not before/after diffs).
* MySQL JSON columns reorder keys in stored audit payloads.
* Only MySQL is exercised by the test suite; schema introspection uses Laravel's schema builder and should work with other drivers.
