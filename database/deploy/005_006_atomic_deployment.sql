-- FairShare G3.2 Atomic Deployment Bundle (Migrations 005 + 006)
-- Generated from database/migrations/005_github_app_integration.sql and
-- database/migrations/006_harden_fairshare_database_security.sql.
-- Single atomic transaction: all statements roll back on any error.
BEGIN;

-- FairShare GitHub App identity, installation, repository mapping, and sync state.
-- Review and apply manually. No tokens or private keys are stored in PostgreSQL.
-- SECURITY GATE: this migration intentionally does not guess the PHP runtime DB role
-- and does not enable RLS or GRANT access for the four GitHub tables. Confirm the
-- effective role used by config/db.php first, then apply an explicit access-control
-- migration. Do not deploy the account-linking UI until that access policy is reviewed.

-- Composite FK discriminator guarantees repository mappings only point at GitHub tasks.
-- Reuse an equivalent unique constraint/index if one already exists, regardless of its name.
DO $$
DECLARE
    task_relid OID := 'public.tasks'::regclass;
    id_attnum SMALLINT;
    type_attnum SMALLINT;
    has_equivalent_unique BOOLEAN;
BEGIN
    SELECT attnum INTO id_attnum
    FROM pg_attribute
    WHERE attrelid = task_relid AND attname = 'id' AND NOT attisdropped;

    SELECT attnum INTO type_attnum
    FROM pg_attribute
    WHERE attrelid = task_relid AND attname = 'task_type' AND NOT attisdropped;

    IF id_attnum IS NULL OR type_attnum IS NULL THEN
        RAISE EXCEPTION 'Expected public.tasks(id, task_type) columns were not found';
    END IF;

    SELECT EXISTS (
        SELECT 1
        FROM pg_index i
        WHERE i.indrelid = task_relid
          AND i.indisunique
          AND i.indisvalid
          AND i.indpred IS NULL
          AND i.indexprs IS NULL
          AND i.indnkeyatts = 2
          AND i.indkey[0] = id_attnum
          AND i.indkey[1] = type_attnum
    ) INTO has_equivalent_unique;

    IF NOT has_equivalent_unique THEN
        ALTER TABLE public.tasks
            ADD CONSTRAINT uq_tasks_id_task_type UNIQUE (id, task_type);
    END IF;
END $$;

CREATE TABLE public.github_user_accounts (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id UUID NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    github_user_id BIGINT NOT NULL,
    github_login VARCHAR(100) NOT NULL,
    linked_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    disconnected_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_github_user_accounts_user UNIQUE (user_id),
    CONSTRAINT uq_github_user_accounts_github_id UNIQUE (github_user_id),
    CONSTRAINT chk_github_user_accounts_id_positive CHECK (github_user_id > 0)
);
CREATE INDEX idx_github_user_accounts_active
    ON public.github_user_accounts(user_id) WHERE disconnected_at IS NULL;

CREATE TABLE public.github_app_installations (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    github_installation_id BIGINT NOT NULL,
    account_type VARCHAR(20) NOT NULL,
    account_github_id BIGINT NOT NULL,
    account_login VARCHAR(100) NOT NULL,
    installed_by_user_id UUID REFERENCES public.users(id) ON DELETE SET NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    permissions JSONB NOT NULL DEFAULT '{}'::jsonb,
    suspended_at TIMESTAMPTZ,
    uninstalled_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_github_app_installations_id UNIQUE (github_installation_id),
    CONSTRAINT uq_github_app_installations_account UNIQUE (account_type, account_github_id),
    CONSTRAINT chk_github_installation_id_positive CHECK (github_installation_id > 0),
    CONSTRAINT chk_github_installation_account_id_positive CHECK (account_github_id > 0),
    CONSTRAINT chk_github_installation_account_type CHECK (account_type IN ('User', 'Organization')),
    CONSTRAINT chk_github_installation_status CHECK (status IN ('active', 'suspended', 'uninstalled', 'access_lost'))
);
CREATE INDEX idx_github_app_installations_status
    ON public.github_app_installations(status);

