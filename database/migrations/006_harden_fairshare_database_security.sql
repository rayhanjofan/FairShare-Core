-- FairShare G3.2: least-privilege backend access and browser-data hardening.
-- Review and apply manually only after migration 005 and all preflight checks pass.
-- This migration never changes application rows, schema definitions, or WEI logic.

BEGIN;

-- Fail before changing anything if the expected roles, objects, runtime functions,
-- ownership, or PostgreSQL feature level are not present.
DO $preflight$
DECLARE
    app_oid OID := to_regrole('fairshare_app');
    postgres_oid OID := to_regrole('postgres');
    service_oid OID := to_regrole('service_role');
    anon_oid OID := to_regrole('anon');
    authenticated_oid OID := to_regrole('authenticated');
    rel_name TEXT;
    rel_oid OID;
    rel_kind "char";
    owner_oid OID;
    function_oid OID;
    app_can_login BOOLEAN;
    app_superuser BOOLEAN;
    app_bypassrls BOOLEAN;
    app_createdb BOOLEAN;
    app_createrole BOOLEAN;
    app_replication BOOLEAN;
    app_has_membership BOOLEAN;
    current_is_superuser BOOLEAN;
    global_browser_acl BOOLEAN;
    target_tables TEXT[] := ARRAY[
        'users', 'groups', 'group_members', 'tasks', 'telemetry_logs',
        'notifications', 'otp_codes', 'user_integrations',
        'github_user_accounts', 'github_app_installations',
        'github_repositories', 'github_sync_state'
    ];
    target_views TEXT[] := ARRAY[
        'v_class_overview', 'v_task_activity_summary', 'v_team_contribution_summary'
    ];
