# Specification traceability checklist

Legend: ✅ implemented and tested · ⚠️ implemented with a documented decision (see [decisions.md](decisions.md)) · ❌ not implemented.
Tests are in `tests/<Suite>/…`; `E2E` is `dev-app-overlay/tests/E2E/PackageE2ETest.php` (real HTTP against the dev app).
Short names: **Unit**: Enums, ListSplitter, ValueGrammar, FilterParser, ValueCoercer, RequestNormalizer, RestRequestParser, Permissions, ReferenceResolver, ValueObjects · **Component**: ResourceFactory, ReadAction, WriteActions, RequestExecutor, AuthComponent, ResponseComponent · **Integration**: RestApi, ContextApi, Authentication, Operations · **Feature**: Workflow, ConsoleCommands · **Security**: SqlInjection, AccessControl, InputHardening.

## Context API specification

| § | Requirement | Implementation | Tests | |
|---|---|---|---|---|
| 1, 64 | REST and Context share one engine | `RestRequestParser` → `RequestNormalizer` → `RequestExecutor`/`QueryEngine` | ContextApi (`rest_and_context_return_the_same_records…`), Workflow | ✅ |
| 2 | `POST /api/v1/context` | `routes/api.php`, `ContextController` | ContextApi, Operations (custom path/prefix) | ✅ |
| 3, 22 | Named requests, many per call | `RequestExecutor` | ContextApi, RequestExecutor | ✅ |
| 4, 23 | Resource shorthand, aliases, no singular/plural guessing | `RequestNormalizer` | RequestNormalizer, ContextApi | ✅ |
| 5 | Reserved properties; others are shorthand filters | `RequestNormalizer::RESERVED` (+ `ids`, `filter`, `and`, `or`, `whereHas`, `methodCalls`, `trashed`, `customAction`, `replace`) | RequestNormalizer | ⚠️ R1 |
| 6 | Actions get/create/update/delete/restore | `Enums\Action`, `QueryEngine` | WriteActions, ContextApi | ✅ R3 |
| 7 | `id` direct lookup | `QueryScope`, `ReadAction` | ReadAction (ids, injection), SqlInjection | ✅ |
| 8–10 | Shorthand filters, `value::operator`, `in`/`notIn` arrays | `ValueGrammar`, `FilterParser` | ValueGrammar, FilterParser, ReadAction | ✅ R14 |
| 9, 44 | Operator set, per-type and per-field restriction | `Enums\Operator`, `ResourceFactory`, `FilterApplier` | Enums, ResourceFactory, ReadAction | ✅ |
| 11, 12 | Verbose filters, nested boolean groups (spec examples) | `FilterParser` | FilterParser, ReadAction, ContextApi | ✅ |
| 13 | Column selection (`columns`/`fields`), validated | `ReadAction`, `RequestNormalizer` | ReadAction, SqlInjection | ✅ R1 |
| 14 | Ordering (`orderBy`, `sort`) | `OrderApplier` | ReadAction, RequestNormalizer | ✅ R1 |
| 15, 16 | `page`/`perPage` metadata; `limit`/`offset` | `ReadAction`, `ResourceResult::paginationOf` | ReadAction, Workflow (walking every page) | ✅ R6 |
| 17–20 | Includes, depth, relationship columns, filters, ordering | `IncludePlanner`, `RelationInspector` | ReadAction, RestApi, ContextApi | ✅ |
| 21 | Parent filtering by relationship | `FilterApplier::applyRelationship` | ReadAction, RestApi, ContextApi | ✅ |
| 24–26 | Request references, collection references, dependency graph | `ReferenceResolver`, `RequestExecutor` | ReferenceResolver, RequestExecutor, ContextApi | ✅ R15 |
| 27 | Circular dependency error | `RequestExecutor::executionOrder` | RequestExecutor, ContextApi | ✅ |
| 28–30, 32 | Create, update, delete | `Create/Update/DeleteAction` | WriteActions, ContextApi, RestApi | ✅ |
| 31 | Update by filter, disabled by default | `UpdateAction::updateMany`, `allow_mass_update`, cap | WriteActions, AccessControl | ✅ R12 |
| 33, 34, 66 | Chained and multi-level creates | references + dependency order | RequestExecutor, ContextApi, Workflow | ✅ |
| 35 | Atomic transactions | `RequestExecutor` (DB transaction) | RequestExecutor, ContextApi, Workflow | ⚠️ default connection |
| 36 | Partial success | per-request results | RequestExecutor, ContextApi | ✅ R9 |
| 37 | Bulk operations, `allOrNothing` | `BulkAction` | WriteActions, ContextApi | ✅ R10 |
| 38 | Validation from schema, model config, custom rules | `RuleBuilder`, `WriteValidator`, `ProvidesApiValidation` | WriteActions | ✅ |
| 39, 40 | HTTP statuses; error shape (arrays) | `Exceptions\*`, `ErrorRenderer`, `ResponseFactory::status` | RestApi, ContextApi, ValueObjects, InputHardening | ✅ R7, R8 |
| 41–43, 45 | Explicit model/field/relationship exposure, config format | `ResourceFactory`, `ResourceRegistry` | ResourceFactory | ✅ R2, R11, R12 |
| 42 | Readable/writable/restricted/never exposed | `FieldDefinition`, `EffectivePermissions` | Permissions, AccessControl, ReadAction | ✅ |
| 46 | Sanctum, session cookies for first party, tokens for integrations | `Authenticate`, stateful middleware | Authentication, InputHardening (CSRF) | ✅ (host configures stateful domains/CORS) |
| 47 | API client identity, tokens, creator reference | `Models\ApiClient`, `ApiTokenManager` | AuthComponent, ConsoleCommands | ✅ |
| 48, 49 | Permission groups; config → group → token hierarchy, narrowing only | `AccessRules`, `EffectivePermissions` | Permissions, Authentication, AccessControl | ✅ R20 |
| 50 | Automatic query restrictions (`@actor.*`) | `EffectivePermissions::constraints`, `QueryScope` | Permissions, ReadAction, WriteActions, AccessControl | ✅ |
| 51, 52 | Rate limits and quotas, config → group → token | `EnforceRateLimit`, `QuotaManager`, `EnforceQuota` | AuthComponent, Operations | ✅ R28, R29 |
| 53 | Rate/quota in headers and body | `HandleApiExceptions`, `ResponseFactory` | Operations, ResponseComponent | ✅ R6 |
| 54, 55 | URL versioning, deprecation (headers + body) | `routes/api.php`, `HandleApiExceptions` | Operations, ResponseComponent | ✅ R27 |
| 56, 57, 58 | Self-describing metadata, response modes, `fullInfo`/`columnData`/`formData`/`dataOnly`/`dataOnlySlim`, combined modes | `MetadataBuilder`, `ResponseOptions`, `ResponseFactory` | ResponseComponent, RestApi, ContextApi, Workflow | ✅ R5 |
| 59 | Idempotency keys | `HandleIdempotency` | Operations, E2E | ✅ R26 |
| 60 | Audit logging, no plaintext tokens | `AuditRequests`, `AuditCollector`, loggers | Operations, E2E | ⚠️ R21 (ids, no diffs) |
| 61, 62 | Token expiry, revocation, rotation with overlap, cleanup | `ApiTokenManager`, commands | AuthComponent, Authentication, ConsoleCommands | ✅ R22 |
| 63 | Execution pipeline | `RequestExecutor`, `QueryEngine` | all integration suites | ✅ |
| 65, 67, 68 | Full read, transaction, branches, shorthand ≡ verbose examples | – | ContextApi, ReadAction | ✅ |
| 69 | Design principles | see [security.md](security.md) | Security suite | ✅ |
| 70 | Reusable Composer package | `composer.json`, provider, config, migrations | dev-app E2E, CI matrix | ✅ |
| 71 | Items to finalize | all resolved | [decisions.md](decisions.md) R1–R30 | ✅ |

