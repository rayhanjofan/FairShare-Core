-- FairShare G3.2.3: SELECT-only catalog preflight for migrations 005 and 006.
-- Run each titled section manually in Supabase SQL Editor. This file contains no
-- DDL, DML, transaction-control command, or application-function invocation.

-- ============================================================================
-- 1. DATABASE IDENTITY AND VERSION
-- ============================================================================
SELECT
    pg_catalog.current_database() AS database_name,
    current_user AS current_user_name,
    session_user AS session_user_name,
    pg_catalog.version() AS server_version_full,
    pg_catalog.current_setting('server_version') AS server_version,
    pg_catalog.current_setting('server_version_num')::integer AS server_version_num,
    pg_catalog.current_setting('transaction_read_only')::boolean AS transaction_read_only,
    pg_catalog.current_setting('server_version_num')::integer >= 150000 AS postgresql_15_or_newer,
    CASE WHEN pg_catalog.to_regrole('postgres') IS NULL THEN NULL
         ELSE current_user = 'postgres'
              OR r.rolsuper
              OR pg_catalog.pg_has_role(current_user, 'postgres', 'MEMBER')
    END AS current_role_can_manage_postgres_owned_objects,
    r.rolcanlogin,
    r.rolsuper,
    r.rolcreatedb,
    r.rolcreaterole,
    r.rolreplication,
    r.rolbypassrls,
    r.rolinherit
FROM pg_catalog.pg_roles AS r
WHERE r.rolname = current_user;


-- ============================================================================
-- 2. MIGRATION 005 OBJECTS, COLUMNS, CONSTRAINTS, AND INDEXES
-- ============================================================================
-- 2a. Presence, relation kind, and owner of the four objects defined by 005.
WITH required(relation_name) AS (
    VALUES
        ('github_user_accounts'),
        ('github_app_installations'),
        ('github_repositories'),
        ('github_sync_state')
)
SELECT
    'public.' || required.relation_name AS expected_object,
    CASE WHEN c.oid IS NULL THEN 'MISSING' ELSE 'FOUND' END AS presence,
    c.relkind,
    CASE c.relkind
        WHEN 'r' THEN 'ordinary table'
        WHEN 'p' THEN 'partitioned table'
        WHEN 'v' THEN 'view'
        WHEN 'm' THEN 'materialized view'
        WHEN 'f' THEN 'foreign table'
        WHEN 'S' THEN 'sequence'
        ELSE c.relkind::text
    END AS relation_kind,
    pg_catalog.pg_get_userbyid(c.relowner) AS owner
FROM required
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c
    ON c.relnamespace = n.oid
   AND c.relname = required.relation_name
ORDER BY required.relation_name;

-- 2b. Required migration-005 columns, one row per expected column.
WITH required(relation_name, column_names) AS (
    VALUES
        ('github_user_accounts', ARRAY['id','user_id','github_user_id','github_login','linked_at','disconnected_at','created_at','updated_at']::text[]),
        ('github_app_installations', ARRAY['id','github_installation_id','account_type','account_github_id','account_login','installed_by_user_id','status','permissions','suspended_at','uninstalled_at','created_at','updated_at']::text[]),
        ('github_repositories', ARRAY['id','task_id','task_type','installation_id','github_repository_id','owner_github_id','owner_login','repository_name','full_name','private','sync_from','status','verified_at','created_at','updated_at']::text[]),
        ('github_sync_state', ARRAY['repository_id','last_seen_head_sha','last_successful_sync_at','sync_started_at','overlap_window_seconds','sync_lock_token','sync_locked_until','sync_status','retry_after','error_code','updated_at']::text[])
), expected AS (
    SELECT required.relation_name, cols.column_name
    FROM required
    CROSS JOIN LATERAL unnest(required.column_names) AS cols(column_name)
)
SELECT
    'public.' || expected.relation_name AS relation_name,
    expected.column_name,
    a.attname IS NOT NULL AS column_present,
    pg_catalog.format_type(a.atttypid, a.atttypmod) AS actual_type,
    a.attnotnull AS not_null
FROM expected
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c
    ON c.relnamespace = n.oid
   AND c.relname = expected.relation_name
LEFT JOIN pg_catalog.pg_attribute AS a
    ON a.attrelid = c.oid
   AND a.attname = expected.column_name
   AND a.attnum > 0
   AND NOT a.attisdropped
ORDER BY expected.relation_name, a.attnum NULLS LAST, expected.column_name;

-- 2c. All constraints on the four tables, including CHECK, UNIQUE, PK, and FK.
-- Compare names/definitions with migration 005; convalidated=false needs review.
SELECT
    n.nspname AS schema_name,
    c.relname AS table_name,
    con.conname AS constraint_name,
    con.contype AS constraint_type_code,
    CASE con.contype
        WHEN 'p' THEN 'PRIMARY KEY'
        WHEN 'u' THEN 'UNIQUE'
        WHEN 'f' THEN 'FOREIGN KEY'
        WHEN 'c' THEN 'CHECK'
        WHEN 'x' THEN 'EXCLUSION'
        ELSE con.contype::text
    END AS constraint_type,
    pg_catalog.pg_get_constraintdef(con.oid, true) AS definition,
    con.convalidated AS validated
FROM pg_catalog.pg_constraint AS con
JOIN pg_catalog.pg_class AS c ON c.oid = con.conrelid
JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
WHERE n.nspname = 'public'
  AND c.relname IN ('github_user_accounts','github_app_installations','github_repositories','github_sync_state')
ORDER BY c.relname, con.contype, con.conname;