BEGIN
    IF app_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: role fairshare_app does not exist';
    END IF;
    IF postgres_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: role postgres does not exist';
    END IF;
    IF service_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: Supabase role service_role does not exist; current service-role access cannot be preserved safely';
    END IF;
    IF anon_oid IS NULL OR authenticated_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: expected Supabase roles anon and authenticated';
    END IF;

    SELECT rolcanlogin, rolsuper, rolbypassrls, rolcreatedb, rolcreaterole, rolreplication
      INTO app_can_login, app_superuser, app_bypassrls, app_createdb, app_createrole, app_replication
    FROM pg_catalog.pg_roles
    WHERE oid = app_oid;

    IF app_can_login IS DISTINCT FROM TRUE
       OR app_superuser IS DISTINCT FROM FALSE
       OR app_bypassrls IS DISTINCT FROM FALSE
       OR app_createdb IS DISTINCT FROM FALSE
       OR app_createrole IS DISTINCT FROM FALSE
       OR app_replication IS DISTINCT FROM FALSE THEN
        RAISE EXCEPTION 'Preflight failed: fairshare_app must LOGIN and must not be SUPERUSER, BYPASSRLS, CREATEDB, CREATEROLE, or REPLICATION';
    END IF;

    SELECT EXISTS (
        SELECT 1 FROM pg_catalog.pg_auth_members WHERE member = app_oid
    ) INTO app_has_membership;
    IF app_has_membership THEN
        RAISE EXCEPTION 'Preflight failed: fairshare_app has role memberships; review and remove privilege-escalating memberships manually';
    END IF;

    IF pg_catalog.pg_has_role('service_role', 'anon', 'MEMBER')
       OR pg_catalog.pg_has_role('service_role', 'authenticated', 'MEMBER')
       OR pg_catalog.pg_has_role('service_role', 'fairshare_app', 'MEMBER') THEN
        RAISE EXCEPTION 'Preflight failed: service_role inherits from a role whose ACL is being narrowed; review membership before migration 006';
    END IF;

    SELECT rolsuper INTO current_is_superuser
    FROM pg_catalog.pg_roles
    WHERE rolname = current_user;
    IF current_user <> 'postgres'
       AND current_is_superuser IS DISTINCT FROM TRUE
       AND NOT pg_catalog.pg_has_role(current_user, 'postgres', 'MEMBER') THEN
        RAISE EXCEPTION 'Preflight failed: run as postgres or a role authorized to manage postgres-owned objects and defaults';
    END IF;

    IF current_setting('server_version_num')::INTEGER < 150000 THEN
        RAISE EXCEPTION 'Preflight failed: PostgreSQL 15 or newer is required for security_invoker views';
    END IF;

    -- Migration 005 must already have created all four GitHub tables.
    FOREACH rel_name IN ARRAY target_tables LOOP
        rel_oid := to_regclass(format('public.%I', rel_name));
        IF rel_oid IS NULL THEN
            RAISE EXCEPTION 'Preflight failed: public.% is missing; apply and verify migration 005 first', rel_name;
        END IF;

        SELECT relowner, relkind INTO owner_oid, rel_kind
        FROM pg_catalog.pg_class
        WHERE oid = rel_oid;
        IF rel_kind NOT IN ('r', 'p') THEN
            RAISE EXCEPTION 'Preflight failed: public.% is not a table', rel_name;
        END IF;
        IF owner_oid <> postgres_oid THEN
            RAISE EXCEPTION 'Preflight failed: public.% is not owned by postgres; review ownership before migration 006', rel_name;
        END IF;
    END LOOP;

    FOREACH rel_name IN ARRAY target_views LOOP
        rel_oid := to_regclass(format('public.%I', rel_name));
        IF rel_oid IS NULL THEN
            RAISE EXCEPTION 'Preflight failed: required analytics view public.% is missing', rel_name;
        END IF;

        SELECT relkind, relowner INTO rel_kind, owner_oid
        FROM pg_catalog.pg_class
        WHERE oid = rel_oid;
        IF rel_kind <> 'v' THEN
            RAISE EXCEPTION 'Preflight failed: public.% is not a regular view', rel_name;
        END IF;
        IF owner_oid <> postgres_oid THEN
            RAISE EXCEPTION 'Preflight failed: public.% is not owned by postgres; review ownership before migration 006', rel_name;
        END IF;
    END LOOP;

    function_oid := to_regprocedure('public.fn_group_wei_summary(uuid)');
    IF function_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: required function public.fn_group_wei_summary(uuid) is missing';
    END IF;
    IF (SELECT proowner FROM pg_catalog.pg_proc WHERE oid = function_oid) <> postgres_oid THEN
        RAISE EXCEPTION 'Preflight failed: public.fn_group_wei_summary(uuid) is not owned by postgres';
    END IF;

    function_oid := to_regprocedure('public.fn_task_progress(uuid)');
    IF function_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: required function public.fn_task_progress(uuid) is missing; verify its deployed signature';
    END IF;
    IF (SELECT proowner FROM pg_catalog.pg_proc WHERE oid = function_oid) <> postgres_oid THEN
        RAISE EXCEPTION 'Preflight failed: public.fn_task_progress(uuid) is not owned by postgres';
    END IF;

    -- Schema-level default REVOKE cannot cancel global TABLE/SEQUENCE ACL grants.
    -- Stop rather than alter privileges for other schemas outside this migration scope.
    SELECT EXISTS (
        SELECT 1
        FROM pg_catalog.pg_default_acl d
        CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
        WHERE d.defaclrole = postgres_oid
          AND d.defaclnamespace = 0
          AND d.defaclobjtype IN ('r', 'S')
          AND a.grantee IN (0, anon_oid, authenticated_oid, app_oid)
    ) INTO global_browser_acl;
    IF global_browser_acl THEN
        RAISE EXCEPTION 'Preflight failed: postgres has global PUBLIC/anon/authenticated/fairshare_app TABLE or SEQUENCE defaults; review scope before changing public-only defaults';
    END IF;

    -- Direct global anon/authenticated function defaults also affect non-public schemas.
    -- PUBLIC function execution is handled below because PostgreSQL otherwise grants it by default.
    SELECT EXISTS (
        SELECT 1
        FROM pg_catalog.pg_default_acl d
        CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
        WHERE d.defaclrole = postgres_oid
          AND d.defaclnamespace = 0
          AND d.defaclobjtype = 'f'
          AND a.grantee IN (anon_oid, authenticated_oid, app_oid)
    ) INTO global_browser_acl;
    IF global_browser_acl THEN
        RAISE EXCEPTION 'Preflight failed: postgres has global anon/authenticated/fairshare_app FUNCTION defaults; review scope before changing public-only defaults';
    END IF;

    -- Do not silently reuse a same-named policy with a different target or predicate.
    FOREACH rel_name IN ARRAY target_tables LOOP
        IF EXISTS (
            SELECT 1 FROM pg_catalog.pg_policies p
            WHERE p.schemaname = 'public'
              AND p.tablename = rel_name
              AND p.policyname = 'fairshare_app_backend_full_access'
              AND (
                  p.permissive IS DISTINCT FROM 'PERMISSIVE'
                  OR p.roles IS DISTINCT FROM ARRAY['fairshare_app']::NAME[]
                  OR p.cmd IS DISTINCT FROM 'ALL'
                  OR p.qual IS DISTINCT FROM 'true'
                  OR p.with_check IS DISTINCT FROM 'true'
              )
        ) THEN
            RAISE EXCEPTION 'Preflight failed: policy name collision on public.%; review existing policy manually', rel_name;
        END IF;

        IF EXISTS (
            SELECT 1
            FROM pg_catalog.pg_policies p
            CROSS JOIN LATERAL unnest(p.roles) AS policy_role(role_name)
            LEFT JOIN pg_catalog.pg_roles assigned_role ON assigned_role.rolname = policy_role.role_name
            WHERE p.schemaname = 'public'
              AND p.tablename = rel_name
              AND p.permissive = 'RESTRICTIVE'
              AND (
                  policy_role.role_name = 'public'
                  OR (app_oid IS NOT NULL AND assigned_role.oid IS NOT NULL
                      AND pg_catalog.pg_has_role(app_oid, assigned_role.oid, 'MEMBER'))
              )
        ) THEN
            RAISE EXCEPTION 'Preflight BLOCKER: restrictive policy applies to fairshare_app on public.%; administrator review required', rel_name;
        END IF;
    END LOOP;
