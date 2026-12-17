# Using the API

Both interfaces normalise into the same internal request, so everything below works over REST (query string) and Context (JSON properties) unless stated otherwise.
Examples assume the default prefix `api/v1` and `Authorization: Bearer <token>`.

## Resources and routes

| Route | Meaning |
|---|---|
| `GET /customers` | Collection read (paginated) |
| `GET /customers/{id}` | Single record |
| `POST /customers` | Create |
| `PATCH /customers/{id}` | Partial update |
| `PUT /customers/{id}` | Replace the writable representation (`rest.enable_put`) |
| `DELETE /customers/{id}` | Delete (soft-delete if the model uses `SoftDeletes`) → `204` |
| `POST /customers/{id}/restore` | Restore a soft-deleted record |
| `POST /customers/{id}/actions/{name}` / `POST /customers/actions/{name}` | Record / collection custom action |
| `POST` / `PATCH` / `DELETE /customers/bulk` | Bulk create / update / delete |
| `POST /context` | Context call |

Resource names come from `core-api.models` keys. The engine never guesses singular/plural names.

## Reading

### Filters

Non-reserved properties are filters (`eq` by default). Compact operator syntax is `value::operator`:

```
GET /customers?status=active&state=UT                       status = 'active' AND state = 'UT'
GET /invoices?total=100::gte
GET /customers?last_name=smith::contains                    contains | startsWith | endsWith | like (SQL pattern)
GET /orders?status=open,pending,processing::in              in | notIn
GET /orders?created_at=2026-10-01,2026-10-31::between
GET /customers?deleted_at=::null                            null | notNull
GET /customers?state[]=UT&state[]=ID                        a list is "in"
```

| Operator | Meaning | Field types |
|---|---|---|
| `eq`, `neq` | equal / not equal | string, number, boolean, date |
| `gt`, `gte`, `lt`, `lte` | comparisons | number, date |
| `in`, `notIn` | list membership | string, number |
| `contains`, `startsWith`, `endsWith`, `like` | text matching (`contains`… escape `%`/`_`; `like` keeps wildcards) | string |
| `null`, `notNull` | null checks | any |
| `between` | two values | string, number, date |

Operator names are case-sensitive. A field may expose fewer operators than its type supports (model config is the ceiling).
List values separate items with commas; escape a literal comma as `\,` and a backslash as `\\`.
A value whose suffix is not an operator name (`a::b`) is a plain value; use the verbose form for values that end in an operator name.

**Explicit flat filters** avoid clashes with reserved names: `GET /reports?filter[page]=home`.

**Boolean trees.** `filters` accepts shorthand or verbose structures (a JSON string in REST, an object in Context):

```json
{ "and": [
    { "active": true },
    { "or": [ { "state": "UT" }, { "state": "ID" }, { "state": "WY", "customer_type": "commercial" } ] },
    { "or": [ { "lifetime_value": "10000::gte" }, { "orders_count": "10::gte", "last_order_at": "2026-01-01::gte" } ] },
    { "status": "blocked,deleted::notIn" }
] }
```

The verbose form is equivalent: `{"field": "status", "operator": "eq", "value": "open"}`; a list of verbose conditions is an `and`.
Top-level `and` / `or` properties of a Context request work the same way.

**Parent filtering by relationship** (`whereHas`):

```
GET /customers?whereHas[orders][status]=open
GET /customers?whereHas[orders][status]=open&whereHas[orders][count]=2::gte
```

```json
{ "filters": { "relationship": { "name": "orders", "where": { "status": "open" }, "count": "2::gte" } } }
```

Every filter field must be readable by the caller; filtering on a hidden column would leak its values.

### Columns, ordering, pagination

```
GET /customers?columns=id,first_name,email          (alias: fields)
GET /customers?orderBy=last_name::asc,created_at::desc      (alias: sort=last_name,-created_at)
GET /customers?page=2&perPage=50                    paginator mode (metadata + links)
GET /products?limit=25&offset=50                    limit/offset mode (no metadata)
```

Results always end with the primary key as a tiebreaker, so pagination is deterministic.
`single: true` (Context) returns the first match as an object; `id` is a direct primary-key lookup (`404` when missing or out of scope).

### Relationships

```
GET /customers?include=addresses,orders
GET /customers?include=orders.items.product                 nested paths (up to maxRelationshipDepth)
GET /customers?include=orders&relationships[orders][status]=open&relationships[orders][columns]=id,status&relationships[orders][orderBy]=created_at::desc
```

```json
{ "include": { "orders": { "status": "open", "orderBy": "created_at::desc", "columns": ["id", "total"], "include": { "items": {} } } } }
```

