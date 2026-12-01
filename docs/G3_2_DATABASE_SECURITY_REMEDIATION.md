# FairShare G3.2 — Database Security Remediation

## Status

**READY FOR MANUAL REVIEW — NOT DEPLOYED.** Migration 006 is a reviewed local SQL artifact. It has not been run, no database connection was opened, and no live database state was changed. Deployment is blocked until migration 005 is applied and the migration 006 preflight passes in the authorized administrative session.

## Executive summary

The current PHP connection is configured as `postgres`, which the supplied audit identifies as non-superuser but `BYPASSRLS`. That role is broader than the intended PHP runtime role. The existing `fairshare_app` role has `LOGIN`, no superuser or RLS bypass, no database/role creation rights, and no memberships, but PHP has not yet switched to it.

The audit also found direct `SELECT` grants to `anon` and `authenticated` on the application tables and analytics views, overly broad default privileges from `postgres` and `supabase_admin`, missing application grants for `notifications` and `user_integrations`, missing analytics-view `SELECT` for `fairshare_app`, and RLS disabled on private application tables. These are configuration risks; the supplied audit did not establish that unauthorized access or a data leak occurred.

Migration 006 removes browser-role ACLs from FairShare private objects, enables non-forced RLS with one backend-only policy per selected table, grants the PHP role only source-observed operations, sets the three analytics views to `security_invoker`, and narrows defaults for objects created by `postgres` in `public`. It preserves `service_role`'s effective current and default access (materializing a direct grant only where access would otherwise be lost through a revoked `PUBLIC` grant), leaves `supabase_admin` defaults unchanged, and does not touch data rows, migration 005, Google integration code, telemetry history, or WEI definitions.

## Source audit

The audit covered `includes/bootstrap.php`, `config/db.php` and `data/db.php`, `database/migrations/`, `data/migrations/`, both permission SQL files, `integrations/google/`, `integrations/github/`, analytics/contribution/telemetry helpers, settings integration handlers, page/action/worker PHP handlers, and the local documentation for external data clients. No `.env` file was opened.

### Tables and operations used by PHP

| Table | Observed operations | Notes |
|---|---|---|
| `public.users` | SELECT, INSERT, UPDATE | Login/registration, password reset, profile/GitHub username. No user DELETE found. |
| `public.groups` | SELECT, INSERT | Class/team creation and authorization/lookups. No UPDATE or DELETE found. |
| `public.group_members` | SELECT, INSERT, UPDATE, DELETE | Membership management and membership checks. |
| `public.tasks` | SELECT, INSERT, UPDATE, DELETE | Task management and Google sync metadata. |
| `public.telemetry_logs` | SELECT, INSERT, UPDATE, DELETE | Google/telemetry ingestion, revalidation, analytics, and task cleanup. No historical row is changed by migration 006. |
| `public.notifications` | SELECT, INSERT, UPDATE | Create and mark read. No DELETE found. |
| `public.otp_codes` | SELECT, INSERT, UPDATE | Issue, consume, and mark OTP as used. No DELETE found. |
| `public.user_integrations` | SELECT, INSERT, UPDATE, DELETE | Google connection/token lifecycle. |
| `public.github_user_accounts` | SELECT, INSERT, UPDATE | GitHub identity linking and soft disconnect. No DELETE found. |
| `public.github_app_installations` | No PHP query found | Table is prepared by migration 005 for future installation handling. No table ACL is granted yet. |
| `public.github_repositories` | No PHP query found | No repository mapping/sync code currently uses the table. No table ACL is granted yet. |
| `public.github_sync_state` | No PHP query found | No sync-state repository currently uses the table. No table ACL is granted yet. |

The three view reads are `v_class_overview`, `v_task_activity_summary`, and `v_team_contribution_summary`. PHP invokes `public.fn_group_wei_summary(uuid)` and `public.fn_task_progress(uuid)`. The local migration source defines the former in migration 004; the latter's definition and the definitions of the first two views were not found in the local SQL files. Migration 006 therefore checks the deployed catalog for both exact function signatures and all three views before making changes. It does not recreate or edit those definitions.