-- 2d. Index inventory for 005 tables and the tasks composite-key prerequisite.
SELECT
    n.nspname AS schema_name,
    t.relname AS table_name,
    i.relname AS index_name,
    x.indisprimary AS is_primary,
    x.indisunique AS is_unique,
    x.indisvalid AS is_valid,
    x.indisready AS is_ready,
    pg_catalog.pg_get_indexdef(x.indexrelid) AS index_definition
FROM pg_catalog.pg_index AS x
JOIN pg_catalog.pg_class AS t ON t.oid = x.indrelid
JOIN pg_catalog.pg_class AS i ON i.oid = x.indexrelid
JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
WHERE n.nspname = 'public'
  AND t.relname IN ('tasks','github_user_accounts','github_app_installations','github_repositories','github_sync_state')
ORDER BY t.relname, i.relname;

-- 2e. Explicitly named indexes created by migration 005.
WITH expected(table_name, index_name) AS (
    VALUES
        ('github_user_accounts','idx_github_user_accounts_active'),
        ('github_app_installations','idx_github_app_installations_status'),
        ('github_repositories','idx_github_repositories_installation_status'),
        ('github_sync_state','idx_github_sync_retry'),
        ('github_sync_state','idx_github_sync_lock_expiry')
)
SELECT
    'public.' || expected.table_name AS table_name,
    expected.index_name,
    x.indexrelid IS NOT NULL AS index_exists,
    x.indisvalid AS index_valid,
    x.indisready AS index_ready,
    x.indisunique AS is_unique,
    CASE WHEN x.indexrelid IS NULL THEN NULL ELSE pg_catalog.pg_get_indexdef(x.indexrelid) END AS index_definition
FROM expected
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS t ON t.relnamespace = n.oid AND t.relname = expected.table_name
LEFT JOIN pg_catalog.pg_class AS i ON i.relnamespace = n.oid AND i.relname = expected.index_name
LEFT JOIN pg_catalog.pg_index AS x ON x.indexrelid = i.oid AND x.indrelid = t.oid
ORDER BY expected.table_name, expected.index_name;

-- 2f. Exact equivalent UNIQUE index/constraint prerequisite used by migration 005.
WITH tasks AS (
    SELECT c.oid
    FROM pg_catalog.pg_class AS c
    JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public' AND c.relname = 'tasks'
    UNION ALL
    SELECT NULL::oid
    WHERE NOT EXISTS (
        SELECT 1
        FROM pg_catalog.pg_class AS c
        JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relname = 'tasks'
    )
)
SELECT
    CASE WHEN tasks.oid IS NULL THEN 'public.tasks is missing'
         WHEN id_col.attnum IS NULL OR type_col.attnum IS NULL THEN 'required tasks columns are missing'
         WHEN EXISTS (
             SELECT 1
             FROM pg_catalog.pg_index AS i
             WHERE i.indrelid = tasks.oid
               AND i.indisunique
               AND i.indisvalid
               AND i.indpred IS NULL
               AND i.indexprs IS NULL
               AND i.indnkeyatts = 2
               AND i.indkey[0] = id_col.attnum
               AND i.indkey[1] = type_col.attnum
         ) THEN 'PASS: equivalent UNIQUE (id, task_type) exists'
         ELSE 'BLOCKER: equivalent UNIQUE (id, task_type) not found'
    END AS tasks_github_composite_key_status
FROM tasks
LEFT JOIN pg_catalog.pg_attribute AS id_col ON id_col.attrelid = tasks.oid AND id_col.attname = 'id' AND id_col.attnum > 0 AND NOT id_col.attisdropped
LEFT JOIN pg_catalog.pg_attribute AS type_col ON type_col.attrelid = tasks.oid AND type_col.attname = 'task_type' AND type_col.attnum > 0 AND NOT type_col.attisdropped;

-- 2g. The GitHub task discriminator/FK required by migration 005.
SELECT
    c.relname AS table_name,
    con.conname AS constraint_name,
    con.contype AS constraint_type_code,
    pg_catalog.pg_get_constraintdef(con.oid, true) AS definition,
    con.convalidated AS validated
FROM pg_catalog.pg_constraint AS con
JOIN pg_catalog.pg_class AS c ON c.oid = con.conrelid
JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
WHERE n.nspname = 'public'
  AND c.relname = 'github_repositories'
  AND con.conname IN ('fk_github_repositories_github_task','chk_github_repositories_task_type');

-- 2h. Relation inventory for locating any migration-history mechanism without
-- assuming a conventional table name. Confirm the mechanism with the DBA/deployer.
SELECT
    n.nspname AS schema_name,
    c.relname AS relation_name,
    c.relkind AS relation_kind_code,
    pg_catalog.pg_get_userbyid(c.relowner) AS owner
FROM pg_catalog.pg_class AS c
JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
WHERE n.nspname !~ '^pg_'
  AND n.nspname <> 'information_schema'
  AND c.relkind IN ('r','p','v','m')
ORDER BY n.nspname, c.relname;


-- ============================================================================
-- 3. FAIRSHARE_APP ROLE AND MEMBERSHIP
-- ============================================================================
WITH expected_roles(role_name) AS (
    VALUES ('fairshare_app'), ('anon'), ('authenticated'), ('service_role'), ('postgres')
)
SELECT
    expected_roles.role_name,
    r.oid IS NOT NULL AS role_exists,
    r.rolcanlogin,
    r.rolsuper,
    r.rolcreatedb,
    r.rolcreaterole,
    r.rolreplication,
    r.rolbypassrls,
    r.rolinherit,
    CASE WHEN r.oid IS NULL THEN NULL
         ELSE pg_catalog.has_database_privilege(r.rolname, pg_catalog.current_database(), 'CONNECT')
    END AS connect_current_database,
    CASE WHEN r.oid IS NULL THEN NULL
         ELSE pg_catalog.has_schema_privilege(r.rolname, 'public', 'USAGE')
    END AS usage_public_schema
