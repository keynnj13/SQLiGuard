-- =============================================================================
-- SQLiGuard: provisioning for Render managed PostgreSQL (sqliguarddb)
-- =============================================================================
-- Run as sqliguarddb_user: owns database sqliguarddb and schema public, has
-- CREATEDB and CREATEROLE, is not a superuser. Requires PostgreSQL 16+.
--
--   Full run (provisioning, hidden password prompts, then checks):
--     psql "host=<Render external hostname> port=5432 dbname=sqliguarddb user=sqliguarddb_user sslmode=require" -f render-provisioning.sql
--   Re-run without changing passwords:            add  -v skip_passwords=1
--   Read-only checks only (changes nothing):      add  -v verify_only=1
--   After migrations and seeding (nothing may be pending):
--                                                 add  -v verify_only=1 -v expect_migrated=1
--
-- Counterpart of database/provisioning/lab-hardening.sql (docs/architecture.md
-- section 4) for an account that is not a superuser. No password is stored here.
-- =============================================================================

\set ON_ERROR_STOP on
\pset pager off

\if :{?verify_only}
\echo 'verify_only is set: skipping provisioning, running the read-only checks only.'
\else
BEGIN;

-- 0. Preflight. Nothing has changed yet; any failure rolls back and stops psql.
DO $preflight$
DECLARE
    executing_role pg_roles%ROWTYPE;
    lab_owner name;
BEGIN
    IF current_database() <> 'sqliguarddb' THEN
        RAISE EXCEPTION 'Connected to database %, expected sqliguarddb', current_database();
    END IF;

    IF current_setting('server_version_num')::integer < 160000 THEN
        RAISE EXCEPTION 'PostgreSQL 16 or later is required (found %)', current_setting('server_version');
    END IF;

    IF current_user IN ('sqliguard_app', 'sqliguard_lab') THEN
        RAISE EXCEPTION 'Run this script as the database owner, not as %', current_user;
    END IF;

    SELECT * INTO executing_role FROM pg_roles WHERE rolname = current_user;

    IF NOT executing_role.rolcreaterole THEN
        RAISE EXCEPTION '% lacks CREATEROLE', current_user;
    END IF;

    IF (SELECT datdba FROM pg_database WHERE datname = current_database()) <> executing_role.oid THEN
        RAISE EXCEPTION '% does not own database %', current_user, current_database();
    END IF;

    -- An existing lab schema must already belong to sqliguard_app. Its
    -- ownership is never changed here: an unexpected owner needs a decision.
    SELECT pg_get_userbyid(nspowner) INTO lab_owner FROM pg_namespace WHERE nspname = 'lab';

    IF lab_owner IS NOT NULL AND lab_owner <> 'sqliguard_app' THEN
        RAISE EXCEPTION 'Schema lab already exists and is owned by %, not sqliguard_app. Its ownership is not changed automatically; resolve it manually first.', lab_owner;
    END IF;
END
$preflight$;

-- 1. Login roles (section 4.1: no elevated attributes, no memberships).
--    Created without a password, so neither can log in until step 7 sets one.
--    PostgreSQL 16+ gives the creator ADMIN OPTION on each new role; clearing
--    createrole_self_grant keeps that automatic grant to ADMIN only (no
--    INHERIT or SET), whatever the server default is.
SET LOCAL createrole_self_grant = '';

DO $roles$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sqliguard_app') THEN
        CREATE ROLE sqliguard_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sqliguard_lab') THEN
        CREATE ROLE sqliguard_lab LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
    END IF;

    -- Steps 4 and 5 act as sqliguard_app (SET ROLE), which requires the SET
    -- option on it. SET only, never INHERIT, and nothing on sqliguard_lab
    -- beyond the automatic ADMIN OPTION.
    IF NOT pg_has_role(current_user, 'sqliguard_app', 'SET') THEN
        GRANT sqliguard_app TO CURRENT_USER WITH INHERIT FALSE, SET TRUE;
    END IF;
END
$roles$;

-- 2. Database level (section 4.1): CONNECT for both, TEMPORARY for neither,
--    and no right to create schemas. CONNECT is granted explicitly instead of
--    relying on PostgreSQL's default grant to PUBLIC.
GRANT CONNECT ON DATABASE sqliguarddb TO sqliguard_app, sqliguard_lab;
REVOKE TEMPORARY ON DATABASE sqliguarddb FROM PUBLIC;
REVOKE TEMPORARY, CREATE ON DATABASE sqliguarddb FROM sqliguard_app, sqliguard_lab;

