# SQLiGuard Architecture

**SQLiGuard: A Web Input Security Demonstrator Comparing Vulnerable and Parameterized Queries Against SQL Injection in a Controlled Lab Environment**

This document records the approved architecture, database boundaries and feature scope. Update it when an approved decision changes. Status: Phase 5 complete (P5-A administrator Vulnerable Mode control, P5-B administrator lab data reset and P5-C dashboard and comparison analytics complete; P5-C accepted 2026-12-01). Phase 6 UI work: P6-0 UI foundation complete, P6-1 official branding complete (final review approved with minor follow-up, 2026-12-01). 2026-12-01.

## 1. Technology Stack

| Layer | Technology | Notes |
| --- | --- | --- |
| Language | PHP 8.3+ | Development machine runs PHP 8.5 (XAMPP CLI) |
| Framework | Laravel 13 | Standard Laravel directory structure and conventions |
| Database | PostgreSQL 18.4 | One database, `sqliguardDB`, with two connections and two schemas |
| Views | Blade | Shared layout: `<x-layouts.app>` |
| UI | Bootstrap 5.3 | Bundled from npm by Vite, with no CDN, so the lab works offline |
| JavaScript | Minimal | Bootstrap's JS (with Popper) only |
| Charts | Chart.js 4 | Bundled locally by Vite and imported only by `resources/js/dashboard.js`, which only the student and administrator dashboards load (section 12) |
| Build | Vite 8 + `laravel-vite-plugin` | Entries: `resources/css/app.css`, `resources/js/app.js` |
| Dev tooling | Laravel Boost, Pint, PHPUnit | Boost guidelines live in `CLAUDE.md` / `AGENTS.md` |

No other frontend frameworks or UI libraries are used.

## 2. Project Structure

The project follows the default Laravel 13 layout. New code goes in the conventional locations:

| Location | Purpose |
| --- | --- |
| `app/Console/Commands` | Artisan commands (`sqliguard:create-admin`) |
| `app/Enums` | `Role` (the single source of role identifiers), `DemonstrationType`, `PayloadCategory`, `DemonstrationErrorCategory`, `VulnerableModeState` |
| `app/Http/Controllers` | Thin controllers (`Auth/LoginController`, `DashboardController` (the `/dashboard` redirect), `StudentDashboardController`, `DemonstrationController`, `HistoryController`, `Admin/DashboardController`, `Admin/UserController`, `Admin/HistoryController`, `Admin/LabControlsController`, `Admin/LabDataResetController`) |
| `app/Http/Middleware` | `EnsureUserHasRole` (`role:` alias) and `EnsureAccountIsActive` |
| `app/Http/Requests` | Form Requests for every application input (`RunDemonstrationRequest`, `ComparisonHistoryRequest`, `DashboardPeriodRequest`, `Admin/ResetLabDataRequest`, login and account requests) |
| `app/Policies` | Authorization: `UserPolicy` (accounts), `ComparisonRecordPolicy` (history) and `LabControlSettingPolicy` (Lab Controls) |
| `app/Models` | Application models on the `pgsql` connection (`User`, `ComparisonRecord`, `LabControlSetting`) |
| `database/migrations` | All schema changes, run on `pgsql`. Existing migrations are never edited |
| `database/provisioning/lab-hardening.sql` | Superuser-only database setup (section 4.3) |
| `database/provisioning/render-provisioning.sql` | Database setup for Render's managed PostgreSQL, where no superuser is available (section 4.6) |
| `database/seeders` | Fictitious demonstration data. Never user accounts, which would have known passwords |
| `resources/views/components/layouts/app.blade.php` | Base Bootstrap layout and authenticated navigation |
| `resources/views/components/lab-warning.blade.php` | Vulnerable Mode warning banner |
| `resources/views/auth`, `admin`, `student`, `errors` | Login, role landing pages, account management, 403 page |
| `tests/Feature` | Feature tests, mirroring the path of the class under test |
| `docs/` | Project documentation |
| `app/Demonstrations` | Demonstration engine (section 9): the three demonstration definitions, `DemonstrationRunner`, `VulnerableQueryExecutor` (the only class that executes string-built SQL), `Comparison`, `ModeResult`, `ComparisonRecorder` (section 10), `VulnerableMode` with its per-request resolver `VulnerableModeAvailability` (section 11), `LabDemoDataResetter`, the single definition of the fictitious lab data and the only code that writes it (section 11.7), and `ComparisonStatistics`, the aggregate dashboard figures (section 12) |
| `app/Demonstrations/Classification` | `PayloadClassifier` and its read-only result `Classification` (section 9.5) |
| `app/Enums/DemonstrationType.php` | The three demonstration identifiers used in URLs |
| `database/seeders/LabDemoSeeder.php` | Repeatable fictitious data for the `lab` tables; delegates to `LabDemoDataResetter` |
| `resources/views/demonstrations` | Shared demonstration list and side-by-side comparison page, including the classification panel |
| `resources/views/history`, `resources/views/admin/history` | Comparison history lists and detail page (section 10) |
| `resources/views/admin/lab-controls` | Administrator Lab Controls page (section 11) |
| `resources/views/dashboards`, `resources/js/dashboard.js` | Shared comparison analytics partial, the invalid-period page and the dashboard-only Chart.js entry (section 12) |

## 3. Database Architecture

One PostgreSQL database (`sqliguardDB`, owned by `postgres`) holds two schemas and is accessed through two Laravel connections, each using a different PostgreSQL account.

```
                          ┌──────────────────── sqliguardDB ────────────────────┐
                          │ schema public (application)  schema lab (demo only) │
 Laravel app ── pgsql ──▶ │ sqliguard_app: owns tables   sqliguard_app: owns    │
   (default)              │   users, sessions, cache,      schema and demo      │
                          │   jobs, migrations,            tables (migrations)  │
                          │   comparison_records                                │
                          │                                                     │
 Demo runner ── lab ────▶ │ sqliguard_lab: no USAGE      sqliguard_lab: USAGE + │
                          │   on public                    SELECT on explicitly │
                          │                                granted tables only  │
                          └─────────────────────────────────────────────────────┘
```

**Deployment.** SQLiGuard is a standalone, single-host lab application: the Laravel application, its web server and the PostgreSQL server run on the same machine (the database is reached on `127.0.0.1`). The separation described here is between **database accounts and schemas**, not between machines or networks. No network isolation has been configured or verified.

**Application records vs. laboratory records.** Everything in `public` is real application data (accounts, sessions, comparison history). Everything in `lab` is fictitious demonstration data. Demonstration queries never read `public`, and application features never read `lab` through the restricted account.

### 3.1 `pgsql`: application connection (default)

- Account: `sqliguard_app`
- Configured by `DB_*` in `.env` and `config/database.php` → `connections.pgsql` (`search_path` = `public`)
- Used for: user accounts, authentication, sessions, cache, queue, comparison history (`public.comparison_records`, section 10), the administrator Lab Controls setting (`public.lab_control_settings`, section 11), and running every migration, including creating demonstration tables in the `lab` schema. There are no activity-log or dashboard tables, and `lab_control_settings` is the only settings table.

### 3.2 `lab`: demonstration connection

- Account: `sqliguard_lab`
- Configured by `LAB_DB_*` in `.env` and `config/database.php` → `connections.lab` (`search_path` = `lab`)
- Used **only** for demonstration queries, in both Vulnerable Mode and Secure Mode, against fake demonstration tables in the `lab` schema. Vulnerable Mode opens a fresh, unregistered connection with this configuration for every run; Secure Mode uses the managed connection (section 9.3).
- Application credentials are never used for intentionally vulnerable queries.
- Never used for comparison history: the recorder writes through `pgsql`, and the lab account has no privilege on `comparison_records` or its sequence.
- Usage in code: `DB::connection('lab')`.

Real passwords exist only in `.env`, which is git-ignored. `.env.example` lists the variable names with empty passwords.

### 3.3 Why two accounts and two schemas

The restricted account contains the damage: a successful injection in Vulnerable Mode can only reach what `sqliguard_lab` is allowed to read. The separate schema adds a second wall: the lab account has no USAGE on `public`, so it cannot even reference an application table by name.

Neither one stops disclosure from tables the lab account *can* read. Bypassing a `WHERE` clause on a demo table still exposes every row in it. That is why:

1. Demo tables contain only fictitious data, and
2. Secure Mode must use parameterized queries so that input can never change the query structure. The account and schema separation is defense in depth, not the fix.

## 4. Database Permission Boundaries

### 4.1 Permission matrix

| Privilege | `sqliguard_app` | `sqliguard_lab` |
| --- | --- | --- |
| CONNECT on `sqliguardDB` | Yes | Yes |
| TEMPORARY on `sqliguardDB` | No (not needed by Laravel) | **No** |
| Schema `public`: USAGE / CREATE | Yes / Yes | **No / No** |
| Application tables in `public` (`users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`, `comparison_records`, `lab_control_settings`) | Owner | **None** (no table or column privilege) |
| Sequences in `public` (including `comparison_records_id_seq`) | Owner | **None** (no USAGE, SELECT or UPDATE) |
| Schema `lab` | Owner (USAGE + CREATE) | USAGE only, **no CREATE** |
| `lab.demo_accounts`, `lab.demo_products`, `lab.demo_internal_projects`, `lab.demo_documents` | Owner | **SELECT only** (explicit per-table grant) |
| `lab.demo_account_credentials` (fake password digests) | Owner | **None** |
| Function `lab.demo_password_matches(bigint, text)` | Owner | **EXECUTE** (explicit). Not executable by PUBLIC |
| INSERT / UPDATE / DELETE / TRUNCATE anywhere | Own tables | **Never** |
| Superuser / CREATEDB / CREATEROLE / BYPASSRLS / REPLICATION | No | No |
| `statement_timeout` | Server default | **5s** (role setting) |
| Member of other roles | None | None |

### 4.2 Schema and migration approach for demonstration tables

- Demo tables are created by normal Laravel migrations on the default `pgsql` connection, using schema-qualified names. Laravel 13 supports `schema.table` references on PostgreSQL.
- Because `sqliguard_app` owns the `lab` schema and every table it creates, the same migration can grant access.
- **There are no default privileges for the SQLiGuard roles.** A new table in `lab` is invisible to `sqliguard_lab` until a migration grants it explicitly, and only `SELECT` is ever granted.
- Do not create functions, views or sequences in `lab` for the lab account to use unless that is separately approved. PostgreSQL grants EXECUTE on new functions to PUBLIC by default. The one approved exception is `lab.demo_password_matches()` (below).
- Writing the demonstration data, whether by re-seeding (`php artisan db:seed --class=LabDemoSeeder`) or by the administrator reset in Lab Controls (section 11.7), runs through `pgsql`, never through `lab`. Both use `App\Demonstrations\LabDemoDataResetter`, which refuses the `lab` connection.
- Demo migrations do nothing on non-PostgreSQL drivers. The in-memory SQLite test database has no `lab` schema, and demonstrations always query the real `lab` connection.

Implemented in `2026_11_05_143215_create_lab_demo_tables`:

| Object | Purpose | Explicit grant to `sqliguard_lab` |
| --- | --- | --- |
| `lab.demo_accounts` (id, username, display_name, account_type) | Fake login dataset (tautology) | `GRANT SELECT` |
| `lab.demo_account_credentials` (account_id, password_digest) | SHA-256 digests of the fake passwords | none, and `REVOKE ALL … FROM PUBLIC` |
| `lab.demo_products` (id, name, category, price, is_published) | Fake catalogue (UNION) | `GRANT SELECT` |
| `lab.demo_internal_projects` (id, codename, classification, budget) | Designated fake "hidden" rows for the UNION demonstration | `GRANT SELECT` |
| `lab.demo_documents` (id, title, owner_team, visibility) | Fake documents (comment) | `GRANT SELECT` |
| `lab.demo_password_matches(bigint, text) → boolean` | Fake password check | `REVOKE ALL … FROM PUBLIC`; `GRANT EXECUTE` |

**Why the password-check function exists.** A login query must reference the password in its `WHERE` clause, and PostgreSQL requires SELECT privilege on every referenced column. If the lab account could read a password column, a UNION injection could display it.

So the digests live in a table the lab account cannot read. The login query calls `lab.demo_password_matches()` instead. This function:

- is `SECURITY DEFINER`, owned by `sqliguard_app`
- has a pinned `search_path = pg_catalog, pg_temp`
- contains no dynamic SQL
- is `STABLE`/`STRICT`
- returns only a boolean