FROM expected_roles
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = expected_roles.role_name
ORDER BY expected_roles.role_name;

-- Migration 006 also blocks service_role inheriting browser/backend roles.
SELECT
    CASE WHEN service_role.oid IS NULL OR target.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(service_role.rolname, target.rolname, 'MEMBER')
    END AS service_role_is_member_of_target,
    target.rolname AS target_role,
    service_role.oid IS NOT NULL AS service_role_exists,
    target.oid IS NOT NULL AS target_role_exists
FROM (VALUES ('anon'), ('authenticated'), ('fairshare_app')) AS target_names(role_name)
LEFT JOIN pg_catalog.pg_roles AS target ON target.rolname = target_names.role_name
LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
ORDER BY target_names.role_name;

-- Direct memberships granted to/from fairshare_app. No authentication data is read.
SELECT
    granted.rolname AS granted_role,
    member.rolname AS member_role,
    grantor.rolname AS grantor_role,
    m.admin_option
FROM pg_catalog.pg_auth_members AS m
JOIN pg_catalog.pg_roles AS granted ON granted.oid = m.roleid
JOIN pg_catalog.pg_roles AS member ON member.oid = m.member
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = m.grantor
WHERE granted.rolname = 'fairshare_app'
   OR member.rolname = 'fairshare_app'
ORDER BY granted.rolname, member.rolname;

-- Reachable membership graph for fairshare_app, including nested memberships.
-- It is not a substitute for checking INHERIT/SET semantics on each reported role.
WITH RECURSIVE membership(role_oid) AS (
    SELECT r.oid
    FROM pg_catalog.pg_roles AS r
    WHERE r.rolname = 'fairshare_app'
    UNION
    SELECT m.roleid
    FROM membership AS current_membership
    JOIN pg_catalog.pg_auth_members AS m ON m.member = current_membership.role_oid
)
SELECT r.rolname AS reachable_granted_role
FROM membership
JOIN pg_catalog.pg_roles AS r ON r.oid = membership.role_oid
WHERE r.rolname <> 'fairshare_app'
ORDER BY r.rolname;


-- ============================================================================
-- 4. EFFECTIVE PRIVILEGE MATRIX
-- ============================================================================
-- Ownership and relation-kind gate used by migration 006 for all explicit targets.
WITH objects(relation_name, expected_kind) AS (
    VALUES
        ('users','table'), ('groups','table'), ('group_members','table'), ('tasks','table'),
        ('telemetry_logs','table'), ('notifications','table'), ('otp_codes','table'),
        ('user_integrations','table'), ('github_user_accounts','table'),
        ('github_app_installations','table'), ('github_repositories','table'), ('github_sync_state','table'),
        ('v_class_overview','view'), ('v_task_activity_summary','view'), ('v_team_contribution_summary','view')
)
SELECT
    'public.' || objects.relation_name AS expected_object,
    objects.expected_kind,
    c.oid IS NOT NULL AS object_exists,
    c.relkind AS relation_kind_code,
    pg_catalog.pg_get_userbyid(c.relowner) AS owner,
    CASE WHEN c.oid IS NULL THEN NULL
         WHEN objects.expected_kind = 'table' THEN c.relkind IN ('r','p')
         ELSE c.relkind = 'v'
    END AS expected_relation_kind
FROM objects
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c ON c.relnamespace = n.oid AND c.relname = objects.relation_name
ORDER BY objects.expected_kind, objects.relation_name;

-- Result is one row per role/object/privilege. NULL means role or object missing.
WITH roles(role_name) AS (
    VALUES ('fairshare_app'), ('anon'), ('authenticated'), ('service_role')
),
objects(relation_name, expected_kind) AS (
    VALUES
        ('users','table'), ('groups','table'), ('group_members','table'), ('tasks','table'),
        ('telemetry_logs','table'), ('notifications','table'), ('otp_codes','table'),
        ('user_integrations','table'), ('github_user_accounts','table'),
        ('github_app_installations','table'), ('github_repositories','table'), ('github_sync_state','table'),
        ('v_class_overview','view'), ('v_task_activity_summary','view'), ('v_team_contribution_summary','view')
),
privileges(privilege_name) AS (
    VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')
)
SELECT
    roles.role_name,
    'public.' || objects.relation_name AS object_name,
    objects.expected_kind,
    objects.relation_name IS NOT NULL AND c.oid IS NOT NULL AS object_exists,
    privileges.privilege_name,
    CASE WHEN r.oid IS NULL OR c.oid IS NULL THEN NULL
         ELSE pg_catalog.has_table_privilege(r.rolname, c.oid, privileges.privilege_name)
    END AS effective_privilege
FROM roles
CROSS JOIN objects
CROSS JOIN privileges
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = roles.role_name
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c
    ON c.relnamespace = n.oid
   AND c.relname = objects.relation_name
ORDER BY roles.role_name, objects.relation_name, privileges.privilege_name;