-- 3. Bound the run time of every statement the lab account executes.
ALTER ROLE sqliguard_lab SET statement_timeout = '5s';

-- 4. Demonstration schema, created while operating as sqliguard_app, so it is
--    owned by sqliguard_app from the start and its ownership is never altered.
--    Creating a schema needs CREATE on the database, which sqliguard_app must
--    not keep (section 4.3). That grant therefore exists only inside this
--    transaction: it is revoked before COMMIT, so no other session ever sees
--    it, and step 4b refuses to commit if it is still present.
--    Skipped when lab already exists (the preflight confirmed its owner).
DO $lab_schema$
BEGIN
    IF to_regnamespace('lab') IS NULL THEN
        GRANT CREATE ON DATABASE sqliguarddb TO sqliguard_app;
        SET LOCAL ROLE sqliguard_app;
        CREATE SCHEMA lab;
        RESET ROLE;
        REVOKE CREATE ON DATABASE sqliguarddb FROM sqliguard_app;
    END IF;
END
$lab_schema$;

-- 5. Privileges on lab, granted by its owner. The lab account gets USAGE
--    only, never CREATE. No ALTER DEFAULT PRIVILEGES anywhere.
SET LOCAL ROLE sqliguard_app;
REVOKE ALL ON SCHEMA lab FROM PUBLIC;
REVOKE ALL ON SCHEMA lab FROM sqliguard_lab;
GRANT USAGE ON SCHEMA lab TO sqliguard_lab;
RESET ROLE;

-- 4b. Postconditions checked before COMMIT, so a mistake above never commits.
DO $postconditions$
BEGIN
    IF (SELECT pg_get_userbyid(nspowner) FROM pg_namespace WHERE nspname = 'lab') IS DISTINCT FROM 'sqliguard_app' THEN
        RAISE EXCEPTION 'Schema lab is not owned by sqliguard_app';
    END IF;

    IF has_database_privilege('sqliguard_app', current_database(), 'CREATE') THEN
        RAISE EXCEPTION 'sqliguard_app still holds CREATE on the database';
    END IF;
END
$postconditions$;

-- 6. Keep the lab account out of public, where the application tables live.
--    REVOKE ALL (not only USAGE) also removes CREATE if an older template
--    granted it to PUBLIC. sqliguard_app keeps explicit USAGE and CREATE.
REVOKE ALL ON SCHEMA public FROM PUBLIC;
REVOKE ALL ON SCHEMA public FROM sqliguard_lab;
GRANT USAGE, CREATE ON SCHEMA public TO sqliguard_app;

COMMIT;

-- 7. Passwords, typed at the terminal and never stored in this file. \password
--    asks twice without echoing, computes the SCRAM verifier on the client and
--    sends only that, so the plain text never reaches the server, its logs or
--    psql's history. Enter the same values as DB_PASSWORD and LAB_DB_PASSWORD
--    in Render's environment settings.
\if :{?skip_passwords}
\echo 'skip_passwords is set: existing passwords are left unchanged.'
\else
\echo 'New password for sqliguard_app (application connection, DB_PASSWORD):'
\password sqliguard_app
\echo 'New password for sqliguard_lab (demonstration connection, LAB_DB_PASSWORD):'
\password sqliguard_lab
\endif
\endif

-- -----------------------------------------------------------------------------
-- Read-only verification
-- -----------------------------------------------------------------------------
-- Reads only catalogs and has_*_privilege(), inside a READ ONLY transaction
-- that is rolled back. Objects are found by OID through the catalogs, not by
-- to_regclass('lab.…'): name lookups inside lab need USAGE on lab, which the
-- verifying account (sqliguarddb_user) deliberately lacks. A missing role,
-- schema, table or function gives FAIL or PENDING instead of an error.
-- PENDING marks checks on objects the Laravel migrations create; they pass
-- after `php artisan migrate`. With -v expect_migrated=1, PENDING also fails.
-- -----------------------------------------------------------------------------
BEGIN TRANSACTION READ ONLY;