No `SERIAL`, identity column, sequence, `nextval()`, or `setval()` use was found in the application schema/migrations or PHP source. Sequence privileges are not granted to `fairshare_app`; future schema changes that add sequences must grant only the needed sequence operations explicitly.

Two group validation trigger functions are defined in migration 001 and run automatically for group/member writes. PHP does not call them directly, so no direct `EXECUTE` grant is added for those trigger functions.

The source uses PDO/PostgreSQL directly. No Supabase REST/PostgREST, Supabase JS SDK, or GraphQL client was found in PHP or the reviewed docs. Google and GitHub HTTP calls are application-to-provider traffic, not Supabase Data API consumers. No documented external Supabase REST/GraphQL consumer was found. Migration 006 does not disable the Data API globally; it removes direct browser-role ACLs for the FairShare private objects and the two PHP-called analytics functions.

### Authorization model

PHP stores the authenticated account in the session, checks login through `require_login()`, and uses the session role (`dosen`/`admin` versus `mahasiswa`) plus class ownership, group membership, and task/team access helpers. Database RLS as designed here represents the trusted PHP backend role, not an individual browser user. Every endpoint must continue to authorize the session user before reading or changing rows. The application does not depend on `auth.uid()`; its PostgreSQL connection is direct PDO rather than a Supabase Auth session.

### Root cause

The runtime has been configured with the administrative `postgres` login while RLS is enabled on `users` without a policy and disabled on most other private tables. Separately, the ACLs/default ACLs permit browser roles to read application objects. The permission SQL files also use blanket CRUD grants and do not cover the missing tables/views. In the PHP connection code, the database key is currently `DB_NAME` and SSL mode is hard-coded to `require`, so the requested `DB_DATABASE` and `DB_SSLMODE` values were not honored.

## Migration 006 contents and order

File: `database/migrations/006_harden_fairshare_database_security.sql`