END
$preflight$;

-- If service_role currently gets an ACL only through PUBLIC on a FairShare object,
-- materialize that same effective privilege as a direct grant before PUBLIC is revoked.
-- This preserves access without increasing the role's effective privileges.
DO $preserve_service_role$
DECLARE
    rel_name TEXT;
    privilege_name TEXT;
    public_grant_option BOOLEAN;
    column_privilege RECORD;
    function_name TEXT;
    function_grant_option BOOLEAN;
    relation_privileges TEXT[] := ARRAY[
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'
    ];
    target_objects TEXT[] := ARRAY[
        'users', 'groups', 'group_members', 'tasks', 'telemetry_logs',
        'notifications', 'otp_codes', 'user_integrations',
        'github_user_accounts', 'github_app_installations',
        'github_repositories', 'github_sync_state',
        'v_class_overview', 'v_task_activity_summary', 'v_team_contribution_summary'
    ];
BEGIN
    IF current_setting('server_version_num')::INTEGER >= 180000 THEN
        relation_privileges := array_append(relation_privileges, 'MAINTAIN');
    END IF;

    FOREACH rel_name IN ARRAY target_objects LOOP
        FOREACH privilege_name IN ARRAY relation_privileges LOOP
            IF has_table_privilege('service_role', format('public.%I', rel_name), privilege_name)
               AND EXISTS (
                   SELECT 1
                   FROM pg_catalog.pg_class c
                   JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                   CROSS JOIN LATERAL pg_catalog.aclexplode(c.relacl) a
                   WHERE n.nspname = 'public'
                     AND c.relname = rel_name
                     AND a.grantee = 0
                     AND a.privilege_type = privilege_name
               ) THEN
                SELECT COALESCE(bool_or(a.is_grantable), false)
                INTO public_grant_option
                FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                CROSS JOIN LATERAL pg_catalog.aclexplode(c.relacl) a
                WHERE n.nspname = 'public'
                  AND c.relname = rel_name
                  AND a.grantee = 0
                  AND a.privilege_type = privilege_name;

                EXECUTE format(
                    'GRANT %s ON TABLE %I.%I TO %I%s',
                    privilege_name,
                    'public',
                    rel_name,
                    'service_role',
                    CASE WHEN public_grant_option THEN ' WITH GRANT OPTION' ELSE '' END
                );
            END IF;
        END LOOP;

        -- REVOKE on a table also removes matching column ACLs. Preserve only
        -- explicit PUBLIC column grants that service_role currently receives,
        -- using the same column and privilege. PUBLIC grant options are retained
        -- only when present on that exact column privilege.
        FOR column_privilege IN
            SELECT a.attname AS column_name,
                   acl.privilege_type,
                   bool_or(acl.is_grantable) AS is_grantable
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
            CROSS JOIN LATERAL pg_catalog.aclexplode(a.attacl) acl
            WHERE n.nspname = 'public'
              AND c.relname = rel_name
              AND a.attnum > 0
              AND NOT a.attisdropped
              AND acl.grantee = 0
              AND acl.privilege_type IN ('SELECT', 'INSERT', 'UPDATE', 'REFERENCES')
              AND pg_catalog.has_column_privilege(
                    'service_role', c.oid, a.attname, acl.privilege_type
                  )
            GROUP BY a.attname, acl.privilege_type
        LOOP
            EXECUTE format(
                'GRANT %s (%I) ON TABLE %I.%I TO %I%s',
                column_privilege.privilege_type,
                column_privilege.column_name,
                'public',
                rel_name,
                'service_role',
                CASE WHEN column_privilege.is_grantable THEN ' WITH GRANT OPTION' ELSE '' END
            );
        END LOOP;
    END LOOP;

    FOREACH function_name IN ARRAY ARRAY[
        'fn_group_wei_summary',
        'fn_task_progress'
    ] LOOP
        IF has_function_privilege(
            'service_role', format('public.%I(uuid)', function_name), 'EXECUTE'
        ) AND EXISTS (
            SELECT 1
            FROM pg_catalog.pg_proc p
            CROSS JOIN LATERAL pg_catalog.aclexplode(
                COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner))
            ) a
            WHERE p.oid = to_regprocedure(format('public.%I(uuid)', function_name))
              AND a.grantee = 0
              AND a.privilege_type = 'EXECUTE'
        ) THEN
            SELECT EXISTS (
                SELECT 1
                FROM pg_catalog.pg_proc p
                CROSS JOIN LATERAL pg_catalog.aclexplode(
                    COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner))
                ) a
                WHERE p.oid = to_regprocedure(format('public.%I(uuid)', function_name))
                  AND a.grantee = 0
                  AND a.privilege_type = 'EXECUTE'
                  AND a.is_grantable
            ) INTO function_grant_option;

            EXECUTE format(
                'GRANT EXECUTE ON FUNCTION %I.%I(uuid) TO %I%s',
                'public',
                function_name,
                'service_role',
                CASE WHEN function_grant_option THEN ' WITH GRANT OPTION' ELSE '' END
            );
        END IF;
    END LOOP;
