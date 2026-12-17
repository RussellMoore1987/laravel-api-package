# Specification traceability checklist

Legend: ✅ implemented and tested · ⚠️ implemented with a documented decision (see [decisions.md](decisions.md)) · ❌ not implemented.
Tests are in `tests/<Suite>/…`; `E2E` is `dev-app-overlay/tests/E2E/PackageE2ETest.php` (real HTTP against the dev app).
Short names: **Unit**: Enums, ListSplitter, ValueGrammar, FilterParser, ValueCoercer, RequestNormalizer, RestRequestParser, Permissions, ReferenceResolver, ValueObjects · **Component**: ResourceFactory, ReadAction, WriteActions, RequestExecutor, AuthComponent, ResponseComponent · **Integration**: Rest*, Context*, Authentication, Operations · **Feature**: Workflow, ConsoleCommands · **Security**: SqlInjection, AccessControl, InputHardening.

`Rest*` and `Context*` refer to the focused test files in `tests/Integration/Rest/` and `tests/Integration/Context/`, respectively.

Response evidence uses the `results` envelope and the `records`, `record`, and `result` payload keys; request bodies retain `data`.

## Context API specification

| § | Requirement | Implementation | Tests | |
|---|---|---|---|---|
| 1, 64 | REST and Context share one engine | `RestRequestParser` → `RequestNormalizer` → `RequestExecutor`/`QueryEngine` | Context* (`rest_and_context_return_the_same_records…`), Workflow | ✅ |
| 2 | `POST /api/v1/context` | `routes/api.php`, `ContextController` | Context*, Operations (custom path/prefix) | ✅ |
| 3, 22 | Named requests, many per call | `RequestExecutor` | Context*, RequestExecutor | ✅ |
| 4, 23 | Resource shorthand, aliases, no singular/plural guessing | `RequestNormalizer` | RequestNormalizer, Context* | ✅ |
| 5 | Reserved properties; others are shorthand filters | `RequestNormalizer::RESERVED` (+ `ids`, `filter`, `and`, `or`, `whereHas`, `methodCalls`, `trashed`, `customAction`, `replace`) | RequestNormalizer | ⚠️ R1 |
| 6 | Actions get/create/update/delete/restore | `Enums\Action`, `QueryEngine` | WriteActions, Context* | ✅ R3 |
| 7 | `id` direct lookup | `QueryScope`, `ReadAction` | ReadAction (ids, injection), SqlInjection | ✅ |
| 8–10 | Shorthand filters, `value::operator`, `in`/`notIn` arrays | `ValueGrammar`, `FilterParser` | ValueGrammar, FilterParser, ReadAction | ✅ R14 |
| 9, 44 | Operator set, per-type and per-field restriction | `Enums\Operator`, `ResourceFactory`, `FilterApplier` | Enums, ResourceFactory, ReadAction | ✅ |
| 11, 12 | Verbose filters, nested boolean groups (spec examples) | `FilterParser` | FilterParser, ReadAction, Context* | ✅ |
| 13 | Column selection (`columns`/`fields`), validated | `ReadAction`, `RequestNormalizer` | ReadAction, SqlInjection | ✅ R1 |
| 14 | Ordering (`orderBy`, `sort`) | `OrderApplier` | ReadAction, RequestNormalizer | ✅ R1 |
| 15, 16 | `page`/`perPage` metadata; `limit`/`offset` | `ReadAction`, `ResourceResult::paginationOf` | ReadAction, Workflow (walking every page) | ✅ R6 |
| 17–20 | Includes, depth, relationship columns, filters, ordering | `IncludePlanner`, `RelationInspector` | ReadAction, Rest*, Context* | ✅ |
| 21 | Parent filtering by relationship | `FilterApplier::applyRelationship` | ReadAction, Rest*, Context* | ✅ |
| 24–26 | Request references, collection references, dependency graph | `ReferenceResolver`, `RequestExecutor` | ReferenceResolver, RequestExecutor, Context* | ✅ R15 |
| 27 | Circular dependency error | `RequestExecutor::executionOrder` | RequestExecutor, Context* | ✅ |
| 28–30, 32 | Create, update, delete | `Create/Update/DeleteAction` | WriteActions, Context*, Rest* | ✅ |
| 31 | Update by filter, disabled by default | `UpdateAction::updateMany`, `allow_mass_update`, cap | WriteActions, AccessControl | ✅ R12 |
| 33, 34, 66 | Chained and multi-level creates | references + dependency order | RequestExecutor, Context*, Workflow | ✅ |
| 35 | Atomic transactions | `RequestExecutor` (DB transaction) | RequestExecutor, Context*, Workflow | ⚠️ default connection |
| 36 | Partial success | per-request results | RequestExecutor, Context* | ✅ R9 |
| 37 | Bulk operations, `allOrNothing` | `BulkAction` | WriteActions, Context* | ✅ R10 |
| 38 | Validation from schema, model config, custom rules | `RuleBuilder`, `WriteValidator`, `ProvidesApiValidation` | WriteActions | ✅ |
| 39, 40 | HTTP statuses; error shape (arrays) | `Exceptions\*`, `ErrorRenderer`, `ResponseFactory::status` | Rest*, Context*, ValueObjects, InputHardening | ✅ R7, R8 |
| 41–43, 45 | Explicit model/field/relationship exposure, config format | `ResourceFactory`, `ResourceRegistry` | ResourceFactory | ✅ R2, R11, R12 |
| 42 | Readable/writable/restricted/never exposed | `FieldDefinition`, `EffectivePermissions` | Permissions, AccessControl, ReadAction | ✅ |
| 46 | Sanctum, session cookies for first party, tokens for integrations | `Authenticate`, stateful middleware | Authentication, InputHardening (CSRF) | ✅ (host configures stateful domains/CORS) |
| 47 | API client identity, tokens, creator reference | `Models\ApiClient`, `ApiTokenManager` | AuthComponent, ConsoleCommands | ✅ |
| 48, 49 | Permission groups; config → group → token hierarchy, narrowing only | `AccessRules`, `EffectivePermissions` | Permissions, Authentication, AccessControl | ✅ R20 |
| 50 | Automatic query restrictions (`@actor.*`) | `EffectivePermissions::constraints`, `QueryScope` | Permissions, ReadAction, WriteActions, AccessControl | ✅ |
| 51, 52 | Rate limits and quotas, config → group → token | `EnforceRateLimit`, `QuotaManager`, `EnforceQuota` | AuthComponent, Operations | ✅ R28, R29 |
| 53 | Rate/quota in headers and body | `HandleApiExceptions`, `ResponseFactory` | Operations, ResponseComponent | ✅ R6 |
| 54, 55 | URL versioning, deprecation (headers + body) | `routes/api.php`, `HandleApiExceptions` | Operations, ResponseComponent | ✅ R27 |
| 56, 57, 58 | Self-describing metadata, response modes, `fullInfo`/`columnData`/`formData`/`dataOnly`/`dataOnlySlim`, combined modes | `MetadataBuilder`, `ResponseOptions`, `ResponseFactory` | ResponseComponent, Rest*, Context*, Workflow | ✅ R5 |
| 59 | Idempotency keys | `HandleIdempotency` | Operations, E2E | ✅ R26 |
| 60 | Audit logging, no plaintext tokens | `AuditRequests`, `AuditCollector`, loggers | Operations, E2E | ⚠️ R21 (ids, no diffs) |
| 61, 62 | Token expiry, revocation, rotation with overlap, cleanup | `ApiTokenManager`, commands | AuthComponent, Authentication, ConsoleCommands | ✅ R22 |
| 63 | Execution pipeline | `RequestExecutor`, `QueryEngine` | all integration suites | ✅ |
| 65, 67, 68 | Full read, transaction, branches, shorthand ≡ verbose examples | – | Context*, ReadAction | ✅ |
| 69 | Design principles | see [security.md](security.md) | Security suite | ✅ |
| 70 | Reusable Composer package | `composer.json`, provider, config, migrations | dev-app E2E, CI matrix | ✅ |
| 71 | Items to finalize | all resolved | [decisions.md](decisions.md) R1–R30 | ✅ |