This is the narrowest privilege that lets the tautology bypass work without ever exposing a fake password or digest. It does, however, create a Boolean password-guessing oracle (section 4.4).

Seed the fake data with `php artisan db:seed --class=LabDemoSeeder`, or `php artisan db:seed`, which calls it. An administrator can do the same from Lab Controls (section 11.7). Both run `App\Demonstrations\LabDemoDataResetter`, the single definition of the sample rows, which:

- replaces the contents of the five `lab` tables in one transaction on `pgsql`, so it can be re-run safely
- keeps the same account IDs and records, with no duplicates
- never touches application tables

**Fake credentials.** Only `demo.analyst` has a known password, `Analyst-Lab-2026`, because it is published as a sample input.

Every other fake account (`demo.admin`, `demo.student`, `demo.guest`) gets a **new cryptographically random 20-character password on every seed or reset**: `Str::password(20)`, which picks characters with `random_int()`. Each password is hashed immediately and then discarded. It is never stored, printed, logged or shown in test output, so nobody knows it. The intended way to "log in" as those accounts is the injection itself.

Only the SHA-256 digests are stored, in `lab.demo_account_credentials`.

Pattern for further demo-table migrations:

```php
public function up(): void
{
    Schema::create('lab.<demo_table>', function (Blueprint $table) {
        // fictitious demonstration columns
    });

    DB::statement('GRANT SELECT ON lab.<demo_table> TO sqliguard_lab');
}

public function down(): void
{
    Schema::dropIfExists('lab.<demo_table>'); // drops its grants too
}
```

### 4.3 Superuser provisioning (`database/provisioning/lab-hardening.sql`)

The database is owned by `postgres`, and `sqliguard_app` deliberately has no rights to create schemas, change database ACLs or alter roles. These steps therefore cannot be migrations. They are kept in one idempotent, transactional script that the database administrator runs once:

```sh
psql -U postgres -h 127.0.0.1 -d sqliguardDB -f database/provisioning/lab-hardening.sql
```

| Step | Statement | Reason |
| --- | --- | --- |
| 1 | `REVOKE TEMPORARY ON DATABASE "sqliguardDB" FROM PUBLIC` | Removes the PostgreSQL default that let the lab account create temporary tables. Laravel does not need it, so it is not re-granted to `sqliguard_app` |
| 2 | `ALTER ROLE sqliguard_lab SET statement_timeout = '5s'` | Bounds `pg_sleep()` and expensive injected queries. Applies to new sessions |
| 3 | `CREATE SCHEMA lab AUTHORIZATION sqliguard_app`; `GRANT USAGE ON SCHEMA lab TO sqliguard_lab` | Dedicated demo schema that migrations can manage. The lab account can resolve names in it but cannot create anything |
| 4 | `REVOKE USAGE ON SCHEMA public FROM PUBLIC`; explicit `GRANT USAGE, CREATE ON SCHEMA public TO sqliguard_app` | Keeps the lab account out of the application schema entirely. The app keeps its explicit grants |

**Read-only verification.** The script ends with one read-only check query, run inside a `READ ONLY` transaction that is rolled back. To run **only** the checks, without any of the `GRANT`/`REVOKE`/`ALTER` statements above, define `verify_only`:

```sh
psql -U postgres -h 127.0.0.1 -d sqliguardDB -v verify_only=1 -f database/provisioning/lab-hardening.sql
```

The checks read only system catalogs and the `has_*_privilege()` functions, so any account that can connect (`postgres` or `sqliguard_app`) can run them. The output lists each check as `PASS` or `FAIL` and ends with `ALL 27 CHECKS PASSED`. If any check fails, the statement raises an error that names every failed check (`VERIFICATION FAILED: …`), and psql stops with a nonzero exit status (`ON_ERROR_STOP`). The 27 checks cover:

- `sqliguard_lab`: CONNECT but no TEMP, no elevated role attributes, no role memberships, `statement_timeout` = 5s
- schemas: no USAGE or CREATE on `public` for the lab account; USAGE but no CREATE on `lab`; CREATE on both for `sqliguard_app`
- `public.comparison_records`: exists, is owned by `sqliguard_app`, and the lab account holds no table, column or sequence (`comparison_records_id_seq`) privilege on it
- every relation and sequence in `public`: no privilege for the lab account, and nothing in `public` or `lab` granted to PUBLIC
- `lab`: the lab account's explicit table grants are exactly SELECT on the four `lab.demo_*` tables, with no write privilege, nothing on `lab.demo_account_credentials`, and EXECUTE on `lab.demo_password_matches(bigint, text)`

`tests/Feature/LabConnectionBoundaryTest.php`, `tests/Feature/Database/LabDemoPrivilegesTest.php` and `tests/Feature/Database/ComparisonRecordsSchemaTest.php` check the same boundary on every test run (group `lab-database`).

### 4.4 Known limits

- PostgreSQL system catalogs (`pg_catalog`, `information_schema`) are readable by every role. An injection can list table and column *names*, but cannot read rows from tables the lab account has no privileges on. This can be used to explain schema enumeration.
- `statement_timeout` is a user-settable parameter. Injected SQL such as `set_config('statement_timeout', '0', false)` could lift it for the rest of that database session. `VulnerableQueryExecutor` therefore:
  - runs each vulnerable query on a brand-new connection that is never registered for reuse, and disconnects it afterwards
  - sets `SET LOCAL statement_timeout = '5s'` inside a read-only transaction that is always rolled back

  Secure Mode never uses that session (section 9.3).
- The lab account can cancel or terminate its *own* role's backends (`pg_cancel_backend()`), as any PostgreSQL role can. An injection could therefore interrupt another student's concurrent demonstration query. This is acceptable for a supervised local lab.
- **Boolean password-guessing oracle.** `lab.demo_password_matches(account_id, password)` answers true or false for any guess. Through the normal login form, each comparison run tests one guess. Through Vulnerable Mode, however, an injection can call the function on many generated candidates **inside a single SQL statement**. For example, this 123-character UNION input fits the 200-character limit:

  ```
  none' UNION SELECT g, 'hit', 'x', 0 FROM generate_series(1,999999) g WHERE lab.demo_password_matches(2, g::text) AND 'a'='a
  ```

  - **The rate limit doesn't help.** The `throttle:demonstrations` limit (30 runs per minute per user) counts HTTP requests, not guesses, so it does not limit how many guesses one statement makes.
  - **The 5-second statement timeout is the only per-statement bound.**
  - **Measured speed** (local PostgreSQL 18, lab account): about **80,000 guesses per second**. That is roughly **400,000 guesses per statement** and up to about **12 million per minute per user** at the rate limit.
  - **Mitigations:**
    - Only `demo.analyst` has a known password, and it is published.
    - Every other fake password is a fresh random 20-character string, so it cannot be found by brute force, and the old `<Role>-Lab-2026` pattern no longer exists.
    - A correct guess grants nothing: no session, no application access, and no data beyond the account rows the lab account can already read.
    - The digests themselves are never readable.
  - **Remaining costs:** an attacker can load the database CPU for up to 5 seconds per run, and students can observe the oracle. It is documented here as an intentional teaching aspect.
- **Unsalted SHA-256 is for the fake lab credentials only.** It is fast and unsalted, which is exactly what makes the oracle above efficient. It is **not suitable for real password storage**, and SQLiGuard does not use it for real accounts.
  - **Application accounts** (`public.users`) are hashed by Laravel's `hashed` cast with **bcrypt**: the default driver, cost `BCRYPT_ROUNDS=12`. Bcrypt is salted and deliberately slow. Laravel can switch to **Argon2** through `HASH_DRIVER`.
  - Students should learn bcrypt or Argon2 from this project, not the lab digests.

### 4.5 Security hardening follow-ups

| Follow-up | Why | What it needs |
| --- | --- | --- |
| Dedicated, login-less owner role for `lab.demo_password_matches()`, for example `sqliguard_lab_auth`, with SELECT only on `lab.demo_account_credentials` | The function currently runs with `sqliguard_app`'s privileges, which include ownership of every application table. The fixed body cannot reach them, but a narrower owner would contain any future mistake in the function | A superuser change to `database/provisioning/lab-hardening.sql` (create the role, grant it SELECT on the credentials table and CREATE on `lab` or `ALTER FUNCTION … OWNER TO` by a superuser), and a migration strategy for the function and grants that works with a role the application account cannot create |
| Optionally lower the vulnerable-run timeout (`SET LOCAL statement_timeout = '2s'`) | Cuts oracle throughput and database load by about 60% | Measured: every demonstration sample and test payload completes in under 0.25 s, so no example would break. Assertions that expect `5s` inside the vulnerable transaction, and the documentation, would need updating. The role-level 5s setting can stay |

### 4.6 Render PostgreSQL provisioning (`database/provisioning/render-provisioning.sql`)

Render's managed PostgreSQL gives no superuser access, so `lab-hardening.sql` (section 4.3) cannot run there. `render-provisioning.sql` is its counterpart for that environment. It produces the permission matrix of section 4.1, keeps application tables in `public` and demonstration tables in `lab`, and contains no passwords or other credentials. The local single-host setup (sections 3 and 4.3) is unchanged. On Render `APP_ENV` is `production`, so Vulnerable Mode is refused, but Secure Mode still uses the `lab` connection and its restricted account.

**Assumed environment.** Database `sqliguarddb` on PostgreSQL 16 or later. The script runs as `sqliguarddb_user`, Render's master account, which owns the database and schema `public` and has CREATEDB and CREATEROLE but is not a superuser. PostgreSQL 16 is the minimum because the script relies on its CREATEROLE rules: the creator of a role automatically holds ADMIN OPTION on it, which lets a non-superuser set the lab account's `statement_timeout` and both passwords. The preflight step refuses any other database, an older server, or an account that does not own the database or lacks CREATEROLE.

**Render's default privileges.** Render's database has four global default-privilege entries for its platform role `postgres`, covering tables, sequences, functions and types. They give that role's future objects to `sqliguarddb_user`, and the function and type entries keep PostgreSQL's built-in EXECUTE and USAGE for PUBLIC. Default privileges apply only to objects created by the role they belong to. They therefore never change objects created by `sqliguard_app`, and they grant nothing to `sqliguard_app` or `sqliguard_lab`. The script leaves them unchanged: `sqliguarddb_user` cannot alter another role's default privileges, and they are not SQLiGuard's to change. Check 21 therefore rejects only default privileges that belong to, or grant to, a SQLiGuard role. An object that `postgres` created in `lab` would still fail check 28, and also check 22 or 26 if it were exposed.

| Step | What it does | Why |
| --- | --- | --- |
| 0. Preflight | Checks the database name, PostgreSQL 16+, that the executing account owns the database, has CREATEROLE and is not an application role, and that an existing `lab` schema is owned by `sqliguard_app` | Fails before any change. A `lab` schema with another owner is rejected; its ownership is never changed automatically |
| 1. Roles | Creates `sqliguard_app` and `sqliguard_lab` if missing: LOGIN, no elevated attributes, no memberships, no password. Grants the executing account SET (not INHERIT) on `sqliguard_app` | Neither role can log in until step 7. SET lets the script act as `sqliguard_app` in steps 4 and 5 |
| 2. Database | `GRANT CONNECT` to both roles; `REVOKE TEMPORARY` from PUBLIC and both roles; `REVOKE CREATE` from both roles | Section 4.1. CONNECT is granted explicitly instead of relying on PostgreSQL's default grant to PUBLIC |
| 3. Timeout | `ALTER ROLE sqliguard_lab SET statement_timeout = '5s'` | As in section 4.3 |
| 4. `lab` schema | If missing, created while operating as `sqliguard_app` (`SET LOCAL ROLE`), so it is owned by `sqliguard_app` from the start. The CREATE privilege on the database that this needs is granted and revoked inside the same transaction | `sqliguard_app` never keeps the right to create schemas, and no other session can see the temporary grant |
| 5. `lab` privileges | As `sqliguard_app`: `REVOKE ALL` from PUBLIC and the lab account, then `GRANT USAGE` to the lab account | USAGE only, never CREATE. No default privileges |
| Postconditions | Aborts before COMMIT unless `lab` is owned by `sqliguard_app` and `sqliguard_app` holds no CREATE on the database | A mistake in steps 1–5 never commits |
| 6. `public` | `REVOKE ALL` from PUBLIC and the lab account; `GRANT USAGE, CREATE` to `sqliguard_app` | Keeps the lab account out of the application schema |
| 7. Passwords | psql `\password` for each role: hidden input, entered twice | psql computes the SCRAM verifier and sends only that, so the plain text never reaches the server, its logs or psql's history |

