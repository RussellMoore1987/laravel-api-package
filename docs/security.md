# Security model

## Principles

1. **Deny by default.** Nothing is exposed because it exists in the database. Models, fields, operators, relationships, actions, method calls and custom actions must be listed.
2. **Only narrowing.** `model config → permission group → token`. Each layer intersects with the previous one; none can add anything.
3. **Server-side enforcement.** Every field, operator, relationship, ordering column, include depth and action is validated against the caller's *effective* permissions on every request (REST and Context alike).
4. **Fail closed.** Unresolvable constraint placeholders, unknown resources/relationships, unexposed related models and unsafe mode in production all refuse the request.

## What the package defends against

| Threat | Mitigation | Tests |
|---|---|---|
| SQL injection | All values are bound parameters. Identifiers (columns, order, include/relationship names, method calls, resource names) are matched against a strict pattern *and* the allow-list before use. `LIKE` patterns for `contains`/`startsWith`/`endsWith` are escaped (`\|` escape character). Ids for integer keys must be integers (`1abc` is not `1`). | `tests/Security/SqlInjectionTest` |
| Unauthenticated access | Every route authenticates through Sanctum; tokens are stored hashed; revoked/expired/disabled/tampered credentials are rejected; credentials in query strings or bodies are ignored. | `AuthenticationTest`, `AccessControlTest` |
| Broken authorization / IDOR | Permission constraints (`@actor.*`) are applied to reads, updates, deletes, restores, custom actions, bulk operations, mass updates, relationship includes and `whereHas`. Out-of-scope records are indistinguishable from missing ones (`404`). | `AccessControlTest` |
| Mass assignment | Writes accept only writable fields and *reject* the rest; `forceFill` is only ever given validated, writable data; never-exposed and unlisted attributes are never overwritten (including by `PUT`). | `AccessControlTest`, `WriteActionsTest` |
| Data exposure | Never-exposed fields cannot be read, filtered, ordered, selected or written; restricted fields need an explicit group grant; filtering/ordering requires readability (no oracle on hidden columns); metadata reflects effective access only. | `AccessControlTest`, `ReadActionTest` |
| Reference injection | Resolved cross-request values are never re-parsed as `value::operator` shorthand; unresolvable references fail instead of becoming `null` filters; `@@` escapes literals. | `ReferenceResolverTest`, `RequestExecutorTest` |
| XSS | Responses are JSON with `X-Content-Type-Options: nosniff` and always escape `< > & ' "` as `\uXXXX`; user input is never echoed unescaped in error messages (identifiers are validated first). | `InputHardeningTest` |
| CSRF | First-party cookie sessions go through Sanctum's stateful middleware, so state-changing requests need a CSRF token (`419` otherwise). Bearer tokens from other origins need none. | `AuthenticationTest`, `InputHardeningTest` |
| Resource exhaustion | Limits on filter depth/nodes, `in`-list size, string length, includes, relationship depth, bulk items, requests per Context call, a per-call complexity budget, page size, mass-update cap; JSON depth is capped at 64; per-token rate limits and quotas. | `InputHardeningTest`, `RequestExecutorTest` |
| Information leakage | `500` responses are always the generic `errors.server`; SQL errors become `409`; stack traces, file paths and SQL never reach clients (with `APP_DEBUG` on or off); credentials are never reflected or logged. | `InputHardeningTest`, `OperationsTest` |
| Replay / duplicates | Idempotency keys are scoped to the actor and bound to a request fingerprint. | `OperationsTest` |
| Dangerous configuration | `unsafeModeOn` is refused when `APP_ENV=production` (resource-by-resource, fails closed with a generic `500`). | `ResourceFactoryTest`, `InputHardeningTest` |

## Authentication

* **External integrations** use Sanctum bearer tokens issued to an **API client** (a non-human identity). A client belongs to one permission group and may own many tokens; each token may add restrictions, an expiry, and its own rate limit/quota.
* **First-party SPAs** use Sanctum cookie authentication. The package prepends `EnsureFrontendRequestsAreStateful` to its route group (`core-api.middleware`); configure `SANCTUM_STATEFUL_DOMAINS` and CORS as usual. **Never put a master token in browser code.**
* **Users** (session or personal access tokens) are authorised only if their model implements `CoreIntegration\LaravelApi\Contracts\HasPermissionGroup`. Without a group they receive `403`.
* **Token lifecycle:** expiry, revocation (`revoked_at` is checked on every request in addition to Sanctum's expiry), rotation with an overlap period, expiry notice events, and retention-based pruning. Tokens that never expire are never pruned. Secrets are never emailed or logged.

## Audit trail

Each handled request writes one record (`core_api_audit_logs`, replaceable via `core-api.audit.driver`): API client, user, token id/name, permission group, method, path, version, resources, per-operation `{resource, action, ids, success}`, status, IP (optional), duration, rate-limit remaining, quota used. Payload logging is off by default and redacts configured keys (`password`, `token`, `secret`, …). Credentials are never stored. A failing audit sink is reported but never breaks the request.

## Operational recommendations

* Use a **shared cache store** (Redis) for rate limits in multi-server deployments; counters use Laravel's `RateLimiter`. Quotas are stored in the database.
* Terminate TLS in front of the application and set `SANCTUM_STATEFUL_DOMAINS` precisely.
* Schedule `core-api:prune` and `core-api:tokens:notify-expiring` daily.
* Keep `unsafeModeOn` `false` outside throwaway development databases.