-- Column ACL detail for the same 12 tables and 3 analytics views. PUBLIC rows
-- from attacl are the column-only rights at risk when migration 006 revokes
-- table privileges; relation ACL rows show table-level grants that are handled
-- separately by migration 006's table preservation block.
WITH roles(role_name) AS (
    VALUES ('service_role'), ('fairshare_app'), ('anon'), ('authenticated')
), objects(relation_name) AS (
    VALUES
        ('users'), ('groups'), ('group_members'), ('tasks'), ('telemetry_logs'),
        ('notifications'), ('otp_codes'), ('user_integrations'),
        ('github_user_accounts'), ('github_app_installations'),
        ('github_repositories'), ('github_sync_state'),
        ('v_class_overview'), ('v_task_activity_summary'), ('v_team_contribution_summary')
), privileges(privilege_name) AS (
    VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')
), target_columns AS (
    SELECT objects.relation_name, c.oid AS relation_oid, c.relkind,
           a.attnum, a.attname AS column_name, a.attacl
    FROM objects
    LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
    LEFT JOIN pg_catalog.pg_class AS c
        ON c.relnamespace = n.oid AND c.relname = objects.relation_name
    LEFT JOIN pg_catalog.pg_attribute AS a
        ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
), acl_entries AS (
    SELECT tc.relation_name, tc.attnum, tc.column_name,
           'COLUMN'::text AS acl_scope, acl.grantor, acl.grantee,
           acl.privilege_type, acl.is_grantable
    FROM target_columns AS tc
    CROSS JOIN LATERAL pg_catalog.aclexplode(tc.attacl) AS acl
    WHERE tc.relation_oid IS NOT NULL
    UNION ALL
    SELECT tc.relation_name, tc.attnum, tc.column_name,
           'TABLE/VIEW'::text AS acl_scope, acl.grantor, acl.grantee,
           acl.privilege_type, acl.is_grantable
    FROM target_columns AS tc
    JOIN pg_catalog.pg_class AS c ON c.oid = tc.relation_oid
    CROSS JOIN LATERAL pg_catalog.aclexplode(c.relacl) AS acl
)
SELECT
    'public.' || tc.relation_name AS object_name,
    tc.relkind AS relation_kind_code,
    tc.column_name,
    roles.role_name,
    privileges.privilege_name,
    tc.relation_oid IS NOT NULL AS object_exists,
    CASE WHEN r.oid IS NULL OR tc.relation_oid IS NULL THEN NULL
         ELSE pg_catalog.has_column_privilege(r.rolname, tc.relation_oid, tc.column_name, privileges.privilege_name)
    END AS effective_column_privilege,
    CASE WHEN tc.relation_oid IS NULL OR tc.attnum IS NULL THEN NULL
         ELSE EXISTS (
             SELECT 1 FROM acl_entries AS public_acl
             WHERE public_acl.relation_name = tc.relation_name
               AND public_acl.attnum = tc.attnum
               AND public_acl.acl_scope = 'COLUMN'
               AND public_acl.grantee = 0
               AND public_acl.privilege_type = privileges.privilege_name
         )
    END AS explicit_public_column_acl,
    CASE WHEN tc.relation_oid IS NULL OR tc.attnum IS NULL OR r.oid IS NULL THEN NULL
         ELSE EXISTS (
             SELECT 1 FROM acl_entries AS public_acl
             WHERE public_acl.relation_name = tc.relation_name
               AND public_acl.attnum = tc.attnum
               AND public_acl.acl_scope = 'COLUMN'
               AND public_acl.grantee = 0
               AND public_acl.privilege_type = privileges.privilege_name
         ) AND roles.role_name = 'service_role'
           AND pg_catalog.has_column_privilege(r.rolname, tc.relation_oid, tc.column_name, privileges.privilege_name)
    END AS service_role_public_column_preservation_candidate,
    acl_entries.acl_scope,
    CASE WHEN acl_entries.grantor IS NULL THEN NULL ELSE grantor.rolname END AS acl_grantor,
    CASE WHEN acl_entries.grantee = 0 THEN 'PUBLIC' ELSE grantee.rolname END AS acl_grantee,
    acl_entries.privilege_type AS acl_privilege,
    acl_entries.is_grantable AS acl_is_grantable
FROM target_columns AS tc
CROSS JOIN roles
CROSS JOIN privileges
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = roles.role_name
LEFT JOIN acl_entries
    ON acl_entries.relation_name = tc.relation_name
   AND acl_entries.attnum = tc.attnum
   AND acl_entries.privilege_type = privileges.privilege_name
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = acl_entries.grantor
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = acl_entries.grantee
WHERE tc.relation_oid IS NULL OR tc.attnum IS NOT NULL
ORDER BY tc.relation_name, tc.attnum NULLS LAST, privileges.privilege_name,
         roles.role_name, acl_entries.acl_scope, acl_grantee;