Steps 0–6 run in one transaction. The script is idempotent: a second run changes nothing. Use `-v skip_passwords=1` to re-run it without resetting the passwords.

**Execution order.** Each step runs only after the previous one has succeeded.

1. **Provision.** Run the script once, interactively, as `sqliguarddb_user` over SSL. psql asks for the master password, then for the two new passwords:

   ```sh
   psql "host=<Render external hostname> port=5432 dbname=sqliguarddb user=sqliguarddb_user sslmode=require" \
        -f database/provisioning/render-provisioning.sql
   ```

   It ends with `PROVISIONING CHECKS PASSED; 8 PENDING UNTIL php artisan migrate`.
2. **Migrate as `sqliguard_app`.** With the web service's environment below: `php artisan migrate --force`.
3. **Seed as `sqliguard_app`.** `php artisan db:seed --class=LabDemoSeeder --force`. `LabDemoDataResetter` writes through `pgsql` and refuses `lab` (section 4.2). `--force` is needed because `APP_ENV` is `production`.
4. **Final verification.**

   ```sh
   psql "host=<Render external hostname> port=5432 dbname=sqliguarddb user=sqliguarddb_user sslmode=require" \
        -v verify_only=1 -v expect_migrated=1 -f database/provisioning/render-provisioning.sql
   ```

   It must end with `ALL 34 CHECKS PASSED`. Otherwise the summary row reports `VERIFICATION FAILED` with the counts, and psql exits with a nonzero status after an error that names every failed check.

The first administrator is then created with `php artisan sqliguard:create-admin` (section 5.5).

**Application connection settings.** Set as Render environment variables of the web service. The passwords are the ones entered in step 1 and are stored only there, never in the repository or the Docker image.

| Variable | Value |
| --- | --- |
| `DB_CONNECTION` | `pgsql` |
| `DB_HOST`, `DB_PORT` | Render internal hostname and port |
| `DB_DATABASE` | `sqliguarddb` |
| `DB_USERNAME`, `DB_PASSWORD` | `sqliguard_app` and its password |
| `LAB_DB_HOST`, `LAB_DB_PORT` | Render internal hostname and port |
| `LAB_DB_DATABASE` | `sqliguarddb`. Required: `config/database.php` defaults it to `sqliguardDB` |
| `LAB_DB_USERNAME`, `LAB_DB_PASSWORD` | `sqliguard_lab` and its password |

**The Render master credential is never used by the application.** `sqliguarddb_user` owns the database and schema `public` and holds ADMIN OPTION on both roles. If Laravel connected with it, application and demonstration access would no longer be separated by account, and migrations would create tables owned by the wrong role (verification check 28 detects this). A person uses it only to run this script. It must not appear in `DB_*` or `LAB_DB_*`. Render's connection strings contain the master account, and a `DB_URL` or `LAB_DB_URL` value overrides the separate settings, so neither URL variable is set.

**SSL.** Every connection from outside Render's private network, such as psql from a developer machine in steps 1 and 4, must use SSL (`sslmode=require` at least). The application connects over Render's internal network: use the internal hostname for both connections. The `lab` connection's `sslmode` is fixed at `prefer` in `config/database.php` (only `pgsql` reads `DB_SSLMODE`), so it cannot be raised to `require` without a code change.

**Verification.** The script ends with 34 read-only checks, run on catalogs and `has_*_privilege()` inside a `READ ONLY` transaction that is rolled back. Checks 1–26 cover the provisioning. Checks 27–34 cover objects that the migrations create and report `PENDING` until then; with `-v expect_migrated=1`, `PENDING` counts as a failure. Objects are found through the catalogs rather than by name, because a name lookup inside `lab` needs USAGE on it, which `sqliguarddb_user` does not have. `-v verify_only=1` runs the checks alone, without any change, for example to inspect a database before provisioning it.

The output lists every check as `PASS`, `FAIL` or `PENDING`, followed by a `SUMMARY` row:

| Summary row | Meaning | psql exit status |
| --- | --- | --- |
| `PROVISIONING CHECKS PASSED; 8 PENDING UNTIL php artisan migrate` | Provisioned, not yet migrated | 0 |
| `ALL 34 CHECKS PASSED` | Provisioned and migrated | 0 |
| `VERIFICATION FAILED: <n> PASS, <n> FAIL, <n> PENDING` | At least one check failed, or one is pending with `expect_migrated` | Nonzero |

On failure, the full table is printed first. A separate statement then raises the error `VERIFICATION FAILED: …`, which names every failed check (and, with `expect_migrated`, every pending one). Because of `ON_ERROR_STOP`, psql stops with a nonzero exit status. The query hands the problem list to that statement through a transaction-local setting (`set_config(…, true)`), which is not a write. Section 4.3 differs here: its failed run prints only the error.

**Failures before provisioning are expected.** On a database without the two roles and the `lab` schema, as Render's is before step 1, checks 2, 3 and 8–20 fail and checks 27–34 are pending: 11 PASS, 15 FAIL, 8 PENDING, with a nonzero exit status. Of the 11 passes, checks 4–7 and 21–26, except 22, hold only because the roles and the schema do not exist yet; they become meaningful after provisioning. Checks 1 and 22 are meaningful already. Any other failure before provisioning, such as check 1 or 22, is a real discrepancy and must be explained before step 1.

**Local test (2026-12-09).** Provisioning has not yet been run against Render. Tested in disposable Docker containers on PostgreSQL 16.16 and 18.7, with a non-superuser owner that reproduces the arrangement above. Both versions gave identical results:

- verification before provisioning reported 11 PASS, 15 FAIL (checks 2, 3 and 8–20) and 8 PENDING, then exited with status 3 without changing the catalogs
- a `lab` schema with the wrong owner was rejected, and nothing was created
- three provisioning runs left identical catalog state
- before migrations, 26 checks passed and 8 were pending
- all ten migrations and `LabDemoSeeder` succeeded as `sqliguard_app`
- the final verification reported `ALL 34 CHECKS PASSED`
- a deliberate `SELECT` grant on `lab.demo_account_credentials` made checks 25, 29 and 31 fail, with the full table printed and exit status 3
- with Render's four default-privilege entries for `postgres` reproduced, the final verification reported `ALL 34 CHECKS PASSED`, every object created by `sqliguard_app` had the same owner and ACL as on a database without them, and the entries were left unchanged. Default privileges belonging to or granted to a SQLiGuard role, and a function created by `postgres` in `lab`, were each reported as failures. The full test suite also passed against such a database, because `LabDemoPrivilegesTest` applies the same default-privilege rule as check 21
- the lab account was refused `public`, the fake credentials, TEMP, CREATE and INSERT
- the `lab-database` test group (194 tests) passed against the provisioned database

**Limitations.**

- Tested against a reproduction, not Render itself. Run `-v verify_only=1` first to see the actual state.
- `\password` needs an interactive terminal. The passwords cannot be piped in or set in CI.
- `sqliguarddb_user` keeps full control: it owns the database and `public` and holds ADMIN OPTION on both roles and SET on `sqliguard_app`. This is inherent to Render's master account.
- PUBLIC keeps CONNECT on the database, as with `lab-hardening.sql`. Other roles could connect but have no access to `public` or `lab`.
- `pg_hba.conf` is not available, so access cannot be limited per role. Render's network rules (internal network, external IP allow-list) apply to every role.
- PostgreSQL 15 and older are refused: their CREATEROLE rules differ.

## 5. Roles and Feature Boundaries

Implemented capabilities:

| Capability | Administrator (Instructor) | Student/Tester |
| --- | :---: | :---: |
| Log in | ✓ | ✓ |
| Run SQL injection demonstrations with own or predefined sample inputs | ✓ | ✓ |
| View comparison results side by side: generated SQL, bound parameters, results, explanations and payload classification | ✓ | ✓ |
| Manage application accounts: create, edit, set a new password, activate, deactivate (no delete) | ✓ | |
| View personal comparison history (`/history`, own records only) | ✓ | ✓ |
| View all users' comparison history (`/admin/history`) | ✓ | |
| Enable or disable Vulnerable Mode in Lab Controls (`/admin/lab-controls`). It can never enable it outside the `local` environment (section 11) | ✓ | |
| Reset the fictitious lab demonstration data in Lab Controls, with a typed confirmation (section 11.7) | ✓ | |
| View comparison analytics for own records on the Student/Tester dashboard (section 12) | | ✓ |
| View system-wide comparison analytics (aggregate counts only, no per-user summaries) on the administrator dashboard (section 12) | ✓ | |

Planned or out of scope (**not implemented**):

| Capability | Status |
| --- | --- |
| Per-user dashboard summaries, duration statistics, rule-ID frequency | Not implemented (section 12.6) |
| Exporting, deleting, purging or retention management of comparison history | Not implemented (section 10) |

- The main demonstration interface always runs the **same input** through both modes and shows the results **side by side**. A single mode toggle must not replace this comparison.
- The administrator Vulnerable Mode setting can only turn the vulnerable side off. It can never make Vulnerable Mode available outside the `local` environment, and Secure Mode never depends on it (section 11).
- Demonstrations (`/demonstrations`) and personal history (`/history`) are shared by both roles through `role:administrator,student`. The role landing pages stay separate.
- Administrative operations are protected by authorization checks (policies or gates), not by hiding links.
- Anything not in the implemented table is out of scope unless approved.

### 5.1 Role identifiers and account fields

Roles are defined once in `App\Enums\Role` and stored in `public.users.role`:

| Enum case | Stored value | Label | Landing page |
| --- | --- | --- | --- |
| `Role::Administrator` | `administrator` | Administrator | `/admin/dashboard` (`admin.dashboard`) |
| `Role::Student` | `student` | Student/Tester | `/student/dashboard` (`student.dashboard`) |

Columns added by migration `2026_11_05_132824_add_role_and_is_active_to_users_table` (the original users migration is untouched):

| Column | Type | Default | Notes |
| --- | --- | --- | --- |
| `role` | `varchar` with `CHECK (role IN ('administrator','student'))` | `student` | Least-privileged default. The database rejects any other value |
| `is_active` | `boolean` | `true` | Inactive accounts cannot log in |
| index `(role, is_active)` | | | Supports the active-administrator check |

`role` and `is_active` are not mass assignable on `User`. Only the account-management actions and the create-admin command set them. `password` uses the `hashed` cast, which hashes through Laravel's `Hash` facade (bcrypt, `BCRYPT_ROUNDS`). Password and remember token are `#[Hidden]` from serialization and never rendered in views.

### 5.2 Authentication flow

Laravel's built-in session guard (`web`) with the Eloquent `users` provider. No starter kit is installed: the available kits are built on Tailwind, Livewire or Inertia, which the approved stack excludes.

1. `GET /login` (`guest` middleware) shows the Bootstrap login form with `@csrf`. Logged-in users are redirected to `/dashboard`.
2. `POST /login` → `LoginRequest`:
   - validates `email` and `password`, and lowercases the email
   - checks the rate limiter: 5 failed attempts per email + IP, then a 60-second lockout and a `Lockout` event
   - calls `Auth::attempt()` with `is_active = true` as an extra credential, so inactive accounts get the same generic "These credentials do not match our records." as a wrong password, and the response reveals neither whether an account exists nor its status
   - Laravel's 200 ms timebox around `attempt()` evens out response times
3. On success the session ID is regenerated and the user is redirected to the "intended" URL or `/dashboard`.
   - The intended URL is only ever set by Laravel's `auth` middleware, from a GET request to this application.
   - No `redirect`/`next` parameter is read, so there is no open redirect.
4. `/dashboard` redirects to the role's landing page (`Role::homeRoute()`).
5. `POST /logout` logs out, invalidates the session, regenerates the CSRF token, and redirects to `/login`. Logout is POST-only.

Every authenticated route also runs:

- `auth.session` (Laravel `AuthenticateSession`): when an administrator sets a new password for an account, that account's other sessions are logged out on their next request.
- `EnsureAccountIsActive` (appended to the `web` group): when an administrator deactivates an account, its open sessions are ended on their next request.

There is **no public registration and no password-reset route** (`/register` and `/password/reset` return 404). Administrators set new passwords from the edit form.

Sessions, cache (including the login rate limiter) and queue use the `database` drivers on the `pgsql` connection (`SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` in `.env`). No new environment variables are required.