`include` + options **filter the included records**; `whereHas` **filters the parents**. Relationships must be listed in the model's `relationships`, must resolve to Eloquent `HasOne`, `HasMany`, `BelongsTo`, `BelongsToMany` (or morph one/many) relations, and the related model must itself be an exposed resource (its fields, operators and permission constraints are applied).

### Computed values and soft deletes

* `methodCalls=fullName,lifetimeValue` returns allow-listed computed values per record (`method_calls` in the model config maps a public name to a model method or a `MethodCall` class). Clients only ever supply names.
* `trashed=with|only` includes soft-deleted records (requires the `restore` action).

## Writing

```
POST   /customers                 {"first_name": "John", "last_name": "Smith"}          → 201
PATCH  /customers/123             {"email": "new@example.com"}                          → 200 (only supplied fields change)
PUT    /customers/123             {"first_name": "…", "last_name": "…"}                 → 200 (complete representation)
DELETE /customers/123                                                                    → 204
```

* Only **writable** fields are accepted; anything else is rejected with `422` (`"This field is not writable."`). Nothing is silently ignored, which prevents mass assignment.
* `PUT` requires every required field and clears absent *nullable writable* fields. Hidden, restricted and unexposed attributes are never overwritten.
* Context: `{"action": "update", "id": 123, "data": {…}}`. Without an `id`, an `update` is a **mass update** by filter. It is disabled unless the model sets `allow_mass_update`, requires at least one filter, and is capped by `limits.max_mass_update`.
* Unique/foreign-key violations return `409` without leaking SQL.
* Models may add rules through `ProvidesApiValidation`, configuration, or field `rules`.

### Bulk

```
POST /customers/bulk   {"allOrNothing": true, "data": [{…}, {…}]}
PATCH /customers/bulk  {"data": [{"id": 1, "data": {"status": "inactive"}}]}
DELETE /customers/bulk {"ids": [1, 2, 3]}
```

Context: `{"action": "create", "bulk": true, "allOrNothing": false, "data": […]}` (`ids` for deletes).
`allOrNothing` defaults to `true` (one transaction; any failure rolls everything back and every item reports why). With `false`, valid items succeed and each item reports `success` or `errors`:

```json
{ "results": { "customers": { "success": false,
    "records": [ {"index": 0, "success": true, "record": {"id": 123}}, {"index": 1, "success": false, "errors": {"email": ["…"]}} ],
    "info": { "total": 2, "successful": 1, "failed": 1, "allOrNothing": false } } } }
```

HTTP status: `201`/`200` when everything succeeded, the first failure's status when everything failed (or when `allOrNothing` rolled back), otherwise `200` with per-item results.

### Custom actions

Registered per model (`custom_actions`): a handler class implementing `CoreIntegration\LaravelApi\Contracts\CustomAction`, a `scope` (`record` or `collection`) and validation `rules`.

```
POST /customers/123/actions/archive          {"reason": "Duplicate account"}
POST /customers/actions/mergeDuplicates      {"primaryCustomerId": 123, "duplicateCustomerId": 456}
```

Context: `{"action": "custom", "customAction": "archive", "id": 123, "data": {…}}`. Handlers receive validated input, the (constraint-scoped) record and the actor. They need an explicit grant in the permission group (`customActions`).

## Idempotency

Send `Idempotency-Key: <8-191 chars of letters, digits, . _ : ->` on any non-GET request. A retry with the same key and an identical request replays the stored response with `Idempotent-Replayed: true`; the same key with a different request is `422`; a duplicate while the first request is still running is `409`. Keys are scoped to the authenticated actor and expire after `idempotency.ttl_hours`.

Previously stored responses are replayed verbatim, so keys created before the response-key breaking change may replay the old shape until they expire.

## Context calls

```json
{
  "atomic": false,
  "responseMode": "dataOnlySlim",
  "requests": {
    "customer": { "resource": "customers", "email": "john@example.com", "single": true },
    "invoices": { "resource": "invoices", "customer_id": "@customer.record.id" },
    "products": { "active": true, "page": 2, "perPage": 2 },
    "locations": {}
  }
}
```

