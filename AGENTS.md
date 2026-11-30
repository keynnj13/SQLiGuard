# SQLiGuard Project Rules

SQLiGuard is a fourth-year BSIT project: a web input security demonstrator comparing vulnerable and parameterized queries against SQL injection in a controlled lab environment. The full architecture, database boundaries and role definitions are in `docs/architecture.md`; read it before starting work. These project rules take precedence over the generic Laravel Boost guidelines below where they conflict. Keep this section outside the Boost block so `php artisan boost:update` preserves it.

## Scope

- Implement only the approved features in `docs/architecture.md`. Do not add features, packages or abstractions outside that scope.
- Work one phase at a time and stop when the requested phase is complete.
- The main demonstration page compares Vulnerable Mode and Secure Mode side by side, using the same input. Never replace it with a single mode toggle.

## Stack

- Laravel 13, PHP 8.3+, PostgreSQL 18, Blade, Bootstrap 5, minimal JavaScript, Chart.js (dashboards only), Vite.
- Bootstrap and Chart.js are npm packages bundled by Vite. Do not add Tailwind, Livewire, Inertia, Vue, React, jQuery, CDN-hosted assets or other UI frameworks.
- Pages use the `<x-layouts.app>` layout component and Bootstrap classes.

## Database Connections

- `pgsql` (account `sqliguard_app`) is the default connection. Use it for users, authentication, application records, test history, activity logs, dashboard data, administrative records and all migrations.
- `lab` (account `sqliguard_lab`, `search_path` = `lab`) is used only for demonstration queries (both modes) against fake demonstration tables in the `lab` schema.
- Application tables live in schema `public`. Demonstration tables live only in schema `lab`, which `sqliguard_app` owns.
- Never run intentionally vulnerable queries on `pgsql`, and never read or write application data through `lab`.
- Never grant `sqliguard_lab` write, TRUNCATE, TEMP or DDL privileges, any access to schema `public`, or default privileges. Never weaken permissions to make a demonstration work. Any permission change needs an explanation and the user's approval first.
- Demonstration tables are created by migrations on `pgsql` as `Schema::create('lab.<table>', ...)`, contain only fictitious data, and receive an explicit `DB::statement('GRANT SELECT ON lab.<table> TO sqliguard_lab')` in the same migration.
- Superuser-only database setup lives in `database/provisioning/lab-hardening.sql`. It is not a migration, because `sqliguard_app` intentionally lacks those rights.
- Lab migrations return early on non-PostgreSQL drivers (the SQLite test database has no `lab` schema). Fake lab data is defined and written only by `App\Demonstrations\LabDemoDataResetter`, used by the repeatable `LabDemoSeeder` and the administrator reset in Lab Controls.
- Lab data resets write only the five allowlisted `lab.demo_*` tables, through `pgsql` (never `lab`), in one transaction, with plain DELETE (child first) and INSERT (parent first). Never use TRUNCATE, CASCADE, DDL, grants or sequence resets for them. Failures surface only as fixed messages. Tests must never reset or write to `sqliguardDB`: use a mocked resetter or an isolated test connection.
- Never give `sqliguard_lab` access to `lab.demo_account_credentials`. The only function it may execute is `lab.demo_password_matches()`. Any new function needs approval, `SECURITY DEFINER` with a pinned `search_path`, and `REVOKE ALL … FROM PUBLIC`.
- `lab.demo_password_matches()` is a known Boolean password-guessing oracle through Vulnerable Mode (`docs/architecture.md` section 4.4).
  - Only `demo.analyst` / `Analyst-Lab-2026` is a known fake password. All other fake accounts get random passwords from `LabDemoDataResetter::randomPassword()` on every seed or reset.
  - Never hardcode, print, log or assert-display those passwords, and never reintroduce guessable fake passwords.
- Unsalted SHA-256 is only for fake lab credentials. Application accounts always use Laravel's `hashed` cast (bcrypt). Never use SHA-256 or any fast hash for real passwords.
- Never edit existing migrations, and never drop or recreate the database or its tables. Add new migrations instead.
- Tests use in-memory SQLite as the default connection (`phpunit.xml`). Never point `RefreshDatabase` or similar traits at `sqliguardDB`. `tests/Feature/LabConnectionBoundaryTest.php` (group `lab-database`) must keep passing.

## Security Rules

- Vulnerable Mode availability comes only from `App\Demonstrations\VulnerableMode::isAvailable()`: `APP_ENV=local` AND the administrator setting `lab_control_settings.vulnerable_mode_enabled = true` (Lab Controls). The environment is checked first and the setting is never read outside `local`; the setting can only make the rule stricter and must never override the local-environment restriction. A missing or unreadable setting fails closed (Vulnerable Mode refused, fixed warning without details). Availability is resolved once per request (`VulnerableModeAvailability`), so the runner and executor always agree; do not cache it beyond the request. Secure Mode never consults the setting. Check it server-side, never only in views. Whenever it is available, show the visible warning (`<x-lab-warning />`).
- String-built SQL may only be executed by `App\Demonstrations\VulnerableQueryExecutor`:
  - fresh unregistered `lab` connection
  - read-only transaction, always rolled back
  - native `prepare()`/`execute()` (never `exec()` or emulated prepares with input)
  - fixed wrapper with row and length limits
  - disconnect afterwards

  Never add an endpoint that accepts SQL, table, column or schema names. Demonstrations use fixed templates where input fills value positions only.
- Secure Mode uses the Query Builder or bound parameters on the managed `lab` connection. A read-only account does not replace parameterization. Never interpolate bound values into the displayed secure SQL.
- Map database errors to fixed messages through `App\Enums\DemonstrationErrorCategory`: `fromSqlState()` is the single SQLSTATE mapping and `safeMessage()` supplies the fixed message. Never log demonstration input.
- Use Form Requests for all application input, policies or gates for administrative operations, and Laravel authentication with hashed passwords.
- Escape output with `{{ }}`. Never use `{!! !!}` for user input, generated queries or query results.
- Never show users database credentials, stack traces or raw exception messages. `QueryException` messages include host and database names, so show sanitized summaries instead.
- Demonstration data must be fictitious: no real credentials or personal information.
- Keep secrets in `.env` only, and never commit `.env`. `.env.example` must never contain real credentials.
- `APP_DEBUG=true` is for normal local development only. It must be `false` during live demonstrations (`docs/architecture.md` section 6.1).
- Run each vulnerable demonstration query on a fresh `lab` connection and never reuse that session for Secure Mode, because injected SQL can change session settings such as `statement_timeout`.

## Authentication and Roles

- Roles come only from `App\Enums\Role` (`administrator`, `student`). Check them with `User::hasRole()` / `User::isAdministrator()`, never with string comparisons.
- Protect role areas with the `role:` route middleware (`role:administrator`, `role:student`) inside the `auth` + `auth.session` group, and authorize every account action with `UserPolicy`. Hiding a link is never authorization.
- `role` and `is_active` are not mass assignable. Set them explicitly with `forceFill()` only in administrator actions or the create-admin command.
- Never add public registration, password-reset routes, seeded or default accounts, or hardcoded credentials. The first administrator is created with `php artisan sqliguard:create-admin`.
- Keep the account integrity rules in `Admin\UserController`: no self role change, no self deactivation, and at least one active administrator, checked under `lockForUpdate()` in the same transaction.
- New passwords use `Password::defaults()` and the `hashed` cast. Never render, log or return a password or its hash.
- Authentication and account data use the `pgsql` connection only, never `lab`.

## Verification

- Never report a task as complete without running `php artisan test --compact` and `vendor/bin/pint --dirty --format agent`, and reporting the results.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