## REST API specification

| § | Requirement | Implementation | Tests | |
|---|---|---|---|---|
| 1, 67 | Shared engine and serializer | as above | Context* | ✅ |
| 2, 73 | Canonical names, camelCase metadata | `RestRequestParser`, `ResponseFactory` | Rest*, ResponseComponent | ✅ R1, R6 |
| 3 | `/api/v1/...` versioning | `routes/api.php` | Operations | ✅ |
| 4 | Plural resource names from config | `ResourceRegistry` | ResourceFactory | ✅ |
| 5, 6 | Standard routes, method semantics (GET/POST/PATCH/PUT/DELETE, restore, actions, bulk) | `ResourceController` | Rest* | ✅ |
| 7, 8 | Auth (Sanctum), authorization hierarchy | `Authenticate` | Authentication, AccessControl | ✅ |
| 9, 10 | Collection and record reads | `ReadAction` | Rest* | ✅ R4 |
| 11–13, 15–17 | Simple/explicit filters, operator syntax, `in`/`notIn`/`between`, null | `RestRequestParser`, `ValueGrammar` | RestRequestParser, Rest* | ✅ R14 |
| 14 | Canonical operators | `Enums\Operator` | Enums | ✅ |
| 18, 19 | JSON boolean tree in `filters` (shorthand and verbose) | `RestRequestParser`, `FilterParser` | Rest*, RestRequestParser | ✅ |
| 20–24 | `columns`, `orderBy`, pagination with links, first/last page, limit/offset | `ReadAction`, `ResponseFactory` | Rest*, Workflow, ResponseComponent | ✅ |
| 25–28 | `include`, relationship exposure (deny by default), `relationships[...]` options, depth | `IncludePlanner` | Rest*, ReadAction, InputHardening | ✅ R2 |
| 29, 30 | `whereHas`, relationship counts | `FilterParser::parseWhereHas`, `FilterApplier` | Rest*, ReadAction | ✅ |
| 31 | `methodCalls` (no arbitrary methods) | `MethodCallInvoker` | ReadAction, Rest*, SqlInjection | ✅ |
| 32–39 | Response modes, `responseMeta`, REST/Context compatibility | `ResponseOptions`, `ResponseFactory` | Rest*, ResponseComponent | ✅ |
| 40–44 | Create (201), PATCH, PUT, DELETE, restore | actions + controller | Rest*, WriteActions | ✅ R23, R24 |
| 45 | Custom actions (record/collection, validation, authorization) | `CustomActionRunner` | WriteActions, Rest*, AccessControl | ✅ R16 |
| 46–49 | Bulk create/update/delete, partial success | `BulkAction` | Rest*, WriteActions | ✅ R25 |
| 50–53 | Validation, error shapes, status codes | – | Rest*, Security | ✅ |
| 54–57 | Model/column/relationship exposure; unsafe mode refused in production | `ResourceFactory` | ResourceFactory, InputHardening | ✅ R11 |
| 58–60 | Rate limits, quotas, metadata | see above | Operations | ✅ |
| 61–65 | Deprecation, idempotency, audit, token rotation, cleanup | see above | Operations, ConsoleCommands | ✅ |
| 66 | REST execution pipeline | middleware + `RequestExecutor` | Rest* | ✅ |
| 72 | REST ↔ Context mapping table | – | Context*, Workflow | ⚠️ REST has no mass update |
| 74, 75 | Package goal; remaining decisions | – | – | ✅ R14–R26 |

## Requirement checklist from the project brief

| Requirement | Status | Evidence |
|---|---|---|
| Standalone Composer package, Laravel 12/13 | ✅ | `composer.json`; CI matrix; local runs on 8.2/L12, 8.3/L13, 8.4/L13 |
| Docker development environment (PHP, Composer, MySQL, dev Laravel app consuming the package) | ✅ | `docker/`, `docker-compose.yml`, `dev.ps1`, `Makefile` |
| Unit, component, integration, feature, security tests | ✅ | `tests/` (≈820 tests) + dev-app E2E |
| Pint, Larastan, `composer validate`, GitHub Actions, version matrix | ✅ | `pint.json`, `phpstan.neon.dist`, `.github/workflows/ci.yml` |
| Documentation | ✅ | README + `docs/` |
| No placeholders / skipped tests | ✅ | no skipped or incomplete tests; remaining limitations are listed in [decisions.md](decisions.md) |