-- PostgreSQL 18+ only. Run this statement only when section 1 reports
-- server_version_num >= 180000; MAINTAIN is not referenced in the PG 15-17 base query.
WITH roles(role_name) AS (
    VALUES ('service_role'), ('fairshare_app'), ('anon'), ('authenticated')
), objects(relation_name) AS (
    VALUES
        ('users'), ('groups'), ('group_members'), ('tasks'), ('telemetry_logs'),
        ('notifications'), ('otp_codes'), ('user_integrations'),
        ('github_user_accounts'), ('github_app_installations'),
        ('github_repositories'), ('github_sync_state'),
        ('v_class_overview'), ('v_task_activity_summary'), ('v_team_contribution_summary')
)
SELECT
    roles.role_name,
    'public.' || objects.relation_name AS object_name,
    c.oid IS NOT NULL AS object_exists,
    CASE WHEN r.oid IS NULL OR c.oid IS NULL THEN NULL
         ELSE pg_catalog.has_table_privilege(r.rolname, c.oid, 'MAINTAIN')
    END AS effective_maintain,
    CASE WHEN c.oid IS NULL THEN NULL ELSE EXISTS (
        SELECT 1
        FROM pg_catalog.aclexplode(c.relacl) AS acl
        WHERE acl.grantee = 0 AND acl.privilege_type = 'MAINTAIN'
    ) END AS explicit_public_maintain_acl,
    CASE WHEN c.oid IS NULL OR r.oid IS NULL THEN NULL
         ELSE roles.role_name = 'service_role'
              AND pg_catalog.has_table_privilege(r.rolname, c.oid, 'MAINTAIN')
              AND EXISTS (
                  SELECT 1
                  FROM pg_catalog.aclexplode(c.relacl) AS acl
                  WHERE acl.grantee = 0 AND acl.privilege_type = 'MAINTAIN'
              )
    END AS service_role_public_maintain_preservation_candidate
FROM roles
CROSS JOIN objects
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = roles.role_name
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c ON c.relnamespace = n.oid AND c.relname = objects.relation_name
ORDER BY roles.role_name, objects.relation_name;


-- ============================================================================
-- 5. ROW LEVEL SECURITY AND POLICIES
-- ============================================================================
WITH targets(table_name) AS (
    VALUES
        ('users'), ('groups'), ('group_members'), ('tasks'), ('telemetry_logs'),
        ('notifications'), ('otp_codes'), ('user_integrations'),
        ('github_user_accounts'), ('github_app_installations'),
        ('github_repositories'), ('github_sync_state')
)
SELECT
    'public.' || targets.table_name AS expected_table,
    c.oid IS NOT NULL AS table_exists,
    c.relkind,
    c.relrowsecurity AS rls_enabled,
    c.relforcerowsecurity AS force_rls,
    p.policyname AS policy_name,
    p.permissive AS policy_permissive,
    p.cmd AS policy_command,
    p.roles AS policy_roles,
    p.qual AS using_expression,
    p.with_check AS with_check_expression
FROM targets
LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
LEFT JOIN pg_catalog.pg_class AS c
    ON c.relnamespace = n.oid
   AND c.relname = targets.table_name
LEFT JOIN pg_catalog.pg_policies AS p
    ON p.schemaname = 'public'
   AND p.tablename = targets.table_name
ORDER BY targets.table_name, p.policyname;

-- Verify the exact migration-006 backend policy without assuming it exists.
-- A same-named RESTRICTIVE policy is not a valid replacement.
WITH targets(table_name) AS (
    VALUES
        ('users'), ('groups'), ('group_members'), ('tasks'), ('telemetry_logs'),
        ('notifications'), ('otp_codes'), ('user_integrations'),
        ('github_user_accounts'), ('github_app_installations'),
        ('github_repositories'), ('github_sync_state')
)
SELECT
    targets.table_name,
    policy.policyname IS NOT NULL AS policy_exists,
    policy.policyname,
    policy.permissive,
    policy.roles AS target_roles,
    policy.cmd AS policy_command,
    policy.qual AS using_expression,
    policy.with_check AS with_check_expression,
    COALESCE(
        policy.permissive = 'PERMISSIVE'
        AND policy.roles = ARRAY['fairshare_app']::name[]
        AND policy.cmd = 'ALL'
        AND policy.qual = 'true'
        AND policy.with_check = 'true',
        false
    ) AS exact_migration_policy_shape,
    COALESCE(restrictive.other_restrictive_policies, ARRAY[]::name[]) AS restrictive_policies_requiring_admin_review
FROM targets
LEFT JOIN pg_catalog.pg_policies AS policy
    ON policy.schemaname = 'public'
   AND policy.tablename = targets.table_name
   AND policy.policyname = 'fairshare_app_backend_full_access'
LEFT JOIN LATERAL (
    SELECT array_agg(p.policyname::name ORDER BY p.policyname) AS other_restrictive_policies
    FROM pg_catalog.pg_policies AS p
    WHERE p.schemaname = 'public'
      AND p.tablename = targets.table_name
      AND p.permissive = 'RESTRICTIVE'
      AND p.policyname <> 'fairshare_app_backend_full_access'
      AND EXISTS (
          SELECT 1
          FROM unnest(p.roles) AS assigned(role_name)
          LEFT JOIN pg_catalog.pg_roles AS assigned_role ON assigned_role.rolname = assigned.role_name
          WHERE assigned.role_name = 'public'
             OR (assigned_role.oid IS NOT NULL AND EXISTS (
                 SELECT 1 FROM pg_catalog.pg_roles AS app_role
                 WHERE app_role.rolname = 'fairshare_app'
                   AND pg_catalog.pg_has_role(app_role.oid, assigned_role.oid, 'MEMBER')
             ))
      )
) AS restrictive ON true
ORDER BY targets.table_name;

-- Supplemental inventory of every public table-like relation, including objects
-- outside migration 006's explicit FairShare target list.
SELECT
    c.relname AS public_relation,
    c.relkind AS relation_kind_code,
    c.relrowsecurity AS rls_enabled,
    c.relforcerowsecurity AS force_rls,
    p.policyname AS policy_name,
    p.permissive AS policy_permissive,
    p.cmd AS policy_command,
    p.roles AS policy_roles,
    p.qual AS using_expression,
    p.with_check AS with_check_expression
FROM pg_catalog.pg_class AS c
JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
LEFT JOIN pg_catalog.pg_policies AS p
    ON p.schemaname = n.nspname
   AND p.tablename = c.relname