1. Opens a transaction and runs preflight checks before any DDL/DCL.
2. Requires the existing `fairshare_app` role and verifies `LOGIN`, no `SUPERUSER`, no `BYPASSRLS`, no `CREATEDB`/`CREATEROLE`, and no memberships.
3. Requires `anon` and `authenticated`, PostgreSQL 15+, `postgres` ownership of all target objects, all four GitHub tables from migration 005, the three analytics views, and the two exact UUID functions.
4. Stops if global `postgres` defaults for browser roles or `fairshare_app` on tables/sequences/functions would require changing non-public schemas. It does not change defaults belonging to `supabase_admin`.
5. Preserves any `service_role` privilege that was effective through `PUBLIC`, then revokes all privileges from `PUBLIC`, `anon`, and `authenticated` only on the 12 private application tables and three analytics views. A membership that could make `service_role` inherit from a role being narrowed stops preflight.
6. Resets `fairshare_app` table-level grants for those tables, then grants the operations in the source audit table. The three GitHub installation/repository/sync tables get RLS/policy but no table ACL until PHP uses them.
7. Gives `fairshare_app` `SELECT` on each analytics view and `EXECUTE` on the two exact functions. It revokes browser execution on those two PHP-called functions without changing their bodies.
8. Ensures database `CONNECT` and schema `public` `USAGE` for `fairshare_app`.
9. Revokes `PUBLIC`/browser/backend default privileges for new `postgres`-created public tables, sequences, and functions. PostgreSQL's default `PUBLIC EXECUTE` on future functions is global; it is revoked globally for functions created by `postgres`. This changes future function defaults in other schemas too. The migration materializes only `service_role`'s prior effective PUBLIC-derived rights before revoking PUBLIC, so its effective privileges are preserved; future RPC/function consumers must receive explicit grants.
10. Sets only `security_invoker=true` on the three existing analytics views. PostgreSQL documents that invoker views evaluate base relation permissions as the querying user; no SELECT text or output expression changes. [PostgreSQL `ALTER VIEW`](https://www.postgresql.org/docs/current/sql-alterview.html), [PostgreSQL `CREATE VIEW`](https://www.postgresql.org/docs/current/sql-createview.html).
11. Enables RLS (never FORCE) on the 12 tables and adds `fairshare_app_backend_full_access` policies only for `fairshare_app`, with `USING (true)` and `WITH CHECK (true)`. Existing unrelated policy names are preserved. A same-name policy with a different definition makes preflight fail.
12. Commits atomically.

The `security_invoker` option requires PostgreSQL 15 or newer; migration preflight stops on older versions. The current remote version was not queried.

## Role design and effective grants

`postgres` remains the administrative/migration owner and is not the intended web runtime. `fairshare_app` is the login role for trusted PHP. It must remain without superuser, RLS bypass, role/database creation, and memberships. The migration does not set its password.

| Object | Current audited `fairshare_app` state | After migration 006 |
|---|---|---|
| `users`, `groups`, `group_members`, `tasks`, `telemetry_logs`, `otp_codes` | CRUD, 24 table grants across six tables | Exact source-observed DML only: `users` S/I/U; `groups` S/I; `group_members`, `tasks`, `telemetry_logs` S/I/U/D; `otp_codes` S/I/U |
| `notifications` | No CRUD | S/I/U |
| `user_integrations` | No CRUD | S/I/U/D |
| `github_user_accounts` | Migration 005 not yet applied; no current table | S/I/U after 005 exists |
| `github_app_installations`, `github_repositories`, `github_sync_state` | Migration 005 not yet applied; no current tables | RLS/backend policy only; no table privileges until source code uses them |
| Three analytics views | No SELECT | SELECT |
| `fn_group_wei_summary(uuid)`, `fn_task_progress(uuid)` | Not established by supplied ACL audit | EXECUTE for `fairshare_app`; no PUBLIC/anon/authenticated EXECUTE |
| `CONNECT`, `public.USAGE` | CONNECT and schema usage reported | Ensure both for `fairshare_app` |
| Sequences | No sequence usage found | No sequence grants |

The source audit found `anon` and `authenticated` SELECT on all audited application tables and views. Migration 006 removes all their ACL privileges from those FairShare objects and does not remove global schema `USAGE`; access to unrelated Supabase objects remains outside the migration scope. The service role keeps its effective grants and RLS-bypass behavior. If access previously came only through `PUBLIC`, the migration records that same privilege directly for `service_role` before revoking `PUBLIC`; it does not add effective access.

### Default privileges

Default privileges for `postgres` in schema `public` are narrowed for future tables, sequences, and functions. No future blanket CRUD default is granted to `fairshare_app`; application migrations must issue explicit grants for each new table/function. This avoids silently widening the runtime role as the schema grows.

PostgreSQL default privileges are additive: a schema-specific `REVOKE` cannot cancel a global default grant. The migration preflight aborts for global `PUBLIC`/browser/backend table or sequence defaults, or direct global browser/backend function defaults, instead of silently changing non-public schema behavior. PostgreSQL documents this default-ACL behavior in [ALTER DEFAULT PRIVILEGES](https://www.postgresql.org/docs/current/sql-alterdefaultprivileges.html). The global removal of the built-in `PUBLIC EXECUTE` default for `postgres`-created functions affects future functions created by that role in every schema of the current database. Existing function ACLs are unchanged, but future RPC, extension, job, and other-schema consumers may need explicit grants. This cross-schema change must not be approved based only on the FairShare `public` schema: a database administrator must inventory all schemas/consumers and record approval first. If that approval is unavailable, defer migration 006 or use a separately reviewed per-function ACL process/dedicated creator role; a per-schema revoke alone cannot override a global PUBLIC default.

Default privileges for `supabase_admin` are unchanged. The supplied audit says those defaults are broad, so future FairShare schema migrations should run as the audited `postgres` creator role. If an object must be created by `supabase_admin`, its browser ACLs need a separately reviewed explicit revoke/grant step; migration 006 does not harden that creator's defaults. `service_role`'s effective privileges are preserved; its ACL may gain a direct grant only when required to replace an identical prior PUBLIC-derived right.

## Impact review

| Area | Expected impact |
|---|---|
| Supabase Data API | Not disabled globally. Direct access to the named private tables/views and execution of the two PHP analytics functions is removed from `anon` and `authenticated`. No PHP/JS/GraphQL REST consumer was found. An undocumented external consumer would need a separate reviewed role/grant before deployment. |
| Google integration | PHP source needs SELECT/INSERT/UPDATE/DELETE on `user_integrations`, plus existing tasks/telemetry access. No token format, token value, OAuth flow, or Google source file changes. |
| GitHub integration | The current account-link flow needs SELECT/INSERT/UPDATE on `github_user_accounts` and UPDATE on `users`. No token/key is persisted in the four GitHub tables. Installation/repository/sync tables are not yet used and receive no data privileges. Migration 005 remains unchanged and unapplied. |
| WEI and analytics | No formula, SQL function body, view SELECT definition, column, rounding, eligibility filter, or telemetry row changes. Only view security options and function ACLs change. `fairshare_app` gets SELECT on all view base tables to support invoker semantics. |
| PHP authorization | RLS policy is full access only for the trusted backend role. It does not authorize an end user. Session, role, ownership, group-membership, and task checks remain required. |

## Runtime connection preparation

`config/db.php` now reads `DB_DATABASE` (falling back to legacy `DB_NAME`) and `DB_SSLMODE` (default `require`, validated against PostgreSQL's supported SSL modes). It already reads `DB_USER`, `DB_PASSWORD`, `DB_HOST`, and `DB_PORT`. `data/db.php` remains a compatibility wrapper; `includes/bootstrap.php` reaches the same `config/db.php` connection path through `require_db()`.

See [G3.2 runtime role cutover](G3_2_RUNTIME_ROLE_CUTOVER.md) for safe password setup, private configuration edits, verification, and rollback instructions. No actual `.env` file was opened or changed in this phase.

## Deployment order

1. Review the 005 SQL and confirm its schema prerequisites. Migration 005 is currently present locally but the supplied database audit says its four tables are not applied. Apply 005 once through an authorized administrative session; it is not safe to rerun blindly because its table creation is not idempotent. Use the audited `postgres` creator role for FairShare public objects, not `supabase_admin`.
2. Confirm `fairshare_app` login/attributes/membership through the administrative role-management process and set a dedicated password using a protected channel. Do not put it in SQL source, shell history, Git, or this report.
3. Capture the pre-migration ACL/default-ACL, RLS/policy, and view-option state for rollback. Resolve any migration 006 preflight blocker (especially global default ACLs) manually before retrying. The cross-schema global function-EXECUTE default change also requires administrator inventory and approval as specified in the cutover guide; without it, do not apply migration 006 as drafted.
4. Review the deployed `fn_task_progress(uuid)` definition and confirm it is the expected analytics routine. The local repository does not contain its body, so the catalog preflight can verify only its signature and owner.
5. Review and manually apply migration 006 in a transaction-capable PostgreSQL session. Stop if any preflight reports a missing object, incompatible version, role membership, ownership mismatch, or default-ACL scope issue.
6. Set the local private configuration to `DB_USER=fairshare_app`, its dedicated `DB_PASSWORD`, `DB_DATABASE`, and `DB_SSLMODE`; do not commit that file.
7. Run `scripts/verify_fairshare_runtime_role.php` from the PHP 8.2 runtime and confirm all required checks pass. Then perform authorized application smoke checks for login, registration, Google integration, class/team/task actions, dashboards, analytics, notifications, and GitHub linking.

## Rollback plan

- If a migration statement or preflight fails before `COMMIT`, roll back the open transaction. No data rows are modified.
- Before deployment, retain an administrator-only snapshot of current object ACLs, default ACLs, RLS flags/policies, and view options. Do not include passwords or tokens. PostgreSQL `\dp`, `\ddp`, and catalog read-only checks can capture the relevant state.
- If a post-commit compatibility issue appears, restore the PHP configuration first to the previously working role and credentials using the protected configuration store. Do not paste either password into a ticket or SQL file.
- Restore ACL/default-ACL settings from the pre-deployment snapshot. Drop only the `fairshare_app_backend_full_access` policies created by migration 006; return RLS to its recorded prior state (the audit says `users` was enabled and the other listed tables disabled). Restore the prior view option on `v_team_contribution_summary` (the audit says it used the default); the other two were already invoker views. Restore the browser grants only from the snapshot and after reviewing the external-consumer impact.
- Do not run `DROP OWNED`, drop roles/tables, truncate data, or reverse migration 005 as part of this rollback.

The snapshot step is required for exact reversal because the supplied audit does not provide every prior ACL/default-ACL bit. PostgreSQL notes that per-schema default ACL changes do not override global defaults; the preflight prevents an incomplete public-only rollback/deployment from being mistaken for success.

## Local verification

- PHP 8.2.12 lint passed for all 10 changed/new PHP files reviewed in this worktree: database config, bootstrap/settings and pending GitHub PHP files, the comprehensive test file (lint only), the GitHub unit test, and the runtime verifier.
- `tests/GitHubAccountLinkingTest.php`: **29 PASS, 0 FAIL**. It uses fake transport/repository callbacks and temporary test files; it did not call GitHub or the database.
- `tests/WeiContributionEngineTest.php`: **60 PASS, 0 FAIL**.
- `tests/test_smart_assignment_helpers.php`: **11 PASS, 0 FAIL**. Its tested helpers parse/normalize inputs; no Google, GitHub, or database request was made.
- `tests/comprehensive_integration_test.php` was audited but not run because it calls `require_db()` and queries the configured database. This phase forbids any database connection.
- `git diff --check` exited 0. Git emitted only existing LF-to-CRLF working-copy warnings for the pending G3.1 bootstrap/comprehensive-test files; a trailing-whitespace scan of all G3.2 files was clean.
- The runtime verifier was not run. No migration, database query/connection, role change, Google/GitHub network request, or `.env` read/write occurred.

## Remaining blockers and uncertainties

- Migration 005 has not been applied, so migration 006 cannot pass its required table preflight yet.
- The deployed signature/definition and security mode of `fn_task_progress` are absent from local SQL; migration 006 verifies the expected UUID signature but cannot attest to its function body without deployment-time catalog review.
- Local SQL does not define `v_class_overview` or `v_task_activity_summary`; their names and current invoker state come from the supplied database audit. Migration 006 changes only their security option.
- The server's PostgreSQL version and the exact scope (global versus schema-scoped) of current `postgres` default ACL grants were not queried. Migration 006 checks the former and stops on unsafe global browser/backend table/sequence/function ACLs. The separate global PUBLIC function-execute default requires administrator inventory and approval across all schemas before migration 006 can be approved; without approval, defer the migration or prepare a separately reviewed alternative.
- No documented Supabase Data API consumer was found, but an undocumented consumer cannot be ruled out from repository inspection alone.
- No live database privilege check, GitHub API request, or Google API request was made.

## Phase checklist

| Check | Status |
|---|---|
| SQL migration 006 created | Yes, local only |
| SQL migration 006 executed | No |
| Role `fairshare_app` available | Yes, per supplied audit |
| `fairshare_app` password changed by this tool | No |
| PHP runtime switched to `fairshare_app` | No |
| RLS changes applied to database | No |
| Supabase Data API disabled globally | No |
| Google integration changed | No |
| WEI formula/function changed | No |
| `.env` files opened or modified | No |
