# Development environment

Everything runs in Docker: you only need Docker (and Docker Compose v2).

| Service | Purpose |
|---|---|
| `php` (profile `tools`) | PHP 8.4 CLI with `pdo_mysql`, `bcmath`, `intl`, `zip`, `pcntl`, `pcov`; Composer 2. Mounts the repository at `/package` (vendor lives in a named volume). |
| `mysql` | MySQL 8.4 with databases `core_api_testing` (package tests) and `core_api_dev` (dev app); data in the `mysql_data` volume. |
| `app` | The development Laravel application, served on `http://localhost:8088` (`APP_PORT`). |

Configuration is by environment variables with defaults (see `.env.example`; copy to `.env` to override): `PHP_VERSION`, `APP_PORT`, `MYSQL_PORT`, `DB_*`.

## Commands

| Task | PowerShell (`./dev.ps1 …`) | Make | Raw Docker |
|---|---|---|---|
| Build image + install dependencies | `install` | `make install` | `docker compose build php && docker compose run --rm php composer install` |
| Run all tests | `test` | `make test` | `docker compose run --rm php vendor/bin/phpunit` |
| One suite | `unit` · `component` · `integration` · `feature` · `security` | `make unit` … | `… phpunit --testsuite Unit` |
| One test | `test --filter name` | `make test ARGS="--filter name"` | `… phpunit --filter name` |
| Coverage (needs pcov) | `coverage` | `make coverage` | `… composer test:coverage` |
| Formatting check / fix | `lint` / `format` | `make lint` / `make format` | `… composer lint` / `format` |
| Static analysis | `analyse` | `make analyse` | `… composer analyse` |
| Everything (validate + lint + analyse) | `quality` | `make quality` | `… composer quality` |
| Everything incl. tests | `ci` | `make ci` | `… composer ci` |
| Shell in the tooling container | `shell` | `make shell` | `docker compose run --rm php bash` |
| Start / stop services | `up` / `down` / `reset` (also removes volumes) | `make up` … | `docker compose up -d mysql app` |

### Test suites

| Suite | Scope |
|---|---|
| `Unit` | Pure classes in isolation (parsers, grammar, coercion, permissions, value objects). No database. |
| `Component` | Collaborating classes against real MySQL: resource configuration, query engine, writes, bulk, executor (including stubbed engines returning unexpected results), auth components, metadata/responses. |
| `Integration` | Real HTTP requests through the Laravel kernel (routing, middleware, validation, database): REST, Context, authentication, rate limits, quotas, idempotency, audit, versioning. |
| `Feature` | Multi-step scenarios (lifecycles, checkout, pagination walks, permission changes) and console commands. |
| `Security` | SQL injection, authentication/authorization, IDOR, mass assignment, data exposure, XSS, CSRF, malformed/oversized input, information leakage. |

Tests are independent and order-agnostic: the schema is built once per run and every test runs inside a rolled-back transaction (`RefreshDatabase`). The fixture models and tables live in `tests/Fixtures`.

REST and Context HTTP tests are grouped by area in `tests/Integration/Rest/` and `tests/Integration/Context/`; their shared client and request helpers are in `tests/Integration/ApiIntegrationTestCase.php`. Each folder also has a `*CoverageTest.php` for end-to-end parameter and lifecycle smoke tests.

## The development app

`composer dev:install` (run inside the tooling container) creates a Laravel skeleton in the `dev_app` volume, applies `dev-app-overlay/` (models, config, migration, seeder, E2E tests), requires this package through a Composer **path repository** (symlinked to `/package`, so edits are live), installs Sanctum, migrates and seeds. The seeder prints a dev token once.

```powershell
./dev.ps1 dev-install            # one-time (idempotent)
docker compose up -d app          # http://localhost:8088
curl.exe -H "Authorization: Bearer <token>" "http://localhost:8088/api/v1/customers?responseMode=dataOnlySlim"
./dev.ps1 dev-test                # end-to-end tests over real HTTP (the php container calls the app container)
```

Edit the dev app by changing files under `dev-app-overlay/` and re-running `dev-install` (or `dev-test`, which re-syncs the overlay).

## Compatibility matrix

CI (`.github/workflows/ci.yml`) runs quality checks once (PHP 8.4), the whole suite on PHP 8.2/8.3/8.4 × Laravel 12/13 (8.2 + 13 excluded: Laravel 13 needs 8.3), and a Docker job that installs the dev app and runs the E2E suite. To reproduce a cell locally:

```powershell
$env:PHP_VERSION = '8.2'; docker compose build php        # builds core-api-php:8.2
docker run --rm --network core-api_default -v "${PWD}:/src:ro" -e DB_HOST=mysql -e DB_DATABASE=core_api_testing -e DB_USERNAME=core_api -e DB_PASSWORD=secret core-api-php:8.2 sh -c '
  cp -r /src /work && cd /work && rm -rf vendor &&
  composer require --no-update --dev "laravel/framework:^12.0" "orchestra/testbench:^10.0" &&
  composer update && vendor/bin/phpunit'
```

Verified locally: PHP 8.2 / Laravel 12.71, PHP 8.3 / Laravel 13.40 (PHPUnit 12) and PHP 8.4 / Laravel 13.40 (PHPUnit 13): all suites green.

## Quality gates

* **Laravel Pint** (`pint.json`, Laravel preset) – `composer lint`
* **PHPStan + Larastan** level 6 (`phpstan.neon.dist`) – `composer analyse`
* **Composer** – `composer validate --strict`
* **Tests** – `composer test` (and per suite)

## Troubleshooting

* *Port already allocated*: set `APP_PORT` (default 8088) or `MYSQL_PORT` in `.env`.
* *PowerShell prints `NativeCommandError` for Docker progress output*: harmless; use `docker compose --progress quiet …` (the helper scripts do).
* *Start from scratch*: `./dev.ps1 reset` removes containers and volumes (database, vendor, dev app).
