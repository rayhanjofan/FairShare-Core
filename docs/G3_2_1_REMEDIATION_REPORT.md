# FairShare G3.2.1 — Remediation Report

> Historical snapshot: the loader-path description below records the state before G3.2.2. Current PHP runtime configuration reads only `data/.env`; see [ENV_CONFIGURATION_AUDIT.md](ENV_CONFIGURATION_AUDIT.md).

## Status

**NOT READY TO DEPLOY.** Work in this phase was limited to the local repository. No `.env` file was opened, read, copied, or changed. No Supabase/PostgreSQL connection or query was made. Migrations 005 and 006 were not run, and no database role, password, ACL, RLS, or data was changed.

## Files changed

| File | Change |
|---|---|
| `scripts/verify_fairshare_runtime_role.php` | Missing required tables now fail; missing views and `security_invoker=false` have distinct results; warnings and failures both produce a nonzero exit code. Role, grant, RLS, policy, view, browser-access, and function checks remain inside a read-only transaction. |
| `docs/G3_2_RUNTIME_ROLE_CUTOVER.md` | Clarifies `.env` search behavior, adds read-only catalog queries for `fn_task_progress(uuid)` and PostgreSQL default ACL/function inventory, and requires administrator review/approval of the global function EXECUTE default change. |
| `docs/G3_2_DATABASE_SECURITY_REMEDIATION.md` | Documents global default EXECUTE cross-schema impact, the admin approval gate, and the deployment blocker. |
| `docs/G3_2_1_REMEDIATION_REPORT.md` | New report for this follow-up. |

Migration 005, migration 006, `config/db.php`, Google integration, WEI code, and telemetry data were not changed in this follow-up.

## Findings remediated

### Runtime verifier

- All four GitHub tables are deployment prerequisites. A missing table—including `github_app_installations`, `github_repositories`, or `github_sync_state`—now reports FAIL instead of WARNING.
- The verifier distinguishes a missing analytics view, an object that exists but is not a regular view, and a regular view with `security_invoker=false`.
- The exit code is nonzero if any FAIL or WARNING remains. A role mismatch is a blocker.
- The verifier checks the cutover requirements: effective `current_user` and its attributes, `fairshare_app` attributes/membership/CONNECT/schema USAGE, source-audited table grants, RLS and the named backend policy, FORCE RLS disabled, all four GitHub tables, invoker mode and SELECT on all three views, browser-role SELECT restrictions, and analytics function EXECUTE restrictions.
- It starts a transaction and sets it `READ ONLY` before any catalog query. It prints only role names and status messages; it does not print credentials, configuration values, or exception text.

The verifier itself was not run because it calls `require_db()` and would open a database connection. Its PHP syntax was linted and its checks were reviewed locally.

### Connection configuration documentation

`config/db.php` chooses the first existing file in this order: `config/.env`, root `.env`, `data/.env`. The PDO loader reads DB values only from that selected file; it does not merge keys from later files. `includes/bootstrap.php` has a separate per-key `app_env()` helper, which is not the connection loader.

`DB_DATABASE` takes precedence when present; `DB_NAME` is used only if `DB_DATABASE` is absent, then the database name defaults to `postgres`. An absent or empty `DB_SSLMODE` defaults to `require`; the existing SSL default was not weakened and no local config value was changed.

## Default EXECUTE audit and administrator approval gate

Migration 006 still contains this statement unchanged:

```sql
ALTER DEFAULT PRIVILEGES FOR ROLE postgres
    REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
```

Its effect is global for **future functions created by role `postgres` in every schema in the current database**. It is not limited to `public`. It does not revoke ACLs from existing functions and does not affect functions created by another role. Future functions created by `postgres` will no longer be executable by all roles through the default PUBLIC grant; their creators must issue explicit EXECUTE grants.

The repository does not establish which other schemas, extensions, Supabase-managed components, jobs, RPC/Data API callers, or external applications rely on that default. The supplied audit also does not include a full cross-schema consumer inventory. Therefore the statement must not be applied until an authorized database administrator:

1. Reviews global and schema-specific function default ACLs.
2. Inventories schemas and functions owned/created by `postgres`, function-creation workflows, and consumers that need EXECUTE.
3. Confirms explicit grants or a migration process for future functions in every affected schema.
4. Records approval for this cross-schema behavior change.