CREATE TABLE public.github_repositories (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    task_id UUID NOT NULL,
    task_type VARCHAR(20) NOT NULL DEFAULT 'github',
    installation_id UUID NOT NULL REFERENCES public.github_app_installations(id) ON DELETE RESTRICT,
    github_repository_id BIGINT NOT NULL,
    owner_github_id BIGINT NOT NULL,
    owner_login VARCHAR(100) NOT NULL,
    repository_name VARCHAR(100) NOT NULL,
    full_name VARCHAR(201) NOT NULL,
    private BOOLEAN NOT NULL,
    sync_from TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    verified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_github_repositories_github_task
        FOREIGN KEY (task_id, task_type) REFERENCES public.tasks(id, task_type) ON DELETE RESTRICT,
    CONSTRAINT uq_github_repositories_task UNIQUE (task_id),
    CONSTRAINT uq_github_repositories_github_id UNIQUE (github_repository_id),
    CONSTRAINT chk_github_repositories_task_type CHECK (task_type = 'github'),
    CONSTRAINT chk_github_repository_ids_positive CHECK (github_repository_id > 0 AND owner_github_id > 0),
    CONSTRAINT chk_github_repository_status CHECK (status IN ('active', 'access_lost', 'disabled'))
);
CREATE INDEX idx_github_repositories_installation_status
    ON public.github_repositories(installation_id, status);

CREATE TABLE public.github_sync_state (
    repository_id UUID PRIMARY KEY REFERENCES public.github_repositories(id) ON DELETE CASCADE,
    last_seen_head_sha VARCHAR(64),
    last_successful_sync_at TIMESTAMPTZ,
    sync_started_at TIMESTAMPTZ,
    overlap_window_seconds INTEGER NOT NULL DEFAULT 86400,
    sync_lock_token UUID,
    sync_locked_until TIMESTAMPTZ,
    sync_status VARCHAR(20) NOT NULL DEFAULT 'pending',
    retry_after TIMESTAMPTZ,
    error_code VARCHAR(80),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_github_sync_overlap_nonnegative CHECK (overlap_window_seconds >= 0),
    CONSTRAINT chk_github_sync_status CHECK (sync_status IN ('pending', 'running', 'synced', 'partial', 'error', 'access_lost')),
    CONSTRAINT chk_github_sync_lock_pair CHECK ((sync_lock_token IS NULL) = (sync_locked_until IS NULL))
);
CREATE INDEX idx_github_sync_retry ON public.github_sync_state(sync_status, retry_after);
CREATE INDEX idx_github_sync_lock_expiry ON public.github_sync_state(sync_locked_until)
    WHERE sync_lock_token IS NOT NULL;

-- FairShare G3.2: least-privilege backend access and browser-data hardening.
-- Review and apply manually only after migration 005 and all preflight checks pass.
-- This migration never changes application rows, schema definitions, or WEI logic.