END
$preserve_service_role$;

-- Remove browser-facing table/view ACLs only from FairShare private objects.
-- A prior PUBLIC-derived service_role grant was materialized above; its effective access is preserved.
REVOKE ALL PRIVILEGES ON TABLE
    public.users,
    public.groups,
    public.group_members,
    public.tasks,
    public.telemetry_logs,
    public.notifications,
    public.otp_codes,
    public.user_integrations,
    public.github_user_accounts,
    public.github_app_installations,
    public.github_repositories,
    public.github_sync_state,
    public.v_class_overview,
    public.v_task_activity_summary,
    public.v_team_contribution_summary
FROM PUBLIC, anon, authenticated;

-- Reset the audited table-level grants for fairshare_app, then add only operations
-- observed in PHP source. The three GitHub installation/sync tables are not yet used
-- by PHP and intentionally receive no table ACL until their backend code is implemented.
REVOKE ALL PRIVILEGES ON TABLE
    public.users,
    public.groups,
    public.group_members,
    public.tasks,
    public.telemetry_logs,
    public.notifications,
    public.otp_codes,
    public.user_integrations,
    public.github_user_accounts,
    public.github_app_installations,
    public.github_repositories,
    public.github_sync_state
FROM fairshare_app;

GRANT SELECT, INSERT, UPDATE ON TABLE public.users TO fairshare_app;
GRANT SELECT, INSERT ON TABLE public.groups TO fairshare_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.group_members TO fairshare_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.tasks TO fairshare_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.telemetry_logs TO fairshare_app;
GRANT SELECT, INSERT, UPDATE ON TABLE public.notifications TO fairshare_app;
GRANT SELECT, INSERT, UPDATE ON TABLE public.otp_codes TO fairshare_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.user_integrations TO fairshare_app;
GRANT SELECT, INSERT, UPDATE ON TABLE public.github_user_accounts TO fairshare_app;

