# Next Steps

Status snapshot of where work stopped (2026-11-04).

## State at last verification

All on PHP 8.4 / Laravel 13 via Docker (`docker compose --progress quiet run --rm php ...`):

- `composer test`: 824 tests, 5918 assertions, passing (97.7% line coverage).
- `composer quality`: `composer validate --strict`, Pint (158 files) and PHPStan level 6 all clean.
- Compatibility runs passed earlier: PHP 8.2 / Laravel 12 and PHP 8.3 / Laravel 13.
- Dev app E2E: 7 tests passing; dev app served on http://localhost:8088.

## Immediate: re-verify after external edits

Several files were edited outside the last verification run (by the user or a formatter):

- `src/Models/IdempotencyKey.php`
- `tests/TestCase.php`, `tests/Fixtures/Support/ThrowingResolver.php`
- `tests/Component/*`, `tests/Feature/*`, `tests/Integration/*`, `tests/Security/*`, `tests/Unit/ValueObjectsTest.php`

Re-run:

```powershell
Remove-Item Env:PHP_VERSION -ErrorAction SilentlyContinue   # a stale value selects the wrong image
./dev.ps1 test
./dev.ps1 quality
```

If Pint or PHPStan report diffs in those files, run `composer format` and fix remaining issues.

## Remaining work

1. **Dev app E2E (todo "in progress")**: run `./dev.ps1 dev-install` then `./dev.ps1 dev-test` once more and confirm green after the re-verification above.
2. **Quality gates and CI**: confirm `.github/workflows/ci.yml` passes on GitHub (it has only been validated locally). Matrix: PHP 8.2/8.3/8.4 x Laravel 12/13, excluding 8.2 + 13, plus the dev-app Docker E2E job.
3. **Docs review**: README and `docs/` exist (`usage`, `security`, `architecture`, `decisions`, `spec-traceability`, `development`). Check test counts, the port (8088) and command names are still accurate after any further changes.
4. **Compat re-run** (optional, if source changed): PHP 8.2 / Laravel 12 and PHP 8.3 / Laravel 13, using the `core-api-php:8.2` / `core-api-php:8.3` images.

## Optional improvements

- Raise PHPStan from level 6 to 8. Level 8 currently reports 15 errors:
  - Array-shape mismatches in `CustomActionRunner`, `WriteValidator`, `UpdateAction`, `AuditRequests`, `RecordSerializer`, `FilterGroup`.
  - String casts of console options in `CreateClientCommand` and `CreateTokenCommand`.
  - `find()` return types in `CreateTokenCommand`, `RevokeTokenCommand`, `RotateTokenCommand`.
  - `whereRaw` literal-string in `FilterApplier`; `orderBy` direction type in `OrderApplier`.
- Add a release process (tagging, changelog) before publishing to Packagist.

## Reference

- Spec-to-implementation-to-test checklist: `docs/spec-traceability.md`
- Design decisions, spec-conflict resolutions and known limitations: `docs/decisions.md`
- Dev workflow and commands: `docs/development.md`