WHERE n.nspname = 'public'
  AND c.relkind IN ('r','p','f')
ORDER BY c.relname, p.policyname;


-- ============================================================================
-- 6. FUNCTION SECURITY AND EFFECTIVE EXECUTE
-- ============================================================================
-- This returns the two requested definitions. Review in an authorized restricted
-- session; inspect for embedded secrets before saving or sharing any output.
WITH targets(signature) AS (
    VALUES ('public.fn_task_progress(uuid)'), ('public.fn_group_wei_summary(uuid)')
), resolved AS (
    SELECT targets.signature, pg_catalog.to_regprocedure(targets.signature) AS function_oid
    FROM targets
)
SELECT
    resolved.signature AS expected_signature,
    p.oid IS NOT NULL AS function_exists,
    n.nspname AS schema_name,
    p.proname AS function_name,
    CASE WHEN p.oid IS NULL THEN NULL ELSE p.oid::regprocedure::text END AS full_signature,
    pg_catalog.pg_get_userbyid(p.proowner) AS owner,
    owner_role.rolsuper AS owner_is_superuser,
    owner_role.rolbypassrls AS owner_bypasses_rls,
    p.prosecdef AS security_definer,
    p.proconfig,
    COALESCE(
        (SELECT setting FROM unnest(COALESCE(p.proconfig, ARRAY[]::text[])) AS cfg(setting)
         WHERE setting LIKE 'search_path=%' LIMIT 1),
        '<not explicitly set>'
    ) AS search_path_setting,
    CASE p.provolatile WHEN 'i' THEN 'IMMUTABLE' WHEN 's' THEN 'STABLE' WHEN 'v' THEN 'VOLATILE' END AS volatility,
    lang.lanname AS language,
    p.proacl AS explicit_acl,
    CASE WHEN p.oid IS NULL THEN NULL ELSE EXISTS (
        SELECT 1
        FROM pg_catalog.aclexplode(COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner))) AS acl
        WHERE acl.grantee = 0 AND acl.privilege_type = 'EXECUTE'
    ) END AS has_public_execute_acl_entry,
    CASE WHEN p.oid IS NULL THEN NULL ELSE pg_catalog.pg_get_functiondef(p.oid) END AS function_definition,
    CASE WHEN p.oid IS NULL OR app.oid IS NULL THEN NULL ELSE pg_catalog.has_function_privilege(app.rolname, p.oid, 'EXECUTE') END AS fairshare_app_execute,
    CASE WHEN p.oid IS NULL OR anon.oid IS NULL THEN NULL ELSE pg_catalog.has_function_privilege(anon.rolname, p.oid, 'EXECUTE') END AS anon_execute,
    CASE WHEN p.oid IS NULL OR authenticated.oid IS NULL THEN NULL ELSE pg_catalog.has_function_privilege(authenticated.rolname, p.oid, 'EXECUTE') END AS authenticated_execute,
    CASE WHEN p.oid IS NULL OR service_role.oid IS NULL THEN NULL ELSE pg_catalog.has_function_privilege(service_role.rolname, p.oid, 'EXECUTE') END AS service_role_execute
FROM resolved
LEFT JOIN pg_catalog.pg_proc AS p ON p.oid = resolved.function_oid
LEFT JOIN pg_catalog.pg_namespace AS n ON n.oid = p.pronamespace
LEFT JOIN pg_catalog.pg_roles AS owner_role ON owner_role.oid = p.proowner
LEFT JOIN pg_catalog.pg_language AS lang ON lang.oid = p.prolang
LEFT JOIN pg_catalog.pg_roles AS app ON app.rolname = 'fairshare_app'
LEFT JOIN pg_catalog.pg_roles AS anon ON anon.rolname = 'anon'
LEFT JOIN pg_catalog.pg_roles AS authenticated ON authenticated.rolname = 'authenticated'
LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
ORDER BY resolved.signature;

-- Effective function ACL entries, including built-in default ACLs when proacl is NULL.
WITH targets(signature) AS (
    VALUES ('public.fn_task_progress(uuid)'), ('public.fn_group_wei_summary(uuid)')
)
SELECT
    targets.signature AS expected_signature,
    p.oid IS NOT NULL AS function_exists,
    CASE WHEN acl.grantor IS NULL THEN '<no ACL entry>' ELSE grantor.rolname END AS grantor,
    CASE WHEN acl.grantee = 0 THEN 'PUBLIC' ELSE grantee.rolname END AS grantee,
    acl.privilege_type,
    acl.is_grantable
FROM targets
LEFT JOIN LATERAL (SELECT pg_catalog.to_regprocedure(targets.signature) AS oid) AS resolved ON true
LEFT JOIN pg_catalog.pg_proc AS p ON p.oid = resolved.oid
LEFT JOIN LATERAL pg_catalog.aclexplode(
    CASE WHEN p.oid IS NULL THEN NULL ELSE COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner)) END
) AS acl ON true
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = acl.grantor
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = acl.grantee
ORDER BY targets.signature, grantee, acl.privilege_type;