* **Names and aliases.** The request name is the resource when it matches an exposed resource; otherwise set `resource`.
* **References.** `"@customer.record.id"` takes a value from a single record; `"@invoices.records.*.id"` takes a list. Custom-action and mass-update values use `@name.result.*`, and a bulk item uses `@name.records.0.record.id`. A literal string beginning with `@` is written `@@…`. A reference that cannot be resolved (for example `null`) fails the request instead of silently becoming a `null` filter.
* **Dependency graph.** Dependencies are detected automatically, executed in dependency order, and cycles are rejected (`422`, `errors.requests`). Independent requests run sequentially in declaration order; results are returned in declaration order.
* **Failures.** A request whose dependency failed does not run. Without `atomic`, independent requests succeed or fail separately.
* **`atomic: true`** runs the whole call in one database transaction (on the default connection). The first failure rolls everything back; every earlier request reports `errors.transaction`.
* **Limits.** `limits.max_context_requests` (25) and `limits.max_complexity` (500, summed over the call).
* **Reserved properties.** `resource`, `action`, `id`, `ids`, `data`, `columns`/`fields`, `include`, `relationships`, `orderBy`/`sort`, `limit`, `offset`, `page`, `perPage`, `single`, `filters`, `filter`, `and`, `or`, `whereHas`, `methodCalls`, `trashed`, `bulk`, `allOrNothing`, `customAction`, `replace`. Use `filter` for columns that share these names.

## Responses

All responses share one shape, regardless of transport:

```json
{
  "results": { "customers": { "success": true, "records": [ … ], "info": { "pagination": { "currentPage": 1, "perPage": 25, "totalItems": 391, "lastPage": 16, "previousPage": null, "nextPage": 2, "links": { … } } } } },
  "info": { "api": { "version": "v1", "deprecated": false, "supportEndsAt": null },
            "rateLimit": { "limit": 120, "remaining": 117, "resetAt": "2026-10-21T22:00:00Z" },
            "quota": { "limit": null, "used": 4721, "remaining": null, "resetAt": null },
            "requestCount": 1, "defaultResponseMode": "fullInfo", "responseMode": "fullInfo" }
}
```

Each named entry uses `records` for list reads and bulk operations, `record` for single reads and create/update/replace/restore/delete, or `result` for mass updates and custom actions. Successful bulk items contain `record`. The key does not depend on the response mode. A `single` read without a match returns `"record": null`; metadata-only entries omit the payload. Input `data` is unchanged.

| `responseMode` | Records | Per-resource `info` | Root `info` |
|---|---|---|---|
| `fullInfo` (default) | yes | pagination, `form`, `endpoint`, `columns`, `defaultParameters` | yes |
| `dataOnly` | yes | pagination | yes |
| `dataOnlySlim` | yes | pagination | no |
| `columnData` | no | `endpoint`, `columns`, `defaultParameters` | yes |
| `formData` | no | `form` | yes |

`responseMeta=form,columns` (REST query) or `"responseMeta": ["form"]` adds sections to any mode; `"responseMode": ["dataOnlySlim", "formData"]` combines presets. Metadata always reflects the *caller's* effective access (not the model maximum), and metadata-only modes never run writes.

* **REST pagination** returns navigation URLs that preserve the query; **Context** returns page instructions (`{"page": 2, "perPage": 25}`).
* **Metadata**: `form` describes writable fields (`type`, `label`, `required`, `maxLength`, `options` as `{value, label}`); `columns` lists readable/writable/operators; `endpoint` lists actions, relationships, `methodCalls`, `customActions`; `defaultParameters` lists paging and ordering limits.
* Decimal columns are returned as strings unless the model casts them.

### Headers

`X-RateLimit-Limit|Remaining|Reset`, `X-Quota-Used|Limit|Remaining|Reset`, `Retry-After` (on `429`), `Deprecation: true` and `Sunset` (deprecated versions), `Idempotent-Replayed`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`.

## Errors

Every error key maps to an **array** of messages.

```json
{ "errors": { "email": ["The email field is required.", "The email must be a valid email address."] } }
```

| Status | Meaning |
|---|---|
| `400` | Malformed syntax (invalid JSON, wrong property types, unsafe identifiers) |
| `401` | Unauthenticated, expired or revoked token (`errors.authentication`) |
| `403` | Forbidden by permissions, disabled client (`errors.authorization`) |
| `404` | Unknown resource/record, or a record outside the caller's constraints |
| `409` | Database conflict / idempotency conflict |
| `419` | Missing CSRF token on a first-party stateful request (`errors.csrf`) |
| `422` | Validation or semantic problem (unknown field/operator, limits, bad reference) |
| `429` | Rate limit or quota exceeded (`errors.rateLimit` / `errors.quota`) |
| `500` | Unexpected server error: always the generic `errors.server`, never internals |

REST reports a failed single operation as `{"errors": …}`; Context reports failures inside each request entry (`results.<name>.success = false`) and uses the status described above. Whole-call problems (malformed body, circular references) are `{"errors": …}`.