If the global impact is not approved, defer migration 006 as drafted. A narrower operational alternative is to revoke `PUBLIC`/browser EXECUTE and grant intended roles explicitly after each FairShare function is created; that does not remove PostgreSQL's default for other `postgres`-created functions. A dedicated function creator role with separately reviewed defaults is another option. Either option needs a separately reviewed migration/workflow change; no such change was made here.

The cutover guide now contains read-only catalog queries for global/schema-specific function defaults, existing postgres-owned functions, and `fn_task_progress(uuid)`. Those queries were not executed.

### G3.2.3.7 follow-up: creator-specific default ACL gate

The later supplied PostgreSQL 17.11 audit reports broad schema-specific default ACLs owned by both `postgres` and `supabase_admin`. The session is `postgres`, non-superuser, `CREATEROLE=true`, and has no `MEMBER`/`USAGE`/`SET` membership in `supabase_admin`; no direct membership edge was found. This does not prove authority to alter defaults owned by `supabase_admin`.

Migration 006 changes defaults only for `postgres`; it does not attempt to alter `supabase_admin`. Its current local source must fail before ACL mutation while browser/PUBLIC defaults from `supabase_admin` remain risky or evidence cannot be verified. Remediation of `supabase_admin` is a separate administrator/creator-authorized step. `MAINTAIN` is a PostgreSQL 17 privilege; preflight/runtime checks use the 17+ gate. No live database change or query was performed for this follow-up.

## Manual `fn_task_progress(uuid)` review

The cutover guide's read-only query returns the exact signature, owner and owner role flags, `prosecdef`, `proconfig`/search path, ACL, and definition using `pg_catalog`. It does not call the function. Administrator review should confirm:

- The exact UUID signature exists and the owner is expected and controlled.
- `prosecdef=false` unless an elevated security-definer design is explicitly justified. A security-definer function owned by a role with `BYPASSRLS` or superuser rights is a significant blocker until reviewed.
- Any search path is fixed to trusted schemas, with `pg_temp` last if used; function references should be schema-qualified, and dynamic SQL should be absent or safely parameterized.
- The body has only expected reads/side effects and scopes results appropriately.
- EXECUTE is limited to the intended backend/service consumers, with no `PUBLIC`, `anon`, or `authenticated` execution.

No live definition or ACL was inspected in this local-only phase.

## Verification results

PHP runtime used: XAMPP PHP 8.2.12.

| Check | PASS | FAIL | Result |
|---|---:|---:|---|
| PHP lint: `scripts/verify_fairshare_runtime_role.php` | 1 | 0 | Pass |
| PHP lint: `config/db.php` | 1 | 0 | Pass |
| `tests/GitHubAccountLinkingTest.php` | 29 | 0 | Pass; uses fake transports/repository callbacks |
| `tests/WeiContributionEngineTest.php` | 60 | 0 | Pass |
| `tests/test_smart_assignment_helpers.php` | 11 | 0 | Pass; local helper checks |
| **Unit test total** | **100** | **0** | **Pass** |

`tests/comprehensive_integration_test.php` was not run because it opens a database connection. The runtime verifier was also not run for the same reason. No test executed migration SQL or made a Google/GitHub network request.

## Remaining blockers

- Administrator approval is still required for the global `PUBLIC EXECUTE` default change across all schemas.
- `fn_task_progress(uuid)` definition, owner, `prosecdef`, `proconfig/search_path`, and ACL have not been inspected in the deployed catalog.
- Migration 005 remains unapplied per the supplied audit. Migration 006 requires all four GitHub tables and therefore cannot pass its preflight until the manual deployment prerequisites are completed.
- PostgreSQL server version, live default ACL scope, and any undocumented external Data API consumers remain unverified.
- Runtime role verification and application smoke checks must occur later, in the separately authorized deployment phase.

## Safety confirmation

- `.env` files: not opened, read, copied, or changed.
- Supabase/PostgreSQL: no connection and no query.
- Migration 005/006: not executed; migration 006 SQL unchanged in this follow-up.
- Database roles/passwords/ACLs/RLS/data: unchanged.
- Google integration, WEI formula/function, telemetry history, local backup/data: unchanged.