WITH
ctx AS (
    SELECT
        (SELECT oid FROM pg_roles WHERE rolname = 'sqliguard_app')    AS app,
        (SELECT oid FROM pg_roles WHERE rolname = 'sqliguard_lab')    AS lab,
        (SELECT oid FROM pg_namespace WHERE nspname = 'public')       AS public_ns,
        (SELECT oid FROM pg_namespace WHERE nspname = 'lab')          AS lab_ns
),
objects AS (
    SELECT ctx.*,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.public_ns AND relname = 'comparison_records' AND relkind = 'r')    AS comparison_records,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.lab_ns AND relname = 'demo_accounts' AND relkind = 'r')            AS demo_accounts,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.lab_ns AND relname = 'demo_account_credentials' AND relkind = 'r') AS demo_credentials,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.lab_ns AND relname = 'demo_products' AND relkind = 'r')            AS demo_products,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.lab_ns AND relname = 'demo_internal_projects' AND relkind = 'r')   AS demo_projects,
        (SELECT oid FROM pg_class WHERE relnamespace = ctx.lab_ns AND relname = 'demo_documents' AND relkind = 'r')           AS demo_documents,
        (SELECT oid FROM pg_proc WHERE pronamespace = ctx.lab_ns AND proname = 'demo_password_matches'
                                   AND oidvectortypes(proargtypes) = 'bigint, text')                                         AS password_fn
    FROM ctx
),
state AS (
    SELECT objects.*,
           (comparison_records IS NOT NULL AND demo_accounts IS NOT NULL AND demo_credentials IS NOT NULL
            AND demo_products IS NOT NULL AND demo_projects IS NOT NULL AND demo_documents IS NOT NULL
            AND password_fn IS NOT NULL)                                      AS migrated,
           ARRAY[demo_accounts, demo_products, demo_projects, demo_documents] AS readable_tables,
           ARRAY[demo_accounts, demo_credentials, demo_products, demo_projects, demo_documents] AS lab_tables
    FROM objects
),
lab_grants AS (
    SELECT n.nspname || '.' || c.relname || ':' || a.privilege_type AS grant_text
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    CROSS JOIN LATERAL aclexplode(c.relacl) a
    WHERE a.grantee = (SELECT lab FROM ctx)
),
expected_lab_grants (grant_text) AS (
    VALUES ('lab.demo_accounts:SELECT'), ('lab.demo_documents:SELECT'),
           ('lab.demo_internal_projects:SELECT'), ('lab.demo_products:SELECT')
),
checks AS (
    SELECT c.*
    FROM state s,
    LATERAL (VALUES
    -- Database and roles
    ( 1, 'connected to sqliguarddb', false,
         current_database() = 'sqliguarddb'),
    ( 2, 'sqliguard_app exists and can log in', false,
         EXISTS (SELECT 1 FROM pg_roles WHERE oid = s.app AND rolcanlogin)),
    ( 3, 'sqliguard_lab exists and can log in', false,
         EXISTS (SELECT 1 FROM pg_roles WHERE oid = s.lab AND rolcanlogin)),
    ( 4, 'sqliguard_app has no elevated role attributes', false,
         NOT EXISTS (SELECT 1 FROM pg_roles WHERE oid = s.app AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolbypassrls OR rolreplication))),
    ( 5, 'sqliguard_lab has no elevated role attributes', false,
         NOT EXISTS (SELECT 1 FROM pg_roles WHERE oid = s.lab AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolbypassrls OR rolreplication))),
    ( 6, 'sqliguard_app is not a member of any role', false,
         NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member = s.app)),
    ( 7, 'sqliguard_lab is not a member of any role', false,
         NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member = s.lab)),
    ( 8, 'sqliguard_app can CONNECT', false,
         has_database_privilege(s.app, current_database(), 'CONNECT')),
    ( 9, 'sqliguard_lab can CONNECT', false,
         has_database_privilege(s.lab, current_database(), 'CONNECT')),
    (10, 'sqliguard_app has no TEMP', false,
         NOT has_database_privilege(s.app, current_database(), 'TEMP')),
    (11, 'sqliguard_lab has no TEMP', false,
         NOT has_database_privilege(s.lab, current_database(), 'TEMP')),
    (12, 'neither role can create schemas in sqliguarddb', false,
         NOT has_database_privilege(s.app, current_database(), 'CREATE')
         AND NOT has_database_privilege(s.lab, current_database(), 'CREATE')),
    (13, 'sqliguard_lab statement_timeout is 5s', false,
         EXISTS (SELECT 1 FROM pg_db_role_setting WHERE setrole = s.lab AND setdatabase = 0 AND 'statement_timeout=5s' = ANY (setconfig))),
    -- Schemas
    (14, 'sqliguard_app has USAGE and CREATE on public', false,
         has_schema_privilege(s.app, s.public_ns, 'USAGE') AND has_schema_privilege(s.app, s.public_ns, 'CREATE')),
    (15, 'sqliguard_lab has no USAGE or CREATE on public', false,
         NOT has_schema_privilege(s.lab, s.public_ns, 'USAGE, CREATE')),
    (16, 'PUBLIC has no USAGE or CREATE on public', false,
         NOT has_schema_privilege('public', s.public_ns, 'USAGE, CREATE')),
    (17, 'schema lab exists and is owned by sqliguard_app', false,
         EXISTS (SELECT 1 FROM pg_namespace WHERE oid = s.lab_ns AND nspowner = s.app)),
    (18, 'sqliguard_app has USAGE and CREATE on lab', false,
         has_schema_privilege(s.app, s.lab_ns, 'USAGE') AND has_schema_privilege(s.app, s.lab_ns, 'CREATE')),
    (19, 'sqliguard_lab has USAGE but no CREATE on lab', false,
         has_schema_privilege(s.lab, s.lab_ns, 'USAGE') AND NOT has_schema_privilege(s.lab, s.lab_ns, 'CREATE')),
    (20, 'PUBLIC has no USAGE or CREATE on lab', false,
         NOT has_schema_privilege('public', s.lab_ns, 'USAGE, CREATE')),
    (21, 'no default privileges belong to or grant to sqliguard_app or sqliguard_lab', false,
         NOT EXISTS (SELECT 1 FROM pg_default_acl d
                     WHERE d.defaclrole IN (s.app, s.lab)
                        OR EXISTS (SELECT 1 FROM aclexplode(d.defaclacl) a WHERE a.grantee IN (s.app, s.lab)))),
    -- Relations and functions the lab account must not reach
    (22, 'no relation in public or lab is granted to PUBLIC', false,
         NOT EXISTS (SELECT 1 FROM pg_class c CROSS JOIN LATERAL aclexplode(c.relacl) a
                     WHERE c.relnamespace IN (s.public_ns, s.lab_ns) AND a.grantee = 0)),
    (23, 'sqliguard_lab has no table or column privilege in public', false,
         NOT EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace = s.public_ns AND
                     CASE WHEN c.relkind IN ('r', 'p', 'v', 'm', 'f')
                          THEN has_table_privilege(s.lab, c.oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')
                               OR has_any_column_privilege(s.lab, c.oid, 'SELECT, INSERT, UPDATE, REFERENCES')
                          ELSE false END)),
    (24, 'sqliguard_lab has no privilege on any sequence in public', false,
         NOT EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace = s.public_ns AND
                     CASE WHEN c.relkind = 'S' THEN has_sequence_privilege(s.lab, c.oid, 'USAGE, SELECT, UPDATE') ELSE false END)),
    (25, 'sqliguard_lab table grants stay within SELECT on the four lab.demo_* tables', false,
         NOT EXISTS (SELECT grant_text FROM lab_grants EXCEPT SELECT grant_text FROM expected_lab_grants)),
    (26, 'sqliguard_lab can execute no lab function except demo_password_matches', false,
         NOT EXISTS (SELECT 1 FROM pg_proc p WHERE p.pronamespace = s.lab_ns
                     AND p.oid IS DISTINCT FROM s.password_fn AND has_function_privilege(s.lab, p.oid, 'EXECUTE'))),
    -- Objects created by the Laravel migrations (PENDING until php artisan migrate)
    (27, 'migrations created comparison_records, the five lab tables and demo_password_matches', true,
         s.migrated),
    (28, 'every relation in public and lab, and every lab function, is owned by sqliguard_app', true,
         NOT EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace IN (s.public_ns, s.lab_ns)
                     AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S') AND c.relowner IS DISTINCT FROM s.app)
         AND NOT EXISTS (SELECT 1 FROM pg_proc p WHERE p.pronamespace = s.lab_ns AND p.proowner IS DISTINCT FROM s.app)),
    (29, 'sqliguard_lab table grants are exactly SELECT on the four lab.demo_* tables', true,
         (SELECT coalesce(string_agg(grant_text, ', ' ORDER BY grant_text), '') FROM lab_grants)
         = 'lab.demo_accounts:SELECT, lab.demo_documents:SELECT, lab.demo_internal_projects:SELECT, lab.demo_products:SELECT'),
    (30, 'sqliguard_lab has nothing but SELECT on the four lab.demo_* tables', true,
         NOT EXISTS (SELECT 1 FROM unnest(s.readable_tables) t
                     WHERE has_table_privilege(s.lab, t, 'INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER'))),
    (31, 'sqliguard_lab has no privilege on lab.demo_account_credentials', true,
         NOT has_table_privilege(s.lab, s.demo_credentials, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')
         AND NOT has_any_column_privilege(s.lab, s.demo_credentials, 'SELECT, INSERT, UPDATE, REFERENCES')),
    (32, 'sqliguard_app can SELECT, INSERT and DELETE every lab table (LabDemoSeeder)', true,
         NOT EXISTS (SELECT 1 FROM unnest(s.lab_tables) t
                     WHERE NOT (has_table_privilege(s.app, t, 'SELECT') AND has_table_privilege(s.app, t, 'INSERT')
                                AND has_table_privilege(s.app, t, 'DELETE')))),
    (33, 'demo_password_matches is SECURITY DEFINER, owned by sqliguard_app, search_path pinned', true,
         EXISTS (SELECT 1 FROM pg_proc WHERE oid = s.password_fn AND prosecdef AND proowner = s.app
                 AND proconfig = ARRAY['search_path=pg_catalog, pg_temp'])),
    (34, 'sqliguard_lab can EXECUTE demo_password_matches and PUBLIC cannot', true,
         has_function_privilege(s.lab, s.password_fn, 'EXECUTE')
         AND NOT has_function_privilege('public', s.password_fn, 'EXECUTE'))
    ) AS c(ord, name, needs_migrations, ok)
),
results AS (
    SELECT ord, name,
           CASE
               WHEN needs_migrations AND NOT (SELECT migrated FROM state) THEN 'PENDING'
               WHEN ok THEN 'PASS'
               ELSE 'FAIL'
           END AS result
    FROM checks
),
summary AS (
    SELECT count(*) AS total,
           count(*) FILTER (WHERE result = 'PASS') AS passed,
           count(*) FILTER (WHERE result = 'FAIL') AS failed,
           count(*) FILTER (WHERE result = 'PENDING') AS pending,
           string_agg(name, '; ' ORDER BY ord)
               FILTER (WHERE result = 'FAIL' OR (result = 'PENDING' AND :{?expect_migrated})) AS problems
    FROM results
),
verdict AS (
    -- Keeps the problems in a transaction-local setting (not a write) for the
    -- DO block below, so this statement always prints every row.
    SELECT summary.*,
           set_config('sqliguard.verification_problems', coalesce(problems, ''), true) AS recorded
    FROM summary
)
SELECT ord, name AS check, result FROM results
UNION ALL
SELECT 99, 'SUMMARY',
       CASE
           WHEN recorded <> ''
               THEN 'VERIFICATION FAILED: ' || passed || ' PASS, ' || failed || ' FAIL, ' || pending || ' PENDING'
           WHEN pending > 0
               THEN 'PROVISIONING CHECKS PASSED; ' || pending || ' PENDING UNTIL php artisan migrate'
           ELSE 'ALL ' || total || ' CHECKS PASSED'
       END
FROM verdict
ORDER BY ord;

-- Raised after the table is printed, so psql stops with a nonzero exit status
-- (ON_ERROR_STOP) and names every problem. current_setting() without
-- missing_ok fails closed if the setting was never recorded.
DO $$
BEGIN
    IF current_setting('sqliguard.verification_problems') <> '' THEN
        RAISE EXCEPTION 'VERIFICATION FAILED: %', current_setting('sqliguard.verification_problems');
    END IF;
END
$$;

ROLLBACK;