## REST API specification

| § | Requirement | Implementation | Tests | |
|---|---|---|---|---|
| 1, 67 | Shared engine and serializer | as above | ContextApi | ✅ |
| 2, 73 | Canonical names, camelCase metadata | `RestRequestParser`, `ResponseFactory` | RestApi, ResponseComponent | ✅ R1, R6 |
| 3 | `/api/v1/...` versioning | `routes/api.php` | Operations | ✅ |
| 4 | Plural resource names from config | `ResourceRegistry` | ResourceFactory | ✅ |
| 5, 6 | Standard routes, method semantics (GET/POST/PATCH/PUT/DELETE, restore, actions, bulk) | `ResourceController` | RestApi | ✅ |
| 7, 8 | Auth (Sanctum), authorization hierarchy | `Authenticate` | Authentication, AccessControl | ✅ |
| 9, 10 | Collection and record reads | `ReadAction` | RestApi | ✅ R4 |
| 11–13, 15–17 | Simple/explicit filters, operator syntax, `in`/`notIn`/`between`, null | `RestRequestParser`, `ValueGrammar` | RestRequestParser, RestApi | ✅ R14 |
| 14 | Canonical operators | `Enums\Operator` | Enums | ✅ |
| 18, 19 | JSON boolean tree in `filters` (shorthand and verbose) | `RestRequestParser`, `FilterParser` | RestApi, RestRequestParser | ✅ |
| 20–24 | `columns`, `orderBy`, pagination with links, first/last page, limit/offset | `ReadAction`, `ResponseFactory` | RestApi, Workflow, ResponseComponent | ✅ |
| 25–28 | `include`, relationship exposure (deny by default), `relationships[...]` options, depth | `IncludePlanner` | RestApi, ReadAction, InputHardening | ✅ R2 |
| 29, 30 | `whereHas`, relationship counts | `FilterParser::parseWhereHas`, `FilterApplier` | RestApi, ReadAction | ✅ |
| 31 | `methodCalls` (no arbitrary methods) | `MethodCallInvoker` | ReadAction, RestApi, SqlInjection | ✅ |
| 32–39 | Response modes, `responseMeta`, REST/Context compatibility | `ResponseOptions`, `ResponseFactory` | RestApi, ResponseComponent | ✅ |
| 40–44 | Create (201), PATCH, PUT, DELETE, restore | actions + controller | RestApi, WriteActions | ✅ R23, R24 |
| 45 | Custom actions (record/collection, validation, authorization) | `CustomActionRunner` | WriteActions, RestApi, AccessControl | ✅ R16 |
| 46–49 | Bulk create/update/delete, partial success | `BulkAction` | RestApi, WriteActions | ✅ R25 |
| 50–53 | Validation, error shapes, status codes | – | RestApi, Security | ✅ |
| 54–57 | Model/column/relationship exposure; unsafe mode refused in production | `ResourceFactory` | ResourceFactory, InputHardening | ✅ R11 |
| 58–60 | Rate limits, quotas, metadata | see above | Operations | ✅ |
| 61–65 | Deprecation, idempotency, audit, token rotation, cleanup | see above | Operations, ConsoleCommands | ✅ |
| 66 | REST execution pipeline | middleware + `RequestExecutor` | RestApi | ✅ |
| 72 | REST ↔ Context mapping table | – | ContextApi, Workflow | ⚠️ REST has no mass update |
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