-- Fail before changing anything if the expected roles, objects, runtime functions,
-- ownership, or PostgreSQL feature level are not present.
DO $preflight$
DECLARE
    app_oid OID := to_regrole('fairshare_app');
    postgres_oid OID := to_regrole('postgres');
    supabase_admin_oid OID := to_regrole('supabase_admin');
    public_schema_oid OID := to_regnamespace('public');
    storage_schema_oid OID := to_regnamespace('storage');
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
    app_inherit BOOLEAN;
    app_direct_outbound BOOLEAN;
    app_direct_inbound BOOLEAN;
    app_member_outbound BOOLEAN;
    app_member_inbound BOOLEAN;
    app_usage_outbound BOOLEAN;
    app_usage_inbound BOOLEAN;
    app_set_outbound BOOLEAN := FALSE;
    app_set_inbound BOOLEAN := FALSE;
    has_verified_postgres_admin_membership BOOLEAN := FALSE;
    anon_service_member BOOLEAN := FALSE;
    authenticated_service_member BOOLEAN := FALSE;
    anon_service_usage BOOLEAN := FALSE;
    authenticated_service_usage BOOLEAN := FALSE;
    anon_service_set BOOLEAN := FALSE;
    authenticated_service_set BOOLEAN := FALSE;
    current_is_superuser BOOLEAN;
    global_browser_acl BOOLEAN;
    supabase_admin_public_objects TEXT;
    storage_baseline_present BOOLEAN := FALSE;
    storage_baseline_mismatch BOOLEAN := FALSE;
    storage_mismatch_object_type TEXT;
    storage_mismatch_grantee TEXT;
    storage_mismatch_privilege TEXT;
    storage_mismatch_grantable BOOLEAN;
    postgres_other_schema_default_risk BOOLEAN;
    default_acl_scope TEXT;
    default_acl_object_type TEXT;
    default_acl_grantee TEXT;
    default_acl_privilege TEXT;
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
    IF public_schema_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: schema public does not exist; default ACL scope is NOT VERIFIED';
    END IF;
    IF service_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: Supabase role service_role does not exist; current service-role access cannot be preserved safely';
    END IF;
    IF anon_oid IS NULL OR authenticated_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: expected Supabase roles anon and authenticated';
    END IF;

    SELECT rolcanlogin, rolsuper, rolbypassrls, rolcreatedb, rolcreaterole, rolreplication, rolinherit
      INTO app_can_login, app_superuser, app_bypassrls, app_createdb, app_createrole, app_replication, app_inherit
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

    -- On PostgreSQL 16+, allow only the exact Supabase-managed administrative edge
    -- (fairshare_app granted to postgres by supabase_admin with ADMIN OPTION only,
    -- INHERIT FALSE, SET FALSE). Never exempt any other inbound or outbound edge,
    -- and ignore implicit superuser pg_has_role() results that lack pg_auth_members rows.
    IF current_setting('server_version_num')::INTEGER >= 160000 THEN
        SELECT
            EXISTS (
                SELECT 1
                FROM pg_catalog.pg_auth_members m
                WHERE m.roleid = app_oid
                  AND m.member = postgres_oid
                  AND supabase_admin_oid IS NOT NULL
                  AND m.grantor = supabase_admin_oid
                  AND m.admin_option IS TRUE
                  AND m.inherit_option IS FALSE
                  AND m.set_option IS FALSE
            )
            AND NOT EXISTS (
                SELECT 1
                FROM pg_catalog.pg_auth_members m
                WHERE m.roleid = app_oid
                  AND m.member = postgres_oid
                  AND (
                      supabase_admin_oid IS NULL
                      OR m.grantor IS DISTINCT FROM supabase_admin_oid
                      OR m.admin_option IS DISTINCT FROM TRUE
                      OR m.inherit_option IS DISTINCT FROM FALSE
                      OR m.set_option IS DISTINCT FROM FALSE
                  )
            )
        INTO has_verified_postgres_admin_membership;
    END IF;

    SELECT
        EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = app_oid),
        EXISTS (
            SELECT 1 FROM pg_catalog.pg_auth_members m
            WHERE m.roleid = app_oid
              AND NOT (has_verified_postgres_admin_membership AND m.member = postgres_oid)
        ),
        EXISTS (
            SELECT 1 FROM pg_catalog.pg_roles other_role
            WHERE other_role.oid <> app_oid
              AND pg_catalog.pg_has_role(app_oid, other_role.oid, 'MEMBER')
        ),
        EXISTS (
            SELECT 1 FROM pg_catalog.pg_roles other_role
            WHERE other_role.oid <> app_oid
              AND other_role.rolsuper IS NOT TRUE
              AND NOT (has_verified_postgres_admin_membership AND other_role.oid = postgres_oid)
              AND pg_catalog.pg_has_role(other_role.oid, app_oid, 'MEMBER')
        ),
        EXISTS (
            SELECT 1 FROM pg_catalog.pg_roles other_role
            WHERE other_role.oid <> app_oid
              AND pg_catalog.pg_has_role(app_oid, other_role.oid, 'USAGE')
        ),
        EXISTS (
            SELECT 1 FROM pg_catalog.pg_roles other_role
            WHERE other_role.oid <> app_oid
              AND other_role.rolsuper IS NOT TRUE
              AND pg_catalog.pg_has_role(other_role.oid, app_oid, 'USAGE')
        )
    INTO app_direct_outbound, app_direct_inbound,
         app_member_outbound, app_member_inbound,
         app_usage_outbound, app_usage_inbound;

    IF current_setting('server_version_num')::INTEGER >= 160000 THEN
        SELECT
            EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles other_role
                WHERE other_role.oid <> app_oid
                  AND pg_catalog.pg_has_role(app_oid, other_role.oid, 'SET')
            ),
            EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles other_role
                WHERE other_role.oid <> app_oid
                  AND other_role.rolsuper IS NOT TRUE
                  AND pg_catalog.pg_has_role(other_role.oid, app_oid, 'SET')
            )
        INTO app_set_outbound, app_set_inbound;
    END IF;

    IF app_direct_outbound OR app_direct_inbound
       OR app_member_outbound OR app_member_inbound
       OR app_usage_outbound OR app_usage_inbound
       OR app_set_outbound OR app_set_inbound THEN
        RAISE EXCEPTION 'Preflight BLOCKER: fairshare_app has direct or indirect role membership (outbound %, inbound %; MEMBER outbound %, inbound %; USAGE outbound %, inbound %; SET outbound %, inbound %; fairshare_app INHERIT=%). Administrator must review pg_auth_members, INHERIT/SET semantics, and membership options; migration will not revoke membership.',
            app_direct_outbound, app_direct_inbound,
            app_member_outbound, app_member_inbound,
            app_usage_outbound, app_usage_inbound,
            app_set_outbound, app_set_inbound, app_inherit;
    END IF;

    IF pg_catalog.pg_has_role('service_role', 'anon', 'MEMBER')
       OR pg_catalog.pg_has_role('service_role', 'authenticated', 'MEMBER')
       OR pg_catalog.pg_has_role('service_role', 'fairshare_app', 'MEMBER') THEN
        RAISE EXCEPTION 'Preflight failed: service_role inherits from a role whose ACL is being narrowed; review membership before migration 006';
    END IF;

    anon_service_member := pg_catalog.pg_has_role('anon', 'service_role', 'MEMBER');
    authenticated_service_member := pg_catalog.pg_has_role('authenticated', 'service_role', 'MEMBER');
    IF current_setting('server_version_num')::INTEGER >= 160000 THEN
        SELECT pg_catalog.pg_has_role('anon', 'service_role', 'USAGE'),
               pg_catalog.pg_has_role('authenticated', 'service_role', 'USAGE'),
               pg_catalog.pg_has_role('anon', 'service_role', 'SET'),
               pg_catalog.pg_has_role('authenticated', 'service_role', 'SET')
          INTO anon_service_usage, authenticated_service_usage,
               anon_service_set, authenticated_service_set;
    END IF;

    IF anon_service_member OR authenticated_service_member
       OR anon_service_usage OR authenticated_service_usage
       OR anon_service_set OR authenticated_service_set THEN
        RAISE EXCEPTION 'Preflight BLOCKER: browser role membership or role access reaches service_role (anon MEMBER %, USAGE %, SET %; authenticated MEMBER %, USAGE %, SET %). Administrator must review direct/indirect membership and role options; migration will not change memberships.',
            anon_service_member, anon_service_usage, anon_service_set,
            authenticated_service_member, authenticated_service_usage, authenticated_service_set;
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

    -- Prove the default-ACL catalog is readable before relying on any absence of ACL rows.
    BEGIN
        PERFORM 1 FROM pg_catalog.pg_default_acl LIMIT 1;
    EXCEPTION WHEN OTHERS THEN
        RAISE EXCEPTION 'Preflight BLOCKER: default ACL catalog inspection is NOT VERIFIED (SQLSTATE %); an authorized administrator must inspect creator defaults before migration 006.', SQLSTATE;
    END;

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

    -- Supabase-managed defaults owned by supabase_admin are internal and outside
    -- this migration's authority. Gate only on actual objects it owns in public.
    -- An empty inventory is safe; an unreadable catalog or any such object stops
    -- before the first ACL mutation for explicit administrator/extension review.
    BEGIN
        IF supabase_admin_oid IS NULL THEN
            RAISE EXCEPTION 'supabase_admin role is unavailable';
        ELSE
            SELECT COALESCE(string_agg(format('%s %s (extension: %s)', owned.object_kind,
                                     owned.object_name,
                                     COALESCE(owned.extension_name, 'none')), '; ' ORDER BY owned.object_name), '')
              INTO supabase_admin_public_objects
            FROM (
                SELECT CASE c.relkind
                           WHEN 'r' THEN 'TABLE' WHEN 'p' THEN 'PARTITIONED TABLE'
                           WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW'
                           WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE'
                       END AS object_kind,
                       format('%I.%I', n.nspname, c.relname) AS object_name,
                       ext.extname AS extension_name
                FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                LEFT JOIN LATERAL (
                    SELECT e.extname
                    FROM pg_catalog.pg_depend d
                    JOIN pg_catalog.pg_extension e ON e.oid = d.refobjid
                    WHERE d.classid = 'pg_catalog.pg_class'::regclass
                      AND d.objid = c.oid AND d.deptype = 'e'
                    LIMIT 1
                ) ext ON TRUE
                WHERE n.nspname = 'public'
                  AND c.relowner = supabase_admin_oid
                  AND c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
                UNION ALL
                SELECT CASE p.prokind WHEN 'p' THEN 'PROCEDURE' WHEN 'a' THEN 'AGGREGATE' WHEN 'w' THEN 'WINDOW FUNCTION' ELSE 'FUNCTION' END,
                       format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)),
                       ext.extname
                FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                LEFT JOIN LATERAL (
                    SELECT e.extname
                    FROM pg_catalog.pg_depend d
                    JOIN pg_catalog.pg_extension e ON e.oid = d.refobjid
                    WHERE d.classid = 'pg_catalog.pg_proc'::regclass
                      AND d.objid = p.oid AND d.deptype = 'e'
                    LIMIT 1
                ) ext ON TRUE
                WHERE n.nspname = 'public' AND p.proowner = supabase_admin_oid
            ) owned;
        END IF;

        IF storage_schema_oid IS NOT NULL THEN
            BEGIN
                SELECT EXISTS (
                    SELECT 1
                    FROM pg_catalog.pg_default_acl d
                    WHERE d.defaclrole = postgres_oid
                      AND d.defaclnamespace = storage_schema_oid
                ) INTO storage_baseline_present;

                IF storage_baseline_present THEN
                    SELECT
                        CASE d.defaclobjtype
                            WHEN 'r' THEN 'TABLES/VIEWS'
                            WHEN 'S' THEN 'SEQUENCES'
                            WHEN 'f' THEN 'FUNCTIONS/ROUTINES'
                            ELSE d.defaclobjtype::TEXT
                        END,
                        CASE
                            WHEN a.grantee IS NULL THEN '<empty>'
                            WHEN a.grantee = 0 THEN 'PUBLIC'
                            ELSE COALESCE(grantee.rolname, a.grantee::TEXT)
                        END,
                        COALESCE(a.privilege_type, '<none>'),
                        COALESCE(a.is_grantable, FALSE)
                    INTO storage_mismatch_object_type, storage_mismatch_grantee,
                         storage_mismatch_privilege, storage_mismatch_grantable
                    FROM pg_catalog.pg_default_acl d
                    LEFT JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a ON TRUE
                    LEFT JOIN pg_catalog.pg_roles grantee ON grantee.oid = a.grantee
                    WHERE d.defaclrole = postgres_oid
                      AND d.defaclnamespace = storage_schema_oid
                      AND (
                          d.defaclobjtype NOT IN ('r', 'S', 'f')
                          OR a.grantee IS NULL
                          OR a.grantee NOT IN (postgres_oid, anon_oid, authenticated_oid, service_oid)
                          OR a.is_grantable IS DISTINCT FROM FALSE
                          OR (
                              d.defaclobjtype = 'r'
                              AND NOT (
                                  a.privilege_type IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER')
                                  OR (current_setting('server_version_num')::INTEGER >= 170000 AND a.privilege_type = 'MAINTAIN')
                              )
                          )
                          OR (
                              d.defaclobjtype = 'S'
                              AND a.privilege_type NOT IN ('SELECT', 'UPDATE', 'USAGE')
                          )
                          OR (
                              d.defaclobjtype = 'f'
                              AND a.privilege_type <> 'EXECUTE'
                          )
                      )
                    ORDER BY d.defaclobjtype, a.grantee, a.privilege_type
                    LIMIT 1;

                    storage_baseline_mismatch := FOUND;
                END IF;
            EXCEPTION WHEN OTHERS THEN
                RAISE EXCEPTION 'Preflight NOT VERIFIED: SUPABASE_MANAGED_STORAGE_BASELINE inspection failed (SQLSTATE %). Migration 006 stopped before ACL mutation; administrator review is required.', SQLSTATE;
            END;
        END IF;

        SELECT EXISTS (
            SELECT 1
            FROM pg_catalog.pg_default_acl d
            CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
            WHERE d.defaclrole = postgres_oid
              AND d.defaclnamespace <> 0
              AND d.defaclnamespace <> public_schema_oid
              AND (storage_schema_oid IS NULL OR d.defaclnamespace <> storage_schema_oid)
              AND d.defaclobjtype IN ('r', 'S', 'f')
              AND a.grantee IN (0, anon_oid, authenticated_oid)
        ) INTO postgres_other_schema_default_risk;
    EXCEPTION WHEN OTHERS THEN
        IF SQLERRM LIKE 'Preflight NOT VERIFIED:%' THEN
            RAISE;
        END IF;
        RAISE EXCEPTION 'Preflight NOT VERIFIED: could not inventory public objects owned by supabase_admin (SQLSTATE %). Migration 006 stopped before ACL mutation; administrator review is required.', SQLSTATE;
    END;

    IF supabase_admin_public_objects <> '' THEN
        RAISE EXCEPTION 'Preflight BLOCKER: SUPABASE_ADMIN_PUBLIC_OBJECTS require extension/administrator review before ACL mutation: %', supabase_admin_public_objects;
    ELSE
        RAISE NOTICE 'SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS';
    END IF;

    IF storage_baseline_present THEN
        IF storage_baseline_mismatch THEN
            RAISE EXCEPTION 'Preflight BLOCKER: SUPABASE_MANAGED_STORAGE_BASELINE mismatch for creator postgres in schema storage (object type %, grantee %, privilege %, grant_option %); administrator review/remediation is required before migration 006.',
                storage_mismatch_object_type, storage_mismatch_grantee, storage_mismatch_privilege, storage_mismatch_grantable;
        ELSE
            RAISE NOTICE 'SUPABASE_MANAGED_STORAGE_BASELINE: PASS';
        END IF;
    END IF;

    IF postgres_other_schema_default_risk THEN
        SELECT CASE WHEN d.defaclnamespace = 0 THEN '<global>' ELSE n.nspname END,
               CASE d.defaclobjtype WHEN 'r' THEN 'TABLES/VIEWS' WHEN 'S' THEN 'SEQUENCES' WHEN 'f' THEN 'FUNCTIONS/ROUTINES' ELSE d.defaclobjtype::TEXT END,
               CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE grantee.rolname END,
               a.privilege_type
          INTO default_acl_scope, default_acl_object_type, default_acl_grantee, default_acl_privilege
        FROM pg_catalog.pg_default_acl d
        LEFT JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace
        CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a
        LEFT JOIN pg_catalog.pg_roles grantee ON grantee.oid = a.grantee
        WHERE d.defaclrole = postgres_oid
          AND d.defaclnamespace <> 0
          AND d.defaclnamespace <> public_schema_oid
          AND (storage_schema_oid IS NULL OR d.defaclnamespace <> storage_schema_oid)
          AND d.defaclobjtype IN ('r', 'S', 'f')
          AND a.grantee IN (0, anon_oid, authenticated_oid)
        ORDER BY d.defaclnamespace, d.defaclobjtype, a.grantee, a.privilege_type
        LIMIT 1;
        RAISE EXCEPTION 'Preflight BLOCKER: creator role postgres has an unhandled schema-specific default ACL: schema %, object type %, grantee/browser role %, privilege %. Migration 006 only changes schema public defaults; administrator review/remediation is required before proceeding.',
            default_acl_scope, default_acl_object_type, default_acl_grantee, default_acl_privilege;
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
    IF current_setting('server_version_num')::INTEGER >= 170000 THEN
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