REVOKE ALL PRIVILEGES ON TABLE
    public.v_class_overview,
    public.v_task_activity_summary,
    public.v_team_contribution_summary
FROM fairshare_app;
GRANT SELECT ON TABLE
    public.v_class_overview,
    public.v_task_activity_summary,
    public.v_team_contribution_summary
TO fairshare_app;

-- PHP calls exactly these UUID functions. Prevent public/REST invocation and grant
-- execution to the trusted PHP backend role only; do not alter either function body.
REVOKE ALL PRIVILEGES ON FUNCTION public.fn_group_wei_summary(uuid)
    FROM PUBLIC, anon, authenticated, fairshare_app;
REVOKE ALL PRIVILEGES ON FUNCTION public.fn_task_progress(uuid)
    FROM PUBLIC, anon, authenticated, fairshare_app;
GRANT EXECUTE ON FUNCTION public.fn_group_wei_summary(uuid) TO fairshare_app;
GRANT EXECUTE ON FUNCTION public.fn_task_progress(uuid) TO fairshare_app;

DO $database_connect$
BEGIN
    IF NOT has_database_privilege('fairshare_app', current_database(), 'CONNECT') THEN
        EXECUTE format('GRANT CONNECT ON DATABASE %I TO fairshare_app', current_database());
    END IF;
END
$database_connect$;
GRANT USAGE ON SCHEMA public TO fairshare_app;

-- Future public tables/sequences created by postgres must not be exposed to browser roles.
-- No blanket future DML is granted to fairshare_app; later migrations must add explicit grants.
-- Run future FairShare schema migrations as the audited postgres creator role, not supabase_admin.
-- Defaults owned by supabase_admin are intentionally outside this migration's scope.
-- PostgreSQL's default PUBLIC EXECUTE on new functions is global, so a public-schema
-- REVOKE cannot override it. Remove that default for postgres-created functions in all
-- schemas. Preserve service_role's prior effective default only if PUBLIC previously
-- supplied it; this adds no effective access beyond the prior PostgreSQL default.
DO $preserve_service_role_defaults$
DECLARE
    postgres_oid OID := to_regrole('postgres');
    public_schema_oid OID := 'public'::regnamespace;
    global_function_acl ACLITEM[];
    global_public_execute BOOLEAN;
    global_public_execute_grantable BOOLEAN;
    default_object_type "char";
    privilege_name TEXT;
    target_kind TEXT;
    default_grant_option BOOLEAN;