-- ============================================================================
-- 7. DEFAULT PRIVILEGES AND CROSS-SCHEMA SCOPE
-- ============================================================================
-- Existing custom default ACL rows for every creator/schema; postgres rows are
-- included explicitly, while other creators expose additional cross-schema context.
SELECT
    creator.rolname AS creator_role,
    CASE WHEN d.defaclnamespace = 0 THEN '<global>' ELSE n.nspname END AS default_scope,
    CASE d.defaclobjtype WHEN 'r' THEN 'tables' WHEN 'S' THEN 'sequences' WHEN 'f' THEN 'functions' ELSE d.defaclobjtype::text END AS object_type,
    CASE WHEN acl.grantor IS NULL THEN '<no ACL entry>' ELSE grantor.rolname END AS grantor,
    CASE WHEN acl.grantee = 0 THEN 'PUBLIC' ELSE grantee.rolname END AS grantee,
    acl.privilege_type,
    acl.is_grantable
FROM pg_catalog.pg_default_acl AS d
JOIN pg_catalog.pg_roles AS creator ON creator.oid = d.defaclrole
LEFT JOIN pg_catalog.pg_namespace AS n ON n.oid = d.defaclnamespace
CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) AS acl
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = acl.grantor
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = acl.grantee
ORDER BY creator.rolname, default_scope, object_type, grantee, acl.privilege_type;

-- Explicitly show postgres global/public entries even when no custom ACL row exists.
-- A '<no custom ACL row>' result does not negate PostgreSQL's built-in defaults.
WITH scopes(scope_name, namespace_oid) AS (
    SELECT '<global>'::text, 0::oid
    UNION ALL
    SELECT 'public'::text, n.oid FROM pg_catalog.pg_namespace AS n WHERE n.nspname = 'public'
), object_types(object_code, object_name) AS (
    VALUES ('r'::"char", 'tables'), ('S'::"char", 'sequences'), ('f'::"char", 'functions')
), postgres_role AS (
    SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'postgres'
)
SELECT
    scopes.scope_name,
    object_types.object_name,
    d.oid IS NOT NULL AS custom_default_acl_row_exists,
    CASE WHEN acl.grantor IS NULL THEN '<no custom ACL row>' ELSE grantor.rolname END AS grantor,
    CASE WHEN acl.grantee IS NULL THEN '<no custom ACL row>'
         WHEN acl.grantee = 0 THEN 'PUBLIC'
         ELSE grantee.rolname
    END AS grantee,
    acl.privilege_type,
    acl.is_grantable
FROM scopes
CROSS JOIN object_types
CROSS JOIN postgres_role
LEFT JOIN pg_catalog.pg_default_acl AS d
    ON d.defaclrole = postgres_role.oid
   AND d.defaclnamespace = scopes.namespace_oid
   AND d.defaclobjtype = object_types.object_code
LEFT JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) AS acl ON true
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = acl.grantor
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = acl.grantee
ORDER BY scopes.scope_name, object_types.object_name, grantee, acl.privilege_type;

-- Existing sequences in all user-managed schemas. A missing ACL row is safe here;
-- aclexplode(NULL) yields no ACL rows while the LEFT JOIN retains the sequence.
WITH relevant_roles(role_name) AS (
    VALUES ('service_role'), ('anon'), ('authenticated'), ('fairshare_app')
), sequence_acl AS (
    SELECT n.nspname AS schema_name, c.relname AS sequence_name,
           c.oid AS sequence_oid, c.relowner, c.relacl,
           acl.grantor, acl.grantee, acl.privilege_type, acl.is_grantable
    FROM pg_catalog.pg_class AS c
    JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
    LEFT JOIN LATERAL pg_catalog.aclexplode(c.relacl) AS acl ON true
    WHERE c.relkind = 'S'
      AND n.nspname !~ '^pg_'
      AND n.nspname <> 'information_schema'
)
SELECT
    sequence_acl.schema_name,
    sequence_acl.sequence_name,
    sequence_acl.schema_name || '.' || sequence_acl.sequence_name AS qualified_sequence_name,
    pg_catalog.pg_get_userbyid(sequence_acl.relowner) AS sequence_owner,
    sequence_acl.relacl AS explicit_sequence_acl,
    CASE WHEN sequence_acl.grantor IS NULL THEN '<no ACL entry>' ELSE grantor.rolname END AS acl_grantor,
    CASE WHEN sequence_acl.grantee IS NULL THEN '<no ACL entry>'
         WHEN sequence_acl.grantee = 0 THEN 'PUBLIC'
         ELSE grantee.rolname
    END AS acl_grantee,
    sequence_acl.privilege_type AS acl_privilege,
    sequence_acl.is_grantable AS acl_is_grantable,
    relevant_roles.role_name,
    CASE WHEN role.oid IS NULL THEN NULL ELSE pg_catalog.has_sequence_privilege(role.rolname, sequence_acl.sequence_oid, 'USAGE') END AS effective_usage,
    CASE WHEN role.oid IS NULL THEN NULL ELSE pg_catalog.has_sequence_privilege(role.rolname, sequence_acl.sequence_oid, 'SELECT') END AS effective_select,
    CASE WHEN role.oid IS NULL THEN NULL ELSE pg_catalog.has_sequence_privilege(role.rolname, sequence_acl.sequence_oid, 'UPDATE') END AS effective_update
FROM sequence_acl
CROSS JOIN relevant_roles
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = sequence_acl.grantor
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = sequence_acl.grantee
LEFT JOIN pg_catalog.pg_roles AS role ON role.rolname = relevant_roles.role_name
ORDER BY sequence_acl.schema_name, sequence_acl.sequence_name,
         relevant_roles.role_name, acl_grantee, sequence_acl.privilege_type;


