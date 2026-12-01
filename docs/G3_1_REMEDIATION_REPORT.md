# FairShare G3.1 — Security & Database Remediation Report

> Historical snapshot: the environment lookup priority described below was the state at the end of G3.1. G3.2.2 supersedes it; current PHP runtime configuration reads only `data/.env`. See [ENV_CONFIGURATION_AUDIT.md](ENV_CONFIGURATION_AUDIT.md).

## Status

**APPROVED WITH CONDITIONS — NOT READY FOR MIGRATION OR LIVE ACCOUNT LINKING.**

The local code-level remediations below are implemented and tested. Database access control remains a deployment blocker because the effective PostgreSQL role used by the PHP runtime cannot be confirmed without inspecting the environment configuration or making a live database connection. Neither was done in this phase.

## Changes in this package

1. `includes/bootstrap.php`
   - Environment lookup now checks the ordered candidate files for the requested key, rather than stopping at the first existing `.env` file.
   - Priority remains `config/.env`, root `.env`, then `data/.env`; the first file containing the requested key wins.
   - This prevents an unrelated earlier `.env` file from masking GitHub App variables placed in `data/.env`.

2. `integrations/github/github_service.php`
   - Rejects integer GitHub IDs that are zero or negative.
   - Preserves JSON integers outside PHP's native integer range as strings with `JSON_BIGINT_AS_STRING`, then validates them against PostgreSQL signed `BIGINT` maximum using decimal-string comparison.
   - Rejects float, exponent, decimal, signed, and non-digit ID values.
   - Existing callback flow consumes one-time OAuth state before calling the configuration loader.
   - Existing account mapping and `users.github_username` update are already wrapped in one transaction by the shared linking service.
   - Both disconnect entry points already use the same soft-disconnect service.

3. `tests/GitHubAccountLinkingTest.php`
   - Adds tests for environment-file lookup priority/fallback.
   - Adds integer zero/negative, float, maximum integer, and oversized JSON ID tests.
   - Retains fake-repository behavioral coverage for reconnect, duplicate identity, rollback, disconnect, state consumption, and token non-persistence.

4. `database/migrations/005_github_app_integration.sql`
   - The catalog guard reuses an equivalent valid, non-partial, non-expression unique index on `(id, task_type)`, including indexes that have additional included columns.
   - Adds an explicit security gate comment: no RLS policy or GRANT is guessed until the PHP runtime database role is verified.

## Review findings

### Database idempotence

The `tasks(id, task_type)` unique-key guard is catalog-based and will not add a duplicate equivalent unique index/constraint. The remainder of migration 005 is still a one-time migration (the `CREATE TABLE` statements are not made rerunnable); do not treat the entire migration file as repeat-safe.

### RLS and grants — BLOCKER

- `config/db.php` reads the runtime database username from the configured `DB_USER` value.
- The permission SQL files mention a role named `fairshare_app`, but that does not prove that the PHP runtime actually connects as that role.
- The `.env` files were not opened, and no connection was made to Supabase. Therefore the active role and its RLS-bypass/ownership properties remain unknown.
- No broad grant or RLS policy was added. Guessing a role could either expose the four GitHub tables or lock the PHP backend out.
- Before applying migration 005 or deploying the account-linking UI, verify the effective role used by the PHP connection through an explicitly approved, read-only check. Then define least-privilege grants and the RLS strategy for all four GitHub tables.

### OAuth, linking, and disconnect

- Callback processing consumes state before configuration loading and does not exchange a code if state validation fails.
- Linking persists the GitHub mapping and legacy profile username in the same PDO transaction; a unique GitHub ID collision is translated to a safe application error.
- Disconnect is soft: it sets `disconnected_at` and clears the profile username; it does not delete telemetry or repository/sync history.
- The account-linking test uses fake callbacks/repositories; it is not a live PostgreSQL persistence or concurrency test.

## Local verification

Environment available in this execution: PHP CLI **8.4.24**, not the user's XAMPP PHP 8.2 runtime.

- PHP lint: `includes/bootstrap.php`, `integrations/github/github_service.php`, `integrations/github/connect.php`, `integrations/github/callback.php`, `integrations/github/disconnect.php`, `pages/settings/integrations.php`, and `tests/GitHubAccountLinkingTest.php` — all passed.
- `tests/GitHubAccountLinkingTest.php` — **29 PASS, 0 FAIL**.
- `tests/test_smart_assignment_helpers.php` — **11 PASS, 0 FAIL**.
- `tests/WeiContributionEngineTest.php` — **60 PASS, 0 FAIL**.
- `tests/ui_ux_navigation_test.php` could not complete in this runtime because the available PHP CLI does not have `mbstring` (`mb_strtoupper()` is unavailable). This is an environment limitation; rerun using XAMPP PHP where the project normally runs.
- `git diff --check` against the uploaded ZIP baseline — clean.

## Scope / safety confirmation

- Migration 005 was not executed.
- No Supabase connection was made.
- No GitHub API call was made.
- No `.env` file was opened or copied into this output package.
- No telemetry, users, WEI functions, Google integration, or existing database data was modified.
- The uploaded ZIP was left untouched; this package is a separate working copy.

## Required next step

Confirm the effective runtime database role without sharing any password or secret. After that, prepare a narrowly scoped access-control migration for `github_user_accounts`, `github_app_installations`, `github_repositories`, and `github_sync_state`. Only then should migration 005 and GitHub account linking be considered for deployment.