BEGIN
    SELECT d.defaclacl INTO global_function_acl
    FROM pg_catalog.pg_default_acl d
    WHERE d.defaclrole = postgres_oid
      AND d.defaclnamespace = 0
      AND d.defaclobjtype = 'f';

    IF NOT FOUND THEN
        global_public_execute := TRUE;
        global_public_execute_grantable := FALSE;
    ELSE
        SELECT COALESCE(bool_or(a.privilege_type = 'EXECUTE'), false),
               COALESCE(bool_or(a.privilege_type = 'EXECUTE' AND a.is_grantable), false)
        INTO global_public_execute, global_public_execute_grantable
        FROM pg_catalog.aclexplode(global_function_acl) a
        WHERE a.grantee = 0;
    END IF;

    IF global_public_execute THEN
        EXECUTE format(
            'ALTER DEFAULT PRIVILEGES FOR ROLE postgres GRANT EXECUTE ON FUNCTIONS TO %I%s',
            'service_role',
            CASE WHEN global_public_execute_grantable THEN ' WITH GRANT OPTION' ELSE '' END
        );
    END IF;

    -- Materialize only schema-public defaults that service_role previously inherited
    -- from PUBLIC. This keeps its effective rights the same after PUBLIC is removed.
    FOR default_object_type, privilege_name, default_grant_option IN
        SELECT d.defaclobjtype, a.privilege_type, bool_or(a.is_grantable)
        FROM pg_catalog.pg_default_acl d
        CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
        WHERE d.defaclrole = postgres_oid
          AND d.defaclnamespace = public_schema_oid
          AND a.grantee = 0
        GROUP BY d.defaclobjtype, a.privilege_type
    LOOP
        IF default_object_type = 'r' THEN
            target_kind := 'TABLES';
        ELSIF default_object_type = 'S' THEN
            target_kind := 'SEQUENCES';
        ELSIF default_object_type = 'f' THEN
            target_kind := 'FUNCTIONS';
        ELSE
            CONTINUE;
        END IF;

        EXECUTE format(
            'ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public GRANT %s ON %s TO %I%s',
            privilege_name,
            target_kind,
            'service_role',
            CASE WHEN default_grant_option THEN ' WITH GRANT OPTION' ELSE '' END
        );
    END LOOP;
END
$preserve_service_role_defaults$;

-- Remove browser/backend defaults from future public objects after preserving any
-- service_role access it previously received through PUBLIC. No blanket future DML is
-- granted to fairshare_app; later migrations must add explicit grants.
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE ALL PRIVILEGES ON TABLES FROM PUBLIC, anon, authenticated, fairshare_app;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE ALL PRIVILEGES ON SEQUENCES FROM PUBLIC, anon, authenticated, fairshare_app;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE ALL PRIVILEGES ON FUNCTIONS FROM PUBLIC, anon, authenticated, fairshare_app;

-- Existing functions and service_role's effective grants are preserved.
ALTER DEFAULT PRIVILEGES FOR ROLE postgres
    REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;

-- SECURITY INVOKER makes each caller use its own base-table ACL/RLS for these views.
-- Only the view security option changes; SELECT definitions and WEI expressions remain intact.
ALTER VIEW public.v_class_overview SET (security_invoker = true);
ALTER VIEW public.v_task_activity_summary SET (security_invoker = true);
ALTER VIEW public.v_team_contribution_summary SET (security_invoker = true);

-- fairshare_app is a trusted backend role. Application authorization remains in PHP.
DO $policies$
DECLARE
    rel_name TEXT;
    target_tables TEXT[] := ARRAY[
        'users', 'groups', 'group_members', 'tasks', 'telemetry_logs',
        'notifications', 'otp_codes', 'user_integrations',
        'github_user_accounts', 'github_app_installations',
        'github_repositories', 'github_sync_state'
    ];
BEGIN
    FOREACH rel_name IN ARRAY target_tables LOOP
        IF EXISTS (
            SELECT 1 FROM pg_catalog.pg_policies p
            WHERE p.schemaname = 'public'
              AND p.tablename = rel_name
              AND p.policyname = 'fairshare_app_backend_full_access'
              AND (
                  p.permissive IS DISTINCT FROM 'PERMISSIVE'
                  OR p.roles IS DISTINCT FROM ARRAY['fairshare_app']::NAME[]
                  OR p.cmd IS DISTINCT FROM 'ALL'
                  OR p.qual IS DISTINCT FROM 'true'
                  OR p.with_check IS DISTINCT FROM 'true'
              )
        ) THEN
            RAISE EXCEPTION 'Policy blocker: fairshare_app_backend_full_access has an unexpected definition on public.%', rel_name;
        END IF;
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', rel_name);
        IF NOT EXISTS (
            SELECT 1 FROM pg_catalog.pg_policies p
            WHERE p.schemaname = 'public'
              AND p.tablename = rel_name
              AND p.policyname = 'fairshare_app_backend_full_access'
        ) THEN
            EXECUTE format(
                'CREATE POLICY fairshare_app_backend_full_access ON public.%I '
                'FOR ALL TO fairshare_app USING (true) WITH CHECK (true)',
                rel_name
            );
        END IF;
    END LOOP;
END
$policies$;

COMMIT;
