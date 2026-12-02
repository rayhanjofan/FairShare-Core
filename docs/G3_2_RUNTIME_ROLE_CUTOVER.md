# G3.2 — Safe PHP Runtime Role Cutover

This is a manual deployment guide. No password is stored in this document, SQL migration, source code, or Git.

## 1. Set the `fairshare_app` password safely

1. Generate a unique high-entropy password and store it in the team's approved password manager/secret store.
2. Have an authorized database administrator set it for the existing `fairshare_app` role through a protected administrative connection. With `psql`, the interactive `\password fairshare_app` command avoids putting the cleartext password in SQL command history. Use the platform's approved equivalent if `psql` is unavailable. See [PostgreSQL psql password command](https://www.postgresql.org/docs/current/app-psql.html).
3. Do not place the password in migration SQL, a command-line argument, a shell transcript, a chat, a ticket, or a Git-tracked file. Do not send the password to the application client/browser.
4. Keep the prior runtime credential in the approved secret store until cutover verification is complete. This project phase does not change the role password.

## 2. Keep credentials out of Git

- Put runtime values in the private `data/.env` file (or provide that file through the deployment's secret-management process); do not place values in PHP, SQL, docs, tests, or `.env.example`.
- Create a local file from the template with `Copy-Item data/.env.example data/.env`; do not overwrite an existing private file.
- Confirm the chosen private file is ignored by Git and is not already tracked (`git check-ignore -v <private-config-path>` and `git ls-files -- <private-config-path>`). If the actual secret file is tracked, stop and remove it from version control using the team's secret-remediation procedure; deleting a local file alone does not remove committed history.
- Review `git status --short` and `git diff --cached` before commit. Do not stage actual `.env` files.
- Current configuration standardization uses `data/.env` as the only runtime environment source. Both the PDO connection loader and `app_env()` use the shared loader in `config/environment.php`; root `.env` and `config/.env` are not fallback sources. See [ENV_CONFIGURATION_AUDIT.md](ENV_CONFIGURATION_AUDIT.md) for the local audit and migration notes.

## 3. Apply migration, then update the runtime configuration

1. Apply migration 005 once after checking it has not been applied. Migration 006 requires all four GitHub tables from 005.
2. Before approving migration 006, review the cross-schema impact of its global `PUBLIC EXECUTE` default revoke below and resolve every `postgres` default-ACL blocker. The migration does not alter Supabase-managed defaults owned by `supabase_admin`; it inventories actual objects owned by that role in `public` and stops if any are present or the inventory cannot be verified. Do not connect PHP as `fairshare_app` until the migration commits successfully.
3. In the private runtime config, set:

   ```ini
   DB_USER=fairshare_app
   DB_PASSWORD=<value from the approved secret store>
   DB_HOST=<existing database host>
   DB_PORT=<existing database port>
   DB_DATABASE=<existing database name>
   DB_SSLMODE=require
   ```

   `DB_DATABASE` takes precedence when present; `DB_NAME` is used only when `DB_DATABASE` is absent. If both are absent, the code defaults to `postgres`. `DB_SSLMODE` accepts `disable`, `allow`, `prefer`, `require`, `verify-ca`, or `verify-full`; an absent or empty value defaults to `require`. Do not weaken this default to troubleshoot a role/password issue.

4. Restart PHP/Apache if the deployment caches configuration, then run `C:\xampp\php\php.exe scripts\verify_fairshare_runtime_role.php` locally on the configured host. The script calls `require_db()`, opens a read-only transaction, and prints role/catalog metadata only; it does not display configuration values.

## 4. If the connection fails

1. Restore the previously working `DB_USER` and its matching `DB_PASSWORD` from the protected secret store; do not copy secrets into this repository or a command transcript.
2. Restore the previous private-file values for host, port, database, or SSL mode only if those values were changed during cutover. This phase does not require changing them.
3. Restart PHP/Apache and verify the prior connection using the deployment's approved health check.
4. Keep migration 006's committed security state under review. If the app cannot recover with the previous runtime, restore ACL/RLS/default-ACL/view settings from the administrator-only pre-migration snapshot as described in `G3_2_DATABASE_SECURITY_REMEDIATION.md`. Do not grant broad browser access as a troubleshooting shortcut.

## 5. Verify the effective role

Run:

```powershell
C:\xampp\php\php.exe scripts\verify_fairshare_runtime_role.php
```

Review that:

- `current_user` is `fairshare_app`, with `SUPERUSER=false` and `BYPASSRLS=false`.
- `fairshare_app` has no role memberships, has `CONNECT`, and has `public.USAGE`.
- Required table/view/function grants match the migration's source-audited matrix.
- RLS and the backend-only policy exist on selected tables, including all four GitHub tables.
- `anon` and `authenticated` lack direct SELECT on private tables/views and EXECUTE on the two PHP-called analytics functions.
- The script exits nonzero if it reports any FAIL or WARNING. A runtime-role mismatch, missing required GitHub table, missing view, or `security_invoker=false` is a deployment blocker.

The script is read-only and does not create or modify database objects or rows. Do not run it against Supabase during this preparation phase; deployment operators may run it after the manual migration and config switch are authorized.

## Manual catalog review: `fn_task_progress(uuid)`

Run this SELECT-only query from an authorized, read-only administrative session. It inspects the exact overload and does **not** call the function. Keep the output in the restricted DBA review channel; do not paste the function body into a public issue or report without checking it for embedded secrets.

```sql
SELECT
    p.oid::regprocedure AS signature,
    pg_catalog.pg_get_userbyid(p.proowner) AS owner,
    owner_role.rolsuper AS owner_is_superuser,
    owner_role.rolbypassrls AS owner_bypasses_rls,
    p.prosecdef AS security_definer,
    p.proconfig,
    COALESCE(
        (
            SELECT setting
            FROM unnest(COALESCE(p.proconfig, ARRAY[]::text[])) AS cfg(setting)
            WHERE setting LIKE 'search_path=%'
            LIMIT 1
        ),
        '<not set>'
    ) AS search_path_setting,
    p.proacl AS function_acl,
    pg_catalog.pg_get_functiondef(p.oid) AS function_definition
FROM pg_catalog.pg_proc p
JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
JOIN pg_catalog.pg_roles owner_role ON owner_role.oid = p.proowner
WHERE n.nspname = 'public'
  AND p.oid = pg_catalog.to_regprocedure('public.fn_task_progress(uuid)');
```

Review these indicators before deployment:

- Zero rows means the expected UUID signature is absent; stop and reconcile the PHP call and deployed function signature.
- `security_definer=false` is the expected lower-risk mode for an analytics helper. If it is `true`, treat that as a blocker until the administrator confirms the elevated owner is intentional and has no unnecessary superuser/RLS-bypass rights.
- `search_path_setting` should be explicit and restricted to trusted schemas, with `pg_temp` last if included. A missing setting uses the caller's search path. Fully qualified object names and no unsafe dynamic SQL reduce name-shadowing and injection risk.
- Review the body for table scope, argument handling, dynamic SQL, side effects, and any access broader than the requested group. Do not run the function as part of this inspection.
- Confirm the ACL grants EXECUTE only to the roles that need it (`fairshare_app` and any separately approved service consumer); `PUBLIC`, `anon`, and `authenticated` should not have it.

## Administrator approval: global function EXECUTE default

Migration 006 currently contains:

```sql
ALTER DEFAULT PRIVILEGES FOR ROLE postgres
    REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
```

This changes the default for **future functions created by `postgres` in every schema of the current database**, not only `public`. Existing function ACLs are not revoked by this statement. Functions created by another role, including `supabase_admin`, are outside its scope. Future functions in any schema will no longer be executable by all roles through the default `PUBLIC` grant unless their creator assigns explicit grants. The migration preserves `service_role`'s effective defaults, but it cannot infer other consumers' requirements.

### Supabase-managed `supabase_admin` defaults and public objects

The supplied Supabase evidence says `supabase_admin` defaults are internal, cannot be changed by `postgres`, and apply only to objects created by `supabase_admin`. The PostgreSQL 17.11 session is non-superuser `postgres`, has no membership/USAGE/SET path to `supabase_admin`, and is not treated as authorized to change those defaults. Migration 006 deliberately does not attempt `ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin`.

The audit supplied for this change reports no extensions in `public` and no `public` objects owned by `supabase_admin`. Migration and preflight now gate on actual ownership: an empty inventory is `SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS`; any owned table, view, materialized view, sequence, foreign table, or routine is a BLOCKER requiring extension/admin review, with extension association shown when catalog metadata provides it. Catalog/role evidence unavailable is NOT VERIFIED and stops the migration. Do not grant role membership or SUPERUSER as a workaround. Keep new relocatable extensions in schema `extensions`, after confirming that schema is controlled by a trusted owner; never automatically move or remove an existing/non-relocatable extension. Repeat the ownership review whenever an extension is enabled, moved, or upgraded.

`MAINTAIN` has been available since PostgreSQL 17. The migration/runtime gate and supplemental preflight use `server_version_num >= 170000`; PostgreSQL 15–16 must skip that supplemental privilege query.

Before an administrator approves this global change, inventory all schemas and consumers that use functions created as `postgres`, including Supabase-managed schemas, extension schemas, application schemas, RPC/Data API callers, jobs, and external clients. Review global and schema-specific default ACLs, the function-creation role used by each deployment process, and the required EXECUTE grants. Do not assume `public` is the only affected schema. Record the inventory and explicit administrator approval with the deployment review.

These read-only catalog queries can support that review. They inspect metadata only; they do not call stored functions.

```sql
SELECT
    CASE WHEN d.defaclnamespace = 0 THEN '<global>' ELSE n.nspname END AS default_scope,
    CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE grantee_role.rolname END AS grantee,
    a.privilege_type,
    a.is_grantable
FROM pg_catalog.pg_default_acl d
JOIN pg_catalog.pg_roles creator ON creator.oid = d.defaclrole
CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
LEFT JOIN pg_catalog.pg_roles grantee_role ON grantee_role.oid = a.grantee
LEFT JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace
WHERE creator.rolname = 'postgres'
  AND d.defaclobjtype = 'f'
ORDER BY default_scope, grantee, a.privilege_type;
```

An absent global function ACL row does not mean there is no default; PostgreSQL's built-in default grants EXECUTE to `PUBLIC`. A schema-specific ACL adds to the global default and cannot subtract from it.

```sql
SELECT
    n.nspname AS schema_name,
    p.oid::regprocedure AS signature,
    pg_catalog.pg_get_userbyid(p.proowner) AS owner,
    p.prosecdef AS security_definer,
    p.proconfig,
    p.proacl
FROM pg_catalog.pg_proc p
JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
WHERE p.proowner = (SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'postgres')
ORDER BY n.nspname, signature;
```

The second query inventories existing postgres-owned functions; it cannot predict future creations or identify every caller. Combine it with deployment/migration ownership records, PostgREST/Data API configuration, job definitions, extension documentation, and consumer-owner confirmation. The global revoke changes defaults for future functions, not the ACLs of the listed existing functions.

If cross-schema effects are not approved, do not apply migration 006 as currently drafted. A narrower operational alternative is to defer the global statement and make each FairShare function migration explicitly revoke `PUBLIC`/browser EXECUTE and grant only its intended roles after creation; this does not neutralize PostgreSQL's default for other `postgres`-created functions. Another option is a separately reviewed dedicated creator role with its own default ACLs. Either alternative requires a reviewed migration change and does not authorize editing the SQL during this local-only phase.

### Supabase Storage Default ACL Baseline Exception (Schema `storage`)

Live preflight on PostgreSQL 17.11 confirmed that creator role `postgres` holds Supabase-managed default ACLs in schema `storage` matching the upstream Supabase Storage init script (`postgres`, `anon`, `authenticated`, `service_role` for TABLES/VIEWS including `MAINTAIN` on PostgreSQL 17+, SEQUENCES, and FUNCTIONS/ROUTINES, with no `PUBLIC` grant and no `GRANT OPTION`). Migration 006 preserves these `storage` defaults unchanged under a strict baseline gate (`SUPABASE_MANAGED_STORAGE_BASELINE: PASS` when exact, `BLOCKER` on any extra grantee, `PUBLIC` grant, `GRANT OPTION`, or disallowed privilege, and `NOT VERIFIED` if catalog reads fail). Other non-public schemas are never exempted automatically, and this `storage` baseline must be re-verified after any Supabase configuration change or platform upgrade.