### 5.3 Authorization

| Layer | What it checks | Where |
| --- | --- | --- |
| `auth` | Logged in, otherwise redirect to `/login` | All routes except `/`, `/login`, `/up` |
| `role:administrator` / `role:student` / `role:administrator,student` | The user's role, otherwise 403 | Route groups `admin.*` and `student.*`; `demonstrations.*` and `history.*` for both roles (`EnsureUserHasRole`) |
| `UserPolicy` | `viewAny`, `create`, `update` allowed only for administrators | Every `Admin\UserController` action, through `Gate::authorize()` or the Form Request's `authorize()` |
| `LabControlSettingPolicy` | `view`, `update` and `resetLabData` allowed only for administrators | Every `Admin\LabControlsController` action and `Admin\LabDataResetController`, through `Gate::authorize()` or the Form Request's `authorize()` (sections 11.5 and 11.7) |
| `ComparisonRecordPolicy` | `viewAny` both roles; `viewAll` administrators; `view` administrators or the record's owner, otherwise **404** (`Response::denyAsNotFound()`); `update` and `delete` always denied | `HistoryController` and `Admin\HistoryController`, through `Gate::authorize()` (section 10.5); `StudentDashboardController` (`viewAny`) and `Admin\DashboardController` (`viewAll`) for the dashboard figures (section 12) |
| Controller integrity checks | No self role change, no self deactivation, at least one active administrator | Inside a database transaction (section 5.4) |

Role checks are centralized in `User::hasRole()` / `User::isAdministrator()`, which the middleware, policy and views all use. Hidden navigation links are a convenience only. Every route is checked server-side. Unauthorized requests get the Bootstrap 403 page (`resources/views/errors/403.blade.php`).

### 5.4 Account management (administrators only)