-- ============================================================================
-- 8. ANALYTICS VIEW STATUS, DEFINITIONS, OPTIONS, AND PRIVILEGES
-- ============================================================================
WITH targets(view_name) AS (
    VALUES ('v_class_overview'), ('v_task_activity_summary'), ('v_team_contribution_summary')
), roles(role_name) AS (
    VALUES ('fairshare_app'), ('anon'), ('authenticated'), ('service_role')
), resolved AS (
    SELECT targets.view_name, c.oid, c.relkind, c.relowner, c.reloptions
    FROM targets
    LEFT JOIN pg_catalog.pg_namespace AS n ON n.nspname = 'public'
    LEFT JOIN pg_catalog.pg_class AS c ON c.relnamespace = n.oid AND c.relname = targets.view_name
)
SELECT
    'public.' || resolved.view_name AS expected_view,
    CASE WHEN resolved.oid IS NULL THEN 'NOT FOUND'
         WHEN resolved.relkind <> 'v' THEN 'FOUND BUT NOT A REGULAR VIEW'
         WHEN COALESCE(resolved.reloptions @> ARRAY['security_invoker=true']::text[], false) THEN 'VIEW: security_invoker=true'
         ELSE 'VIEW: security_invoker=false (default or explicit false)'
    END AS view_status,
    resolved.relkind AS relation_kind_code,
    pg_catalog.pg_get_userbyid(resolved.relowner) AS owner,
    resolved.reloptions,
    CASE WHEN resolved.relkind = 'v' THEN pg_catalog.pg_get_viewdef(resolved.oid, true) END AS view_definition,
    roles.role_name,
    CASE WHEN r.oid IS NULL OR resolved.relkind <> 'v' THEN NULL
         ELSE pg_catalog.has_table_privilege(r.rolname, resolved.oid, 'SELECT')
    END AS effective_select
FROM resolved
CROSS JOIN roles
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = roles.role_name
ORDER BY resolved.view_name, roles.role_name;


-- ============================================================================
-- 9. NON-SYSTEM SCHEMAS, POSTGRES-OWNED FUNCTIONS, EXTENSIONS, SCHEDULERS
-- ============================================================================
WITH relevant_roles(role_name) AS (
    VALUES ('fairshare_app'), ('anon'), ('authenticated'), ('service_role')
)
SELECT
    n.nspname AS schema_name,
    pg_catalog.pg_get_userbyid(n.nspowner) AS owner,
    n.nspacl AS explicit_schema_acl,
    relevant_roles.role_name,
    CASE WHEN r.oid IS NULL THEN NULL
         ELSE pg_catalog.has_schema_privilege(r.rolname, n.oid, 'USAGE')
    END AS effective_usage
FROM pg_catalog.pg_namespace AS n
CROSS JOIN relevant_roles
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = relevant_roles.role_name
WHERE n.nspname !~ '^pg_'
  AND n.nspname <> 'information_schema'
ORDER BY n.nspname, relevant_roles.role_name;

-- Inventory metadata only for functions created/owned by postgres in non-system schemas.
-- This does not invoke functions or retrieve their definitions.
WITH relevant_roles(role_name) AS (
    VALUES ('fairshare_app'), ('anon'), ('authenticated'), ('service_role')
)
SELECT
    n.nspname AS schema_name,
    p.oid::regprocedure AS signature,
    creator.rolname AS owner,
    p.prosecdef AS security_definer,
    p.proconfig,
    CASE p.provolatile WHEN 'i' THEN 'IMMUTABLE' WHEN 's' THEN 'STABLE' WHEN 'v' THEN 'VOLATILE' END AS volatility,
    lang.lanname AS language,
    p.proacl AS explicit_acl,
    CASE WHEN p.oid IS NULL THEN NULL ELSE EXISTS (
        SELECT 1
        FROM pg_catalog.aclexplode(COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner))) AS acl
        WHERE acl.grantee = 0 AND acl.privilege_type = 'EXECUTE'
    ) END AS has_public_execute_acl_entry,
    relevant_roles.role_name,
    CASE WHEN r.oid IS NULL THEN NULL
         ELSE pg_catalog.has_function_privilege(r.rolname, p.oid, 'EXECUTE')
    END AS effective_execute
FROM pg_catalog.pg_proc AS p
JOIN pg_catalog.pg_namespace AS n ON n.oid = p.pronamespace
JOIN pg_catalog.pg_roles AS creator ON creator.oid = p.proowner
JOIN pg_catalog.pg_language AS lang ON lang.oid = p.prolang
CROSS JOIN relevant_roles
LEFT JOIN pg_catalog.pg_roles AS r ON r.rolname = relevant_roles.role_name
WHERE creator.rolname = 'postgres'
  AND n.nspname !~ '^pg_'
  AND n.nspname <> 'information_schema'
ORDER BY n.nspname, p.proname, p.oid::regprocedure::text, relevant_roles.role_name;

-- Installed extension inventory plus safe presence checks for optional schedulers.
SELECT
    e.extname AS installed_extension,
    e.extversion AS extension_version,
    n.nspname AS extension_schema,
    pg_catalog.pg_get_userbyid(e.extowner) AS extension_owner
FROM pg_catalog.pg_extension AS e
LEFT JOIN pg_catalog.pg_namespace AS n ON n.oid = e.extnamespace
ORDER BY e.extname;

SELECT
    EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'pg_cron') AS pg_cron_extension_installed,
    pg_catalog.to_regclass('cron.job') IS NOT NULL AS cron_job_relation_visible,
    EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'pgagent') AS pgagent_extension_installed,
    pg_catalog.to_regclass('pgagent.pga_job') IS NOT NULL AS pgagent_job_relation_visible;

-- End of SELECT-only preflight. Do not treat catalog results as deployment approval.