| Route | Action |
| --- | --- |
| `GET /admin/users` | Paginated account list (name, email, role, status) |
| `GET /admin/users/create`, `POST /admin/users` | Create an account: name, email, role, password + confirmation. Created active |
| `GET /admin/users/{user}/edit`, `PUT/PATCH /admin/users/{user}` | Edit name, email, role (not for one's own account) and optionally set a new password |
| `PATCH /admin/users/{user}/activate` | Allow the account to log in |
| `PATCH /admin/users/{user}/deactivate` | Block the account. There is no delete, so comparison history stays attributable. The database also refuses to delete an account that has history (`comparison_records.user_id` is `ON DELETE RESTRICT`) |

Integrity rules:

- **Email:** unique and stored lowercase, so uniqueness is case-insensitive. The `users_email_unique` index is the final guard.
- **Password policy** (`Password::defaults()` in `AppServiceProvider`): 12–72 characters with upper- and lowercase letters, a number and a symbol. The 72-character cap avoids bcrypt silently ignoring longer input. There is no breach-list check, because it calls an external API and the lab may be offline.
- **No self role change:** the role field is not rendered on one's own edit form, and the controller rejects a submitted change.
- **No self deactivation:** rejected even when other administrators exist, so an administrator cannot lock themselves out.
- **At least one active administrator must remain.** Demoting or deactivating the last active administrator is refused. The check locks every active-administrator row with `SELECT … FOR UPDATE` in a fixed order inside the same transaction as the change, so two administrators cannot remove each other concurrently.

### 5.5 Creating the first administrator

Accounts cannot self-register, so the first administrator is created from the command line on the lab machine:

```sh
php artisan sqliguard:create-admin
```

The command:

- prompts for the name, the email, and the password twice. Password input is hidden.
- validates the password against the same policy as the web forms
- refuses an email that already has an account
- asks for confirmation if an active administrator already exists
- stores only the password hash
- prints only the created email, never the password, and logs nothing
- refuses to run with `--no-interaction`

No default or seeded administrator exists, and `DatabaseSeeder` creates no accounts. Create further accounts from **Accounts** in the application.

## 6. Security Rules

| Rule | How it is applied |
| --- | --- |
| Vulnerable Mode restricted to local development | `App\Demonstrations\VulnerableMode::isAvailable()`: `APP_ENV=local` **and** the administrator setting `vulnerable_mode_enabled = true`. The environment is checked first; the setting is never read outside `local` and can only make the rule stricter. A missing or unreadable setting refuses (fails closed). Enforced server-side in both `DemonstrationRunner` and `VulnerableQueryExecutor`, with one resolution per request (section 11) |
| Visible warning when Vulnerable Mode is available | `<x-lab-warning />` in the base layout uses the same `VulnerableMode::isAvailable()` check, so it disappears when an administrator disables Vulnerable Mode |
| No real credentials or user information in demos | Demo tables contain only fictitious data. The lab account cannot reach the `public` schema |
| Fake demonstration datasets | Seeded through `pgsql` into the `lab` schema |
| Laravel authentication, hashed passwords | Built-in session guard. `hashed` cast on `User::password`. Password hashes are hidden and never rendered (section 5) |
| No public registration | No registration or password-reset routes. First administrator via `sqliguard:create-admin` |
| Login abuse | 5 failed attempts per email + IP, then a 60 s lockout. Generic failure message. Session regenerated on login, invalidated on logout |
| Inactive accounts | Refused at login. Open sessions are ended by `EnsureAccountIsActive` |
| CSRF | `@csrf` on every form. State changes use POST/PUT/PATCH only |
| Form Request validation | Every application input goes through a Form Request |
| Secure Mode uses Query Builder or parameterized queries | Query Builder with bound parameters on the managed `lab` connection |
| Raw PDO only for intentionally vulnerable demos | Only `App\Demonstrations\VulnerableQueryExecutor`, on an isolated throw-away `lab` connection (section 9.3) |
| Escape user-generated content | Blade `{{ }}` everywhere. `{!! !!}` is never used for input, queries or results |
| No credentials, stack traces or server errors exposed | `DemonstrationRunner` catches every database exception and maps its SQLSTATE to a `DemonstrationErrorCategory`, which supplies a fixed educational message. The raw message, which includes SQL, host, port and database, is never shown or stored. Only unexpected errors are logged, with SQLSTATE, demonstration and mode, never the input. See also 6.1 |
| Authorization on administrative operations | `role:administrator` route middleware plus `UserPolicy` on every account-management action, and `ComparisonRecordPolicy` (`viewAll`) on the all-users history |
| Separate application and lab connections | `pgsql` vs `lab`, with different accounts and schemas. History is written only through `pgsql` |
| Comparison history is metadata only | No input, SQL, parameters, rows, summaries, raw errors, IP addresses or user agents are stored (section 10.3) |
| Classification is not a security control | The payload label never changes, blocks or authorizes execution (section 9.5). Protection comes from parameterized queries |
| No weakening of database permissions | Permission changes are documented here and approved first |

### 6.1 `APP_DEBUG` and live demonstrations

`APP_DEBUG=true` stays enabled for normal local development. With debug on, any uncaught exception renders Laravel's detailed error page: stack trace, file paths, and SQL with connection details.

**Before every live demonstration, set `APP_DEBUG=false` in `.env` and run `php artisan config:clear`.** Restore it afterwards. `APP_ENV` stays `local`, so Vulnerable Mode remains available while errors render as a generic error page.

## 7. Testing

- `phpunit.xml` points the default connection at in-memory SQLite, so tests never modify `sqliguardDB`. `tests/TestCase.php` refuses to boot if the default connection is anything else, for example when a cached configuration (`php artisan config:cache`) overrides `phpunit.xml`. Run `php artisan config:clear` if that happens. Tests use `LazilyRefreshDatabase`.
- Authentication and account management (Phase 2):

  | Test | Covers |
  | --- | --- |
  | `tests/Feature/Http/Controllers/Auth/LoginControllerTest.php` | Login form, valid/invalid/inactive login, case-insensitive email, session regeneration, rate limiting, guest-only login page, intended redirect, ignored external redirect, logout session invalidation and CSRF rotation, POST-only logout |
  | `tests/Feature/Http/Middleware/EnsureUserHasRoleTest.php` | Administrator/Student/guest access to every protected page |
  | `tests/Feature/Http/Middleware/EnsureAccountIsActiveTest.php` | Deactivated account's open session is ended |
  | `tests/Feature/Http/Controllers/DashboardControllerTest.php` | Role-specific landing redirect |
  | `tests/Feature/Http/Controllers/Admin/UserControllerTest.php` | Create/edit/activate/deactivate, role assignment, hashing, no hash in views, output escaping, duplicate email, password policy, self-protection and last-administrator rules, Student and guest refusal |
  | `tests/Feature/Policies/UserPolicyTest.php` | Full `UserPolicy` ability matrix per role |
  | `tests/Feature/Console/Commands/CreateAdministratorTest.php` | Create-admin command: success, hashing, duplicates, weak or mismatched passwords, confirmation, non-interactive refusal, password never echoed |

  Run one area with, for example, `php artisan test --compact tests/Feature/Http/Controllers/Admin`.
- `tests/Feature/LabConnectionBoundaryTest.php` (group `lab-database`) connects only through `lab` and checks the matrix in section 4.1:
  - no privileges on application tables
  - no TEMP, and no CREATE in either schema
  - USAGE on `lab` only
  - `lab` schema owned by `sqliguard_app`
  - 5s statement timeout
  - no elevated attributes

  It needs the local PostgreSQL server. Exclude it with `php artisan test --exclude-group lab-database` when PostgreSQL is unavailable.
- `tests/Feature/HomePageTest.php` checks the base layout and that the lab warning appears only in the `local` environment.
- SQL injection demonstrations (Phase 3). Tests marked † are in group `lab-database`. They execute real queries against the seeded `lab` schema through the restricted `lab` account only, and they need `php artisan migrate` and `php artisan db:seed --class=LabDemoSeeder`.

  | Test | Covers |
  | --- | --- |
  | `tests/Unit/Demonstrations/VulnerableQueryTest.php` | Verbatim insertion, input segments, no re-substitution, wrapper layout |
  | `tests/Feature/Http/Controllers/DemonstrationControllerTest.php` | Guest refusal, both roles allowed, 404 for unknown demonstrations, samples, validation, rate limit, student still blocked from accounts, plus † full HTTP comparison, escaping, local-only restriction |
  | † `tests/Feature/Demonstrations/DemonstrationRunnerTest.php` | All three demonstrations: baseline, attack, secure bindings and structure, no fake passwords or digests in results, no application rows, local-only restriction, safe error messages |
  | † `tests/Feature/Demonstrations/VulnerableQueryExecutorTest.php` | Server-side prepare rejects two complete statements, stacked DROP fails, new connection per execution and never shared with Secure Mode, injected session settings do not persist, row cap, value truncation, refusal outside `local` |
  | † `tests/Feature/Database/LabDemoPrivilegesTest.php` | Connection accounts, SELECT on exactly the granted tables, no writes, no access to credentials, app owns everything, no default privileges belonging to or granted to the SQLiGuard roles, no CREATE. For the function: exact signature, `boolean` return type, owner, SECURITY DEFINER, STABLE, STRICT and pinned `search_path`; native PHP Boolean result without casting; exact EXECUTE grants (no PUBLIC, no grant option); the lab account can execute only this function; no other functions in `lab`; non-sample fake accounts reject guessable passwords |
  | `tests/Unit/Database/Seeders/LabDemoSeederTest.php` | Random fake passwords: 20 characters, contain a letter, a number and a symbol, are never repeated, and are never printed. The published sample is unchanged |
- Validation, classification and history (Phase 4). † marks tests in group `lab-database`. History tests write only to the in-memory SQLite test database; the PostgreSQL tests read the system catalogs through the `lab` connection and never insert into `sqliguardDB`.

  | Test | Covers |
  | --- | --- |
  | `tests/Feature/Http/Requests/RunDemonstrationRequestTest.php` | Required fields, 200-character limit, invalid UTF-8, control characters in every field, printable Unicode accepted, surrounding spaces kept exactly, other demonstrations' fields ignored, the trimming exemption limited to demonstration submissions, no old input flashed, JSON 422, plus † the exact submitted value reaching both modes |
  | `tests/Feature/Http/Middleware/TrimStringsScopeTest.php` | Account-management input is still trimmed (the exemption applies only to demonstration submissions) |
  | `tests/Unit/Demonstrations/Classification/PayloadClassifierTest.php` | Every rule, the precedence, normalization (case, whitespace, block comments), documented misses and false positives, invalid UTF-8, fixed explanations that never contain input, input never modified, every Phase 3 sample's label |
  | `tests/Unit/Demonstrations/Classification/ClassificationTest.php` | Display rules come only from the allowlist and declared fields; attack-category detection |
  | `tests/Feature/Http/Controllers/DemonstrationClassificationTest.php` | Classification panel next to the comparison, disclaimer, mismatch notes, forged explanations never shown, escaping, plus † every attack sample and real comparisons |
  | `tests/Unit/Enums/DemonstrationErrorCategoryTest.php` | SQLSTATE → category mapping and the unchanged fixed messages |
  | † `tests/Feature/Demonstrations/DemonstrationRunnerTest.php` | (Phase 4 additions) error category of every real failure type, per-mode durations, independent timing (statement timeout) |
  | `tests/Feature/Models/ComparisonRecordTest.php` | History table columns, indexes and `ON DELETE RESTRICT` on SQLite, casts, rules stored as a JSON object, immutability, timestamp offset, factory states |
  | † `tests/Feature/Database/ComparisonRecordsSchemaTest.php` | Column types, foreign key, indexes and all 19 CHECK constraints on PostgreSQL, evaluated read-only against valid and invalid rows, factory states and chains, and the recorder's real output |
  | `tests/Unit/Demonstrations/ComparisonRecorderTest.php` | Field mapping, `results_differ` from `inputAlteredQuery()`, allowlist filtering of rule IDs, no sensitive values in the stored attributes |
  | `tests/Feature/Demonstrations/ComparisonRecorderPersistenceTest.php` | One record per call, ownership, nulls for failed and refused modes, failed insert returns null and logs approved metadata only |
  | `tests/Feature/Http/Controllers/DemonstrationHistoryRecordingTest.php` | Failure notice view, plus † one record per run, forged `user_id` ignored, each outcome, privacy markers absent from history and logs, failed insert still shows the comparison |
  | `tests/Feature/Policies/ComparisonRecordPolicyTest.php` | `viewAny`, `viewAll`, `view` (404 status), `update`/`delete` denied |
  | `tests/Feature/Http/Controllers/HistoryControllerTest.php` | Guest redirect, own-only lists, administrator list, 403/404, malformed IDs, no write methods, navigation, pagination and ordering, detail page for every outcome, malformed stored rules, escaping, no N+1 queries, time zone, plus † a real run viewed through every history page without input, SQL or rows |
  | `tests/Feature/Http/Requests/ComparisonHistoryRequestTest.php` | Every filter alone and combined, inclusive dates in the application time zone, literal `%`/`_`/`\` user search, invalid filters (422), prohibited `user` on `/history` |
- Dashboard and comparison analytics (P5-C, section 12). Both run only on the in-memory SQLite test database with a frozen clock in UTC.

  | Test | Covers |
  | --- | --- |
  | `tests/Feature/Demonstrations/ComparisonStatisticsTest.php` | Every metric definition (outcomes, mode statuses, failed, refused and truncated states, error categories, classification categories, the label-versus-outcome table, per-demonstration rows), the rate excluding not-compared records and its zero denominator, rounding, distinct users including inactive accounts, owned scope, calendar-day period starts (also in a non-UTC time zone), inclusive and exclusive boundaries, the all-time activity window, empty period versus no records, at most four aggregate queries with no hydrated record, chart data limited to fixed labels and counts, the fixed failure log message |
  | `tests/Feature/Http/Controllers/DashboardAnalyticsTest.php` | Student isolation, administrator system-wide totals and users, default periods, invalid periods and the prohibited `user` parameter (422), both empty states, the unavailable notice with no details, chart JSON privacy, decorative canvases with adjacent tables and neutral wording, Chart.js loaded only on dashboards with figures, totals matching the history for the same period, the query budget during a request, the period navigation, role access and no write routes |

## 8. Phase Log

| Phase | Status | Summary |
| --- | --- | --- |
| 1: Architecture and base setup | Complete | Bootstrap/Vite setup, base layout and warning, architecture docs, project rules, boundary tests, lab hardening and `lab` schema |
| 2: Authentication and role management | Complete | Session login/logout with rate limiting, `Role` enum and `role`/`is_active` columns, role middleware and `UserPolicy`, administrator account management, `sqliguard:create-admin`, role landing pages |
| 3: SQL injection demonstration engine | Complete | Tautology, UNION and comment demonstrations, side-by-side comparison, `lab` demo tables, seeder and narrow grants, isolated vulnerable executor, local-only enforcement |
| 4: Validation, classification and history | Complete (pending final review) | Hardened demonstration input validation, rule-based payload classifier and classification panel, error categories and per-mode durations, metadata-only comparison history (table, model, recorder), personal and administrator history pages, read-only verify mode for `lab-hardening.sql`. No dashboard |
| 5: Remaining core functionality | Complete | P5-A administrator Vulnerable Mode control accepted: `lab_control_settings`, per-request availability (`local` AND enabled, fail-closed), Lab Controls page; its migration has been applied to the development database. P5-B administrator lab data reset complete: shared `LabDemoDataResetter` (also used by the seeder), typed confirmation, rate limit (section 11.7). P5-C dashboard and comparison analytics accepted on 2026-12-01: `ComparisonStatistics` aggregate queries, 7-day / 30-day / all-time periods, own-records student figures and system-wide administrator figures, Chart.js charts with adjacent data tables, empty and unavailable states (section 12). No migration, schema or permission change |
| 6-0: UI/UX foundation | Complete | Application-owned design tokens, shared page header and status badge components, grouped Administration navigation, skip link and main landmark, visible focus, standalone 403/404/419/429/500 error pages (`docs/ui-foundation.md`) |
| 6-1: UI/UX modernization and official branding | Complete | Official SQLiGuard logo and pixel-exact shield mark (`public/images/branding/`), logo-based palette, brand components, split-screen login with show/hide password, redesigned home, dashboards, demonstration, history, administration and error pages. No change to authentication or database behaviour. Final review approved with minor follow-up on 2026-12-01: every approved requirement met; the follow-up (token use in the P5-C summary figures and the P5-C patterns in `docs/ui-foundation.md`) is done. Mid-word wrapping of long emails in All History is accepted as optional polish |

## 9. SQL Injection Demonstrations

### 9.1 Shared comparison workflow

Routes (`auth`, `auth.session`, `role:administrator,student`):

| Route | Purpose |
| --- | --- |
| `GET /demonstrations` | List the three demonstrations |
| `GET /demonstrations/{tautology\|union\|comment}` | Description, input form and predefined samples. `?sample=<key>` prefills a sample; unknown keys are ignored and unknown demonstrations return 404 |
| `POST /demonstrations/{demonstration}` | Run the comparison (`throttle:demonstrations`: 30 per minute per user) |

1. The user picks a demonstration, enters input or chooses a sample, and submits **once**.
2. `RunDemonstrationRequest` validates only that demonstration's own fields, with `bail`: required (the Tautology password is optional), a string, valid UTF-8 (checked first, because a `/u` pattern silently skips invalid UTF-8), no control characters (`\p{Cc}`, which includes tab, newline and carriage return), and at most 200 characters. Attack strings are allowed on purpose.
   - The input is never altered: the `TrimStrings` middleware skips exactly these submissions, so surrounding spaces reach both modes unchanged.
   - Rejected input is not flashed to the session (sessions are stored in the database), so the form is shown empty after an error. JSON requests get a normal 422.
3. `DemonstrationRunner` runs **Vulnerable Mode first, then Secure Mode**, with the identical input array, on separate connections. Each mode's result (`ModeResult`) records its status (executed, failed or refused), rows, truncation (Vulnerable Mode only), a `DemonstrationErrorCategory` when it failed, and its duration in microseconds (`hrtime()`, monotonic; `null` when Vulnerable Mode is refused).
4. `PayloadClassifier` then labels the same validated input (section 9.5). The label is computed after both modes have run and never influences them.
5. The page shows, in this order:
   - the comparison badge
   - the input used for both modes
   - the payload classification panel
   - the two mode panels side by side, Vulnerable on the left and Secure on the right, stacking on small screens. Each panel has the mode name, the SQL, the bound parameters, a status badge, a one-line result summary and the result rows.
   - an explanation of what happened in each mode, why they differ, and the security principle
6. The comparison badge comes from `Comparison::inputAlteredQuery()`:
   - "Input altered the vulnerable query" (`true`): Vulnerable Mode failed, or returned different rows from Secure Mode (compared order-insensitively)
   - "Same behavior in both modes" (`false`): both executed and returned the same rows
   - "Secure Mode only" (`null`, and `Comparison::secureOnly()`): the server refused Vulnerable Mode (section 11.1) and Secure Mode executed. An informational notice states that Secure Mode executed successfully and that Vulnerable Mode was safely skipped because of the server restriction. The Vulnerable Mode panel's status badge reads "Skipped (restricted)" and shows the fixed refusal reason
   - "Not compared" (`null`): any other case that cannot be compared, that is, Secure Mode did not execute

   "Secure Mode only" is a display label. `inputAlteredQuery()` still returns `null` for it, so history and the dashboard statistics keep recording and counting it as "Not compared" (sections 10 and 12).

   Secure Mode always treats the input as data, so it defines the intended behavior. The comparison is based on **returned rows**: an injection that changes the query's structure but returns the same rows (for example `x' AND 1=0 --` in the Comment demonstration) is reported as "Same behavior in both modes".
7. `ComparisonRecorder` saves one metadata-only history record for the completed comparison (section 10). If saving fails, the page still shows the full comparison with the fixed notice "Comparison completed, but its history could not be saved. The results are still available on this page."

The comparison itself (SQL, parameters and rows) is temporary response data and is never stored.

### 9.2 The three demonstrations

All queries are fixed, application-authored templates. User input can only fill the marked value positions, never a table, column, schema or statement. Every template ends with its own closing quote, so injected input must close or absorb it.

| Demonstration | Fixed vulnerable template (input in `{…}`) | Secure equivalent (Query Builder) | Attack sample → Vulnerable | Same input → Secure |
| --- | --- | --- | --- | --- |
| Tautology | `SELECT id, username, display_name, account_type FROM lab.demo_accounts WHERE lab.demo_password_matches(id, '{password}') AND username = '{username}' ORDER BY id` | `… where lab.demo_password_matches(id, ?) and "username" = ? order by "id" asc limit 50` | Username `' OR '1'='1` → all 4 fake accounts ("logged in" as the first). Password `x') OR ('1'='1` with `demo.analyst` → that account without its password | No matching account |
| UNION | `SELECT id, name, category, price FROM lab.demo_products WHERE is_published = true AND category = '{category}' ORDER BY id` | `… where "is_published" = ? and "category" = ? order by "id" asc limit 50` | `none' UNION SELECT id, codename, classification, budget FROM lab.demo_internal_projects WHERE 'a'='a` → the 3 fake internal projects. The same against `public.users` → permission denied | No products |
| Comment | `SELECT id, title, owner_team, visibility FROM lab.demo_documents WHERE owner_team = '{team}' AND visibility = 'public' ORDER BY id` | `… where "owner_team" = ? and "visibility" = ? order by "id" asc limit 50` | `team-alpha' --` → Team Alpha's 2 private documents plus the public one | No documents. The `visibility = ?` condition is still applied |

Normal samples, such as `demo.analyst` / `Analyst-Lab-2026`, `stationery` and `team-alpha`, return the same rows in both modes. `Analyst-Lab-2026` is the only known fake password. The other fake accounts have random passwords, so the injection is the only way to "log in" as them.

The tautology demonstration never touches `public.users`, never calls Laravel's `Auth`, and never creates or changes a session. A "successful" fake login is only a message on the page.

Results never include a password or digest. The credentials table is unreadable by the lab account, and the selected columns are fixed.

### 9.3 Vulnerable execution safety (`VulnerableQueryExecutor`)

| Requirement | How it is met |
| --- | --- |
| Local only, and not disabled by an administrator | Refused unless `VulnerableMode::isAvailable()` (`local` AND the Lab Controls setting enabled; section 11). Checked in the runner (which returns a "refused" panel with the fixed reason while Secure Mode still runs) and again in the executor (which throws). Both use the request's single resolved state, so they cannot disagree |
| Fresh connection per execution | `ConnectionFactory::make(config('database.connections.lab'))` creates a new connection that is never registered with the `DatabaseManager`, so nothing else can obtain or reuse it. It is disconnected in `finally` |
| Never reused for Secure Mode | Secure Mode uses the managed `DB::connection('lab')`. Tests compare PostgreSQL backend PIDs |
| Altered session settings cannot persist | Each execution runs inside `BEGIN` → `SET TRANSACTION READ ONLY` → `SET LOCAL statement_timeout = '5s'`, and is always rolled back. The connection is then discarded |
| One statement only | The SQL is run with `PDO::prepare()`/`execute()` with emulated prepares explicitly **off**, which uses a native PostgreSQL prepare. PostgreSQL refuses a prepare that contains more than one command. `PDO::exec()`, which would accept stacked statements (verified), is never given input. Preparing does **not** make the query safe: the input is already part of the SQL text |
| No arbitrary SQL endpoint | There is none. Only the three fixed templates exist, chosen by a route enum |
| Bounded output | The generated SQL runs inside a fixed wrapper: `SELECT left(col::text, 200) AS col, … FROM (\n<generated>\n) AS demo_result(cols) LIMIT 51`. The line breaks stop an injected `--` from commenting out the wrapper. The column list enforces the expected shape, at most 50 rows are shown, and long values are cut server-side |
| Least privilege | `sqliguard_lab`: SELECT on four fake tables, EXECUTE on one boolean function, nothing else (section 4) |
| Safe errors | SQLSTATE is mapped once, by `DemonstrationErrorCategory::fromSqlState()`, to a category with a fixed message: `syntax_error` (42601), `permission_denied` (42501), `statement_timeout` (57014), `read_only_violation` (25006), `invalid_object_reference` (other 42xxx), `invalid_value` (22xxx) and `unexpected` (anything else). Raw messages never leave the runner. The SQLSTATE itself is never shown or stored; only `unexpected` errors are logged, with SQLSTATE, demonstration and mode |

The page shows the generated SQL with the user's characters highlighted, and the full executed wrapper statement in a collapsible section. All output is escaped with Blade `{{ }}`. Secure Mode shows its SQL with `?` placeholders and lists the bound values separately. Values are never interpolated into the displayed statement.

### 9.4 Running the demonstrations locally

1. Make sure `APP_ENV=local` in `.env`. Vulnerable Mode is refused in any other environment.
2. Run `php artisan migrate`, then `php artisan db:seed --class=LabDemoSeeder`. The seeder can be re-run at any time to restore the fake data, or an administrator can use **Reset lab data** in Lab Controls (section 11.7). The migration also creates the Lab Controls setting, enabled. Without it, Vulnerable Mode is refused (section 11.2).
3. Run `npm run build`, then `php artisan serve --host=127.0.0.1`.
4. Log in as an Administrator or Student/Tester and open **Demonstrations**.

For a live class, set `APP_DEBUG=false` (section 6.1). Demonstration errors are always shown as safe messages, regardless of `APP_DEBUG`.

### 9.5 Payload classification (`PayloadClassifier`)

`App\Demonstrations\Classification\PayloadClassifier` is a deterministic, rule-based **educational heuristic**. After both modes have run, it labels the same validated input so that students can compare the label with what actually happened. The result (`Classification`) is shown in the "Payload classification" panel on the comparison page and saved with the comparison history (section 10).

> Classification is a heuristic teaching aid; Secure Mode is safe because of parameterization, not because of this label.

The panel itself always shows this disclaimer:

> "Payload classification is an educational, rule-based aid. It does not detect every SQL injection technique and is not a security boundary. Parameterized queries provide the primary protection against SQL injection."

**What it does not do.** The classifier never alters, sanitizes, blocks or authorizes the input, and never decides whether or how a query runs. Validation (section 9.1) and both modes run exactly the same way whatever the label is. It does not replace server-side input validation or parameterized queries, and it is not a security control.

**Rules.** Each field of the demonstration is checked separately, on private copies of the value: lowercased, with whitespace (including Unicode separators) collapsed, and with block comments both treated as a space and removed (so `UNION/**/SELECT` and `UN/**/ION` are recognized). The original input is never changed, and no part of it appears in the result.

| Rule ID | Kind | Matches |
| --- | --- | --- |
| `union.select` | Attack: UNION | `UNION SELECT` or `UNION ALL SELECT` |
| `tautology.equal_literals` | Attack: tautology | `OR` followed by two identical literals compared with `=`, such as `'1'='1`, `1=1`, `'a'='a`, including the form whose closing quote is supplied by the template |
| `tautology.boolean_true` | Attack: tautology | `OR TRUE` or `OR NOT FALSE` |
| `comment.line` | Attack: comment | `--` |
| `comment.block` | Attack: comment | `/*` |
| `signal.quote` | Supporting signal | An unescaped single quote (`''` pairs are ignored) |
| `signal.statement_separator` | Supporting signal | `;` followed by one of the keywords below or `with`, `set`, `begin`, `commit` |
| `signal.sql_keyword` | Supporting signal | A whole-word SQL keyword: `select`, `insert`, `update`, `delete`, `drop`, `truncate`, `alter`, `create`, `grant`, `revoke`, `copy`, `sleep`, `pg_sleep` |

Each rule ID has one fixed explanation in `PayloadClassifier::EXPLANATIONS`. Explanations never contain or depend on the input, and only allowlisted rule IDs and texts are ever displayed.

**Categories** (`App\Enums\PayloadCategory`):

| Category | Assigned when |
| --- | --- |
| `normal` | No rule matched |
| `unknown` | Only supporting signals matched (for example the quote in `O'Brien`), no attack rule |
| `union`, `tautology`, `comment` | At least one attack rule matched. With mixed attack signals, the primary category follows the precedence **UNION, then tautology, then comment**. Every matched rule ID is still listed, grouped by field |

The classifier version (`PayloadClassifier::VERSION`, currently 1) is shown with the label and stored with history, so stored labels can be told apart if the rules change.

**Limitations.**

1. It recognizes only the patterns covered by its predefined rules.
2. It can miss attack variants that do not match those rules. Documented misses: `OR 2>1`, `OR 'a' LIKE 'a'`, `||` concatenation, dollar quoting, `E''` string escapes, `CHR()` construction, and keyword splitting beyond the block-comment handling above.
3. It can label benign input as attack-like when the input happens to match a pattern. Documented false positives: `O'Brien` (`unknown`), `rock -- roll` (`comment`), and product names containing "union select" (`union`).
4. `unknown` means that only supporting signals matched, not an attack rule. It does not prove that the input is safe.
5. `normal` means that no rule matched. It is not a security guarantee.
6. The classifier does not establish whether the submitted input actually altered a query.
7. The comparison outcome (section 9.1, step 6) and the classifier label are different observations. When they disagree, the panel says so: a non-attack label next to an altered vulnerable query ("Pattern matching misses attacks; only parameterized queries prevent them"), or an attack-like label where both modes returned the same records ("This does not necessarily mean the classification was incorrect; the query may have changed without affecting the returned results").

## 10. Demonstration History

### 10.1 Overview

| Item | Implementation |
| --- | --- |
| Table | `public.comparison_records` (migration `2026_11_23_171319_create_comparison_records_table`, corrected by `2026_11_23_174307_fix_comparison_records_vulnerable_truncated_check`) |
| Model | `App\Models\ComparisonRecord`, owned by `User` (`User::comparisonRecords()`) |
| Granularity | **One record per completed comparison**, holding both modes' outcomes, not one record per mode |
| When | After both modes have run and the input has been classified (section 9.1, step 7), by `App\Demonstrations\ComparisonRecorder` |
| Connection | The application connection `pgsql`. The lab account has no privilege on the table or its sequence (section 4.1) |
| Immutability | Application-level: the model throws on update and delete, `ComparisonRecordPolicy` denies `update` and `delete`, and there are no write routes. There is no database trigger, so direct query-builder writes are not blocked |
| Owner | `user_id` → `users.id` with `ON DELETE RESTRICT`. `user_id` is not mass assignable; it is set through the owner's relationship |
| Retention | No purge, export or retention feature is implemented. Records stay until removed by a database administrator |

### 10.2 Stored information

| Stored information | Columns | Description |
| --- | --- | --- |
| Owner and timestamp | `user_id`, `created_at` (`timestamptz`) | Application user ID and comparison creation time. There is no `updated_at` |
| Demonstration | `demonstration_type` | `tautology`, `union` or `comment` |
| Classification | `classification_category`, `classification_rules` (`jsonb` object), `classifier_version` | Primary category, matched rule IDs grouped by the demonstration's declared field (for example `{"username": ["tautology.equal_literals", "signal.quote"]}`, `{}` when nothing matched), and the classifier version |
| Mode statuses | `vulnerable_status`, `secure_status` | `executed`, `failed` or `refused` (Vulnerable Mode); `executed` or `failed` (Secure Mode) |
| Row counts | `vulnerable_row_count`, `secure_row_count` | Number of returned rows (0–50) when the mode executed, otherwise `NULL` |
| Truncation | `vulnerable_truncated` | Vulnerable Mode returned more than 50 rows and only the first 50 were kept. There is **no** Secure Mode truncation field |
| Errors | `vulnerable_error_category`, `secure_error_category` | Mapped `DemonstrationErrorCategory` value when the mode failed, otherwise `NULL`. Never the SQLSTATE or the exception message |
| Durations | `vulnerable_duration_us`, `secure_duration_us` | Execution attempt time in microseconds. `NULL` only for a refused Vulnerable Mode |
| Comparison outcome | `results_differ` (nullable boolean) | The value of `Comparison::inputAlteredQuery()`, copied unchanged |

**`results_differ`.** The column is `results_differ`, not `input_altered_query`. It holds exactly what `Comparison::inputAlteredQuery()` returned: `true` when Vulnerable Mode failed or returned different rows from Secure Mode, `false` when both executed and returned the same rows, and `NULL` when Vulnerable Mode was refused, or executed while Secure Mode failed. It compares **returned records**; it does not independently establish that the SQL structure changed (section 9.1, step 6).

**Durations.** Vulnerable Mode's duration covers the whole attempt inside the executor: opening a new database connection, setting up its read-only transaction and timeout, and running the query. Secure Mode's covers resolving the managed `lab` connection (which connects on first use) and running the query. Durations are informational only and are **not** a performance benchmark of parameterized versus vulnerable queries.

**Database constraints.** On PostgreSQL, 19 named `CHECK` constraints keep every record consistent: allowed values for type, category, statuses and error categories; `classification_rules` must be a JSON object; version ≥ 1; row counts 0–50 and durations ≥ 0; row count only when executed; error category only when failed; Vulnerable duration `NULL` only when refused; truncation only with exactly 50 rows (corrected to `IS NOT DISTINCT FROM 50` by the second migration); and `results_differ` consistent with the statuses, exactly as `inputAlteredQuery()` defines it. Constraints are not created on the SQLite test database; `tests/Feature/Database/ComparisonRecordsSchemaTest.php` evaluates them read-only on PostgreSQL. Indexes: `(user_id, created_at, id)` and `(created_at, id)`.

### 10.3 Privacy and data minimization

History records contain **structured comparison metadata only**. They never store:

- submitted usernames, passwords, categories, teams or payloads
- the raw submitted input or its length
- generated or executed SQL
- query bindings or parameters
- returned database rows or result summaries
- raw exception messages, SQLSTATE values or stack traces
- IP addresses or user-agent strings

Classification rule IDs are filtered against the `PayloadClassifier::EXPLANATIONS` allowlist and the demonstration's declared fields **when saved** (by the recorder) and **again when displayed** (by `ComparisonRecord::storedClassification()`). Explanation text is never stored; it is always read from the allowlist.

**Failed insert.** If the history insert fails, the recorder returns `null` and the completed comparison is still displayed, with the fixed notice "Comparison completed, but its history could not be saved. The results are still available on this page." A warning is logged with the fixed message "Comparison history could not be saved." and only the demonstration type, the user ID and the SQLSTATE of the failed insert. The exception, the SQL, its bindings and the input are never logged.

### 10.4 Recording (`ComparisonRecorder`)

- Called by `DemonstrationController::run()` with the authenticated user, after the comparison and the classification are complete. It never changes either.
- Creates the record through `$user->comparisonRecords()->create(…)`, so the owner never comes from request data.
- Row counts exist only for executed modes, and Vulnerable truncation only for an executed Vulnerable Mode; unavailable values stay `NULL` and are never stored as 0 or `false`.
- Catches database exceptions (`PDOException`, including `QueryException`) and returns `null` (section 10.3). No partial record is created: the insert is a single statement.
- Every completed comparison creates exactly one record. Recording happens only through the demonstration run (`POST /demonstrations/{demonstration}`); there is no other way to create a record.

### 10.5 Routes and authorization

All history routes are `GET` routes in the `auth` + `auth.session` group, so guests are redirected to the login page and the inactive-account middleware (`EnsureAccountIsActive`) still applies.

| Route | Name | Middleware | Access |
| --- | --- | --- | --- |
| `GET /history` | `history.index` | `role:administrator,student` | Both roles; **own records only** (the `ownedBy` scope), also for administrators |
| `GET /history/{comparisonRecord}` | `history.show` | `role:administrator,student` | Administrator, or the record's owner. Anyone else gets **404**. The ID must be 1–18 digits, otherwise 404 |
| `GET /admin/history` | `admin.history.index` | `role:administrator` | Administrators only; all users' records. Students get **403** |

There are no history creation, update, delete, export or purge routes. `PUT`, `PATCH`, `DELETE` and `POST` on the history URLs return 404 or 405. Navigation shows **History** to both roles and **All History** to administrators, but hiding links is not authorization: every route is checked by middleware and `ComparisonRecordPolicy`.

### 10.6 History lists

`/history` ("My Comparison History") and `/admin/history` ("All Comparison History") share the same filters and table. The administrator list adds a User column (name, email and an "Inactive" badge), with owners eager-loaded to avoid N+1 queries.

| Filter | Values | Effect |
| --- | --- | --- |
| `type` | `tautology`, `union`, `comment` | Demonstration type |
| `category` | `normal`, `unknown`, `tautology`, `union`, `comment` | Classification category |
| `vulnerable_status` | `executed`, `failed`, `refused` | Vulnerable Mode status |
| `secure_status` | `executed`, `failed` | Secure Mode status |
| `altered` | `yes`, `no`, `not_compared` | `results_differ` is `true`, `false` or `NULL` |
| `from`, `to` | `Y-m-d`, with `to` on or after `from` | Whole calendar days in the application time zone (`app.timezone`), from the start of `from` through the end of `to` |
| `user` | Up to 100 characters, **administrator list only** | Case-insensitive search in user names and email addresses. `%`, `_` and `\` are matched literally |

- Filters are validated by `ComparisonHistoryRequest`, and only validated values are used. The `user` filter is **prohibited** on `/history`, so it can never widen a user's own history. Unsupported query parameters are ignored.
- Invalid filters return **422** with a page listing the errors and a "Clear filters" link; nothing is flashed to the session.
- 15 records per page, newest first (`created_at DESC`, then `id DESC`), with active filters kept in the pagination links.
- Each row shows the date, demonstration, classification, each mode's status with its row count or error category, the outcome ("Different results", "Same results" or "Not compared") and a details link. Status and outcome are always written as text, never conveyed by colour alone.
- Empty states distinguish "No comparisons have been recorded yet." from "No comparisons match these filters."
- Both lists show the privacy statement: "Submitted inputs, generated SQL, query parameters, and returned database records are never stored in comparison history."

### 10.7 Comparison detail page

`/history/{comparisonRecord}` shows the saved metadata only:

- **Header:** demonstration title and recording time in the application time zone. Administrators also see the owner's name and email; students never see owner details.
- **Comparison outcome:** the `results_differ` label with its meaning, and the statement that it reflects the observed comparison outcome and does not independently prove whether the SQL query structure changed.
- **Vulnerable Mode and Secure Mode cards:**
  - status
  - row count when executed. A truncated Vulnerable result is explained as "only the first 50 were kept for display", not as the total number of matching records.
  - error category with its fixed message when failed
  - duration in microseconds
  - "Not available" or "Not measured (not run)" where values are `NULL`

  The duration caveat is shown below the cards.
- **Classification:** rebuilt from the stored category, rules and version by `ComparisonRecord::storedClassification()`. That method decodes the stored JSON without throwing, applies the allowlist again, and ignores malformed or forged entries. The page reuses the comparison page's classification panel, including its disclaimer, and notes when the stored classifier version differs from the current one.
- **Links:** "Run this demonstration again" (opens the demonstration without any previous input), back to My Comparison History and, for administrators, back to All Comparison History.
- The privacy statement is shown. SQLSTATE values, exception messages, SQL, bindings, input and rows are never displayed (none of them are stored).

All dynamic output on the history pages is escaped with Blade `{{ }}`.

### 10.8 Known limits

- Immutability is enforced by the application, not the database. Bulk query-builder writes (`ComparisonRecord::query()->update()`, `->delete()`) or `DB::table()` would bypass it. No application code does this.
- The rule-ID allowlist is applied by the application when saving and displaying. The database only checks that `classification_rules` is a JSON object.
- `results_differ` is accepted as `false` even when the two stored row counts differ; its value comes from the row comparison, which the database cannot repeat.
- On SQLite (tests only), date filters compare stored timestamp text, which is correct while timestamps are stored in UTC, as with the configured `app.timezone`. PostgreSQL compares real instants.
- Each `POST` of a demonstration creates a record: resubmitting the form records another, real comparison (the 30-per-minute rate limit still applies).

## 11. Administrator Lab Controls (Vulnerable Mode and lab data reset)

### 11.1 Effective availability rule

Vulnerable Mode may run only when **both** conditions hold:

```
APP_ENV=local AND vulnerable_mode_enabled=true
```

`App\Demonstrations\VulnerableMode::isAvailable()` is the only source of this answer. The environment is checked **first**: outside `local`, the setting is never read (not even queried), so it can never make Vulnerable Mode available there. The administrator setting can only make the rule stricter. Secure Mode never consults it and always runs.

`VulnerableMode::state()` returns the reason as an `App\Enums\VulnerableModeState`:

| State | When | Vulnerable Mode | Fixed reason shown on the demonstration page |
| --- | --- | --- | --- |
| `available` | `local` and the setting is enabled | Runs; the lab warning banner is shown | none |
| `not_local` | Any environment other than `local` (setting not read) | Refused | "Vulnerable Mode is only available when SQLiGuard runs in the local lab environment, so the server refused to execute it." |
| `disabled_by_administrator` | `local` and the setting is disabled | Refused | "Vulnerable Mode has been disabled by an administrator, so the server refused to execute it." |
| `setting_unavailable` | `local` and the setting is missing or unreadable (section 11.2) | Refused | "The Vulnerable Mode setting could not be read, so Vulnerable Mode is disabled and the server refused to execute it." |

The demonstration list and form pages show a matching notice ("… Only Secure Mode will run.") whenever Vulnerable Mode is unavailable. The reason is **display-only**: history stores just the existing `refused` status and its metadata (section 10.2), with no reason field.

### 11.2 Fail-closed behavior

Inside `local`, anything other than a readable row with `vulnerable_mode_enabled = true` refuses Vulnerable Mode:

| Situation | Result | Log entry (warning, no context) |
| --- | --- | --- |
| The settings row is missing | `setting_unavailable` | "The Vulnerable Mode setting is missing. Vulnerable Mode is disabled." |
| The table is missing, the database is unreachable, or the read fails | `setting_unavailable` | "The Vulnerable Mode setting could not be read. Vulnerable Mode is disabled." |
| Any other unexpected error while resolving the setting | `setting_unavailable` | "The Vulnerable Mode setting could not be read. Vulnerable Mode is disabled." |

The log entries never contain the exception, its message, SQL, bindings, input or credentials, and are written at most once per request. In particular, until the migration that creates `lab_control_settings` has been run, a `local` installation refuses Vulnerable Mode and logs the "could not be read" warning; Secure Mode keeps working.

### 11.3 Settings table (`public.lab_control_settings`)

Created on the application connection (`pgsql`) by migration `2026_11_24_084855_create_lab_control_settings_table`. It is application data in `public`, not part of the `lab` schema, and the lab account has no privilege on it.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | enum, primary key | The only allowed value is `'singleton'` |
| `vulnerable_mode_enabled` | `boolean` | `true` after migration (keeps the existing local behavior) |
| `updated_by_user_id` | `bigint`, nullable, → `users.id` `ON DELETE RESTRICT` | The administrator who last changed the setting; `NULL` for the initial row |
| `updated_at` | `timestamptz`, default `CURRENT_TIMESTAMP` | Written with its UTC offset by the model |

- **Exactly one row.** The `id` enum creates `CHECK (id IN ('singleton'))` on both PostgreSQL and SQLite, and the primary key forbids a duplicate, so a second row cannot be inserted.
- **Initial row.** The migration inserts `('singleton', true, NULL)`.
- **Model.** `App\Models\LabControlSetting` has nothing mass assignable. Values, including the acting administrator, are set on the server with `forceFill()`.
- Rolling the migration back removes the setting, after which Vulnerable Mode fails closed.

### 11.4 One resolution per request

`App\Demonstrations\VulnerableModeAvailability` (a `scoped` service) resolves the state once and reuses it for every check during the same request: the controller, the lab warning banner, `DemonstrationRunner` and `VulnerableQueryExecutor`.

- If an administrator changes the setting while a demonstration is running, that run finishes with the state it started with. The runner and executor can never disagree, so there is no half-refused run and no error.
- The state is resolved again for every new HTTP request (a new `Request` object, including in long-lived workers) and after Laravel clears scoped instances (between queue jobs). No value outlives its request, and no cache is involved.

### 11.5 Lab Controls page and authorization

| Route | Name | Middleware | Purpose |
| --- | --- | --- | --- |
| `GET /admin/lab-controls` | `admin.lab-controls.show` | `role:administrator` | Configured setting (Enabled, Disabled or Unknown), the environment restriction, the effective availability with its reason, and who last changed it |
| `PATCH /admin/lab-controls/vulnerable-mode` | `admin.lab-controls.vulnerable-mode.update` | `role:administrator`, `throttle:lab-controls` (10 per minute per user) | Enable or disable Vulnerable Mode |

- Both actions are authorized against `LabControlSettingPolicy` (`view` and `update`, administrators only). Students get 403, and guests are redirected to the login page.
- The update uses CSRF and `UpdateVulnerableModeRequest`, which accepts only `vulnerable_mode_enabled` (`required`, `boolean`). Any other submitted field, including `updated_by_user_id`, is ignored. The acting administrator always comes from the authenticated request.
- The row is locked while it is updated. If it is missing, the update recreates the single `singleton` row.
- Outside `local`, the page states that the setting cannot make Vulnerable Mode available there, whatever its value. The setting can still be changed, but it has no effect outside `local`.
- Fixed feedback: "Vulnerable Mode setting enabled." / "Vulnerable Mode setting disabled.", or "The Vulnerable Mode setting could not be saved. It has not been changed."
- A **Lab Controls** navigation link and a card on the administrator dashboard are shown to administrators only. Hiding them is not authorization: every route is checked.

| Event | Level | Message | Context |
| --- | --- | --- | --- |
| Setting changed | info | "Vulnerable Mode setting changed." | `vulnerable_mode_enabled`, `administrator_id` |
| Setting could not be saved | warning | "The Vulnerable Mode setting could not be saved." | `administrator_id` |
| Page could not read the setting | warning | "The Vulnerable Mode setting could not be read for Lab Controls." | none |

There is no separate audit table; the row records only the last change.

### 11.6 Effect on demonstrations

When Vulnerable Mode is disabled by an administrator (or the setting is unavailable) in `local`:

- the comparison still completes: Vulnerable Mode returns the existing `refused` result with the fixed reason, Secure Mode runs normally, and the input is still classified
- the comparison page shows "Secure Mode only" with the notice that Secure Mode executed successfully and Vulnerable Mode was safely skipped, and the Vulnerable Mode panel reads "Skipped (restricted)" (section 9.1). The same display applies outside `local`, for example on Render, where `APP_ENV` is `production`
- the lab warning banner is hidden, and the demonstration pages explain why only Secure Mode will run
- history records the comparison with the existing `refused` metadata only (no row count, no duration, `results_differ` `NULL`)
- the read-only transaction, fresh connection, statement timeout, row limit and result handling of Vulnerable Mode are unchanged, and `Comparison::inputAlteredQuery()` is unchanged

There is no session to end: each demonstration run is a separate request, so the next run uses the new setting.

### 11.7 Lab data reset

An administrator can restore the fictitious demonstration data to its original sample records from the Lab Controls page. It replaces whatever is in the five lab tables, including data that was added or changed by hand.

**One implementation.** `App\Demonstrations\LabDemoDataResetter` holds the only definition of the sample rows and is the only code that writes them. `LabDemoSeeder` delegates to it, and keeps its public constants and `randomPassword()` as aliases of the resetter's.

| Table (the complete allowlist) | Sample rows restored |
| --- | ---: |
| `lab.demo_accounts` | 4 |
| `lab.demo_account_credentials` | 4 |
| `lab.demo_products` | 6 |
| `lab.demo_internal_projects` | 3 |
| `lab.demo_documents` | 5 |

**How a reset writes.**

- **Connection:** the application connection `pgsql` (`sqliguard_app`, which owns the `lab` tables), injected with `#[Database('pgsql')]`. The resetter refuses the `lab` connection, by name or by its account, before running anything. `sqliguard_lab` stays SELECT-only.
- **One transaction:** every delete and insert runs in a single transaction. If any statement fails, everything is rolled back and the previous data stays.
- **Order:** deletes run child before parent (`lab.demo_account_credentials` before `lab.demo_accounts`, then the three independent tables); inserts run parent before child.
- **Statements:** plain `DELETE` and `INSERT` on the five allowlisted tables only, with the fixed sample IDs. No `TRUNCATE`, `CASCADE`, schema, permission or sequence statements (the tables have no sequences).
- **Fake passwords:** generated as in section 4.2. `demo.analyst` keeps the published password, and every other fake account gets a new random password on every reset.
- **Failure:** reported as one fixed `RuntimeException` ("The lab demonstration data could not be reset.") with no previous exception, so no SQL, bindings (which include password digests) or connection details can reach a log, a page or the console. This also applies to the seeder.

**Not affected:** application accounts, comparison history, `lab_control_settings`, permissions, and anything in `public`.

| Route | Name | Middleware | Purpose |
| --- | --- | --- | --- |
| `POST /admin/lab-controls/lab-data/reset` | `admin.lab-controls.lab-data.reset` | `role:administrator`, `throttle:lab-data-reset` (3 per minute per administrator) | Reset the lab data |

- **Authorization:** `ResetLabDataRequest` authorizes against `LabControlSettingPolicy::resetLabData` (administrators only). Students get 403, and guests are redirected to the login page. The reset card is shown only to users holding that ability.
- **Typed confirmation:** the request accepts only `confirmation`, which must be exactly `RESET LAB DATA` (case and inner spacing included) and is checked on the server. Surrounding spaces are removed by the global `TrimStrings` middleware, as for all administrator input. A missing, wrong or malformed value is rejected with a fixed message that never repeats it. Any other submitted field is ignored; the acting administrator comes from the authenticated request.
- **CSRF:** the form uses the standard CSRF token.
- **Rate limit:** rejected confirmations count toward the three attempts per minute.
- **Feedback:** "The lab demonstration data was reset to its original sample records." or "The lab demonstration data could not be reset. No changes were saved." A failure never shows the success message.

| Event | Level | Message | Context |
| --- | --- | --- | --- |
| Reset completed | info | "Lab demonstration data reset." | `administrator_id` |
| Reset failed | warning | "The lab demonstration data could not be reset." | `administrator_id` |

The application log is an operational record, not an immutable audit log. It never contains the typed confirmation, lab records, fake passwords or digests, SQL, bindings or exception details; the failure is deliberately not reported to the exception handler.

**Tests** (none writes to `sqliguardDB`; each points the `pgsql` connection at a closed port as a safety net):

| Test | Covers |
| --- | --- |
| `tests/Feature/Demonstrations/LabDemoDataResetterTest.php` | Run against an isolated in-memory SQLite database with an attached `lab` schema. Its credentials foreign key is `ON DELETE RESTRICT`, so a parent-first delete fails there. Covers the allowlist, order and counts; exact sample rows; published digest kept and others rotated; added and changed rows replaced; the exact statement sequence (no TRUNCATE, CASCADE or DDL); full rollback with one fixed message and no chained exception; refusal of the `lab` connection; the container injecting `pgsql`; and the seeder delegating to the resetter |
| `tests/Feature/Http/Controllers/Admin/LabDataResetControllerTest.php` | With a mocked resetter: guest redirect, student 403 and no reset card, administrator page content, policy ability, one reset per accepted request and none per rejected one, every rejected confirmation, trimming, forged actor fields ignored, CSRF, three attempts per minute per administrator, fixed success and failure messages, logged metadata, untouched settings, history and accounts, and Vulnerable Mode controls unchanged |

**Known limits.**

- PostgreSQL-specific behaviour was not exercised by the tests: the transaction rollback and the `CASCADE` foreign key were tested only against SQLite, never against `sqliguardDB` or another PostgreSQL database. Concurrent behaviour (below) was not tested at all.
- **Two resets at the same moment** (expected from PostgreSQL's default `READ COMMITTED` isolation, **not tested**): they cannot both succeed. The second one's inserts conflict with the first one's committed rows, so it fails with the fixed message and the first reset's data stays.
- **A comparison that runs during a reset can see different data in its two modes.**
  - The reset itself is atomic. All of its deletes and inserts run in one transaction, and other database sessions never see its uncommitted intermediate writes: they see the tables as they were before the reset until it commits, and the complete sample data afterwards.
  - A comparison, however, is not one database operation. Vulnerable Mode runs first, on its own fresh `lab` connection, and Secure Mode then runs a separate statement on the managed `lab` connection (section 9). Under PostgreSQL's default `READ COMMITTED` isolation, each of these statements sees the data committed when it starts, so a reset can commit between them.
  - That comparison may then show the old dataset in one mode and the new dataset in the other, and its "different results" outcome can reflect the reset rather than the injection. The current implementation does not give both modes one consistent snapshot.
  - This never leaves the lab tables half-reset or damages their integrity; it only affects what that one comparison displays and records. Running the comparison again after the reset shows a consistent result.
  - This scenario has not been verified against an isolated PostgreSQL test database.

## 12. Dashboard and Comparison Analytics (P5-C)

### 12.1 Overview

Both role dashboards keep their links and add a **Comparison analytics** section computed from the comparison history (`public.comparison_records`, section 10) on the `pgsql` connection. Nothing is stored for the dashboards: there is no new table, column, migration, index or permission.

| Dashboard | Route (unchanged) | Controller | Records counted | Default period |
| --- | --- | --- | --- | --- |
| Student/Tester | `GET /student/dashboard` (`student.dashboard`, `role:student`) | `StudentDashboardController` | Own records only: `ComparisonRecord::query()->ownedBy($request->user())` | All time |
| Administrator | `GET /admin/dashboard` (`admin.dashboard`, `role:administrator`) | `Admin\DashboardController` | Every user's records, including inactive accounts | Last 30 days |

- **Authorization:** the existing `role:` middleware, plus `ComparisonRecordPolicy::viewAny` (student) or `viewAll` (administrator) through `Gate::authorize()`.
- **Administrators** see system-wide aggregate figures only. There are no per-user summaries, and the administrator's own comparisons are not shown separately (they are included in the system-wide figures and listed in `/history`).
- **Read-only:** both routes are `GET` only. There are no write routes.

### 12.2 Periods (`DashboardPeriodRequest`)

The only accepted parameter is `period`:

| Value | Label | Records counted |
| --- | --- | --- |
| `7` | Last 7 days | Today and the previous 6 calendar days |
| `30` | Last 30 days | Today and the previous 29 calendar days |
| `all` | All time | No lower date boundary |

- Days are calendar days in `app.timezone`, including today. The lower boundary is bound exactly like the history `from` filter (`ComparisonRecord::filtered()`), so the dashboard total equals the history list filtered with the same `from` date. The "View these comparisons in the history" link opens that list.
- Any other value (for example `90`, `07`, `7.0`, text or an array) and any `user` parameter are rejected with a 422 page (`dashboards/invalid-period`) that lists fixed validation messages; nothing is flashed. The `user` parameter is prohibited on both dashboards, so a student can never widen their figures and the administrator dashboard never shows per-user summaries.

### 12.3 Metric definitions

| Figure | Definition |
| --- | --- |
| Comparisons | Number of records in the period |
| Outcomes | "Different results" (`results_differ` true), "Same results" (false), "Not compared" (`NULL`), with the same wording as the history pages |
| Different results among compared runs | Different ÷ (Different + Same), rounded to a whole percentage. Not-compared records are excluded. With no compared run the figure is "—", never 0% |
| Mode statuses | Vulnerable Mode executed, failed and refused; Secure Mode executed and failed |
| Truncated results | Vulnerable Mode results cut at the 50-row limit (`vulnerable_truncated`) |
| Failures by error category | Count per `DemonstrationErrorCategory` and mode. Only categories that occurred are listed |
| Outcomes by demonstration | Outcome counts per demonstration type (chart and table) |
| Activity per day | Comparisons per calendar day for the period; for "All time", the most recent 30 days (chart and table) |
| Classification label and observed outcome | Outcome counts per classifier category, grouped as "Attack-like label (UNION, tautology or comment)" (`PayloadCategory::PRECEDENCE`) and "Normal or unknown label", with subtotals |
| Users with comparisons | Administrator only: distinct `user_id` values in the period, including inactive accounts |
| Last comparison | The most recent `created_at` in the period, shown in `app.timezone` |

**Wording.** The outcome figure is always "Different results among compared runs". It is not an attack success rate. The classification table is a neutral cross-tabulation: its note says it compares the classifier's labels with observed result differences only, and that it does not measure detection accuracy or show whether an attack worked. A different result can also come from a failed Vulnerable Mode, and a label describes only the form of the input (section 9.5).

**Not included:** durations (they are not a performance benchmark, section 10.2), classifier rule-ID frequency, and per-user summaries.

### 12.4 Query approach (`App\Demonstrations\ComparisonStatistics`)

- The controller passes the scope; the service never decides whose records to count. Every student query is built on `ownedBy(authenticated user)`.
- All figures are computed by the database with aggregate queries (`COUNT`, `SUM(CASE WHEN … THEN 1 ELSE 0 END)`, `MAX`, `COUNT(DISTINCT user_id)`) on the query builder (`toBase()`), so no `ComparisonRecord` is loaded or hydrated. Filter values are bound parameters; only fixed column names and enum values appear in the SQL.
- At most four queries per dashboard:
  1. one summary row for the period (outcomes, statuses, truncation, error categories, category × outcome, last comparison, and distinct users for administrators)
  2. outcomes grouped by demonstration type
  3. one row of per-day conditional counts over the activity window, using the same time-zone-aware boundaries
  4. only when the period is empty, an `exists` check that tells "no records at all" from "none in this period"

  Queries 2 and 3 are skipped when the period has no records.
- The existing indexes `(user_id, created_at, id)` and `(created_at, id)` serve the owner and date conditions.

### 12.5 Privacy, charts and accessibility

- **Chart data** is embedded as `<script type="application/json" id="sg-dashboard-chart-data">` (Blade `@json`, which escapes `<`, `>`, `&`, `'` and `"`). It holds fixed labels (outcome labels, demonstration titles, short day labels) and aggregate counts only: never names, emails, submitted inputs, SQL, bindings, returned rows, rule IDs or other stored values. All other figures are rendered with `{{ }}`.
- **Chart.js** is bundled locally by Vite in a separate entry, `resources/js/dashboard.js`, which registers only the bar chart parts. The analytics partial loads it only when there are figures to chart, so no other page (and no empty dashboard) loads Chart.js; `resources/js/app.js` does not import it.
- **Accessible equivalents:** every canvas is inside an `aria-hidden` wrapper, and each chart has an adjacent data table with a caption and the same figures (the activity table is inside a `<details>` element). Outcome and status meanings are always text, never colour alone. Chart colours come from the `--sg-*` tokens.
- **Motion:** chart animation is disabled when `prefers-reduced-motion: reduce` matches, in addition to the global CSS rule.
- **Empty states:** "No comparisons have been recorded yet." (with a link to the demonstrations) or "No comparisons in the selected period." (with a link to all time).
- **Unavailable:** if the statistics queries fail with a database error, the dashboard still renders with the fixed notice "Summaries are temporarily unavailable." and the warning "Dashboard statistics could not be loaded." is logged with no context: no exception, SQL, bindings or connection details.

### 12.6 Known limits

- Figures are computed on every dashboard request; nothing is cached. This is sized for a classroom lab, not for large histories.
- The tests run on SQLite in UTC. The boundary format is the one the history filter already uses on PostgreSQL, but the test suite does not run the dashboard queries against PostgreSQL.
- Per-user summaries, duration statistics and rule-ID frequency are deliberately not implemented.
