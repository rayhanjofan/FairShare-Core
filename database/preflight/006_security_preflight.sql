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

-- Browser-to-service_role isolation. PASS requires both roles to be visible and
-- no direct/indirect MEMBER or inherited USAGE relationship; missing roles are NOT VERIFIED.
SELECT
    browser_names.role_name AS browser_role,
    browser.oid IS NOT NULL AS browser_role_exists,
    service_role.oid IS NOT NULL AS service_role_exists,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'MEMBER')
    END AS browser_is_member_of_service_role,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'USAGE')
    END AS browser_inherits_service_role_usage,
    NULL::boolean AS browser_can_set_service_role,
    direct_edge.member IS NOT NULL AS direct_membership_exists,
    CASE WHEN direct_edge.member IS NULL THEN NULL
         ELSE pg_catalog.format('%I is directly a member of %I (grantor %I, admin_option=%s)',
              browser.rolname, service_role.rolname, grantor.rolname, direct_edge.admin_option)
    END AS direct_membership_details,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN 'NOT VERIFIED'
         WHEN pg_catalog.pg_has_role(browser.oid, service_role.oid, 'MEMBER')
           OR pg_catalog.pg_has_role(browser.oid, service_role.oid, 'USAGE') THEN 'BLOCKER'
         ELSE 'PASS'
    END AS membership_status
FROM (VALUES ('anon'), ('authenticated')) AS browser_names(role_name)
LEFT JOIN pg_catalog.pg_roles AS browser ON browser.rolname = browser_names.role_name
LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
LEFT JOIN pg_catalog.pg_auth_members AS direct_edge
       ON direct_edge.member = browser.oid AND direct_edge.roleid = service_role.oid
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = direct_edge.grantor
ORDER BY browser_names.role_name;

-- PostgreSQL 16+ only: run after checking server_version_num >= 160000.
-- PostgreSQL 15-17 base queries do not reference the SET membership option.
SELECT
    browser_names.role_name AS browser_role,
    browser.oid IS NOT NULL AS browser_role_exists,
    service_role.oid IS NOT NULL AS service_role_exists,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'MEMBER')
    END AS browser_is_member_of_service_role,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'USAGE')
    END AS browser_inherits_service_role_usage,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
         ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'SET')
    END AS browser_can_set_service_role,
    direct_edge.member IS NOT NULL AS direct_membership_exists,
    direct_edge.admin_option AS direct_admin_option,
    direct_edge.inherit_option AS direct_inherit_option,
    direct_edge.set_option AS direct_set_option,
    grantor.rolname AS direct_membership_grantor,
    CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN 'NOT VERIFIED'
         WHEN pg_catalog.pg_has_role(browser.oid, service_role.oid, 'MEMBER')
           OR pg_catalog.pg_has_role(browser.oid, service_role.oid, 'USAGE')
           OR pg_catalog.pg_has_role(browser.oid, service_role.oid, 'SET') THEN 'BLOCKER'
         ELSE 'PASS'
    END AS membership_status
FROM (VALUES ('anon'), ('authenticated')) AS browser_names(role_name)
LEFT JOIN pg_catalog.pg_roles AS browser ON browser.rolname = browser_names.role_name
LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
LEFT JOIN pg_catalog.pg_auth_members AS direct_edge
       ON direct_edge.member = browser.oid AND direct_edge.roleid = service_role.oid
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = direct_edge.grantor
ORDER BY browser_names.role_name;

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

-- Direct and indirect membership in both directions. No rows means no related role.
-- MEMBER and USAGE are available on PostgreSQL 15+; USAGE reports immediately
-- inherited privilege availability, while MEMBER reports membership regardless of INHERIT.
WITH app_role AS (
    SELECT oid, rolname, rolinherit FROM pg_catalog.pg_roles WHERE rolname = 'fairshare_app'
), other_roles AS (
    SELECT r.oid, r.rolname, r.rolinherit, r.rolsuper FROM pg_catalog.pg_roles r, app_role app WHERE r.oid <> app.oid
)
SELECT
    app.rolname AS runtime_role,
    app.rolinherit AS runtime_role_inherit_attribute,
    other_roles.rolname AS related_role,
    other_roles.rolinherit AS related_role_inherit_attribute,
    other_roles.rolsuper AS related_role_is_superuser,
    EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = app.oid AND m.roleid = other_roles.oid) AS direct_outbound_membership,
    EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = other_roles.oid AND m.roleid = app.oid) AS direct_inbound_membership,
    pg_catalog.pg_has_role(app.oid, other_roles.oid, 'MEMBER') AS fairshare_app_member_of_related_role,
    pg_catalog.pg_has_role(other_roles.oid, app.oid, 'MEMBER') AS related_role_member_of_fairshare_app,
    pg_catalog.pg_has_role(app.oid, other_roles.oid, 'USAGE') AS fairshare_app_inherits_related_role_usage,
    pg_catalog.pg_has_role(other_roles.oid, app.oid, 'USAGE') AS related_role_inherits_fairshare_app_usage,
    CASE
        WHEN other_roles.rolsuper
             AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = app.oid AND m.roleid = other_roles.oid)
             AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = other_roles.oid AND m.roleid = app.oid)
            THEN 'PASS (SUPERUSER IMPLICIT — NOT IN pg_auth_members)'
        ELSE 'REVIEW REQUIRED (SEE PG16+ OPTIONS OR BLOCKER)'
    END AS membership_classification
FROM app_role AS app
CROSS JOIN other_roles
WHERE EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = app.oid AND m.roleid = other_roles.oid)
   OR EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = other_roles.oid AND m.roleid = app.oid)
   OR pg_catalog.pg_has_role(app.oid, other_roles.oid, 'MEMBER')
   OR (NOT other_roles.rolsuper AND pg_catalog.pg_has_role(other_roles.oid, app.oid, 'MEMBER'))
   OR pg_catalog.pg_has_role(app.oid, other_roles.oid, 'USAGE')
   OR (NOT other_roles.rolsuper AND pg_catalog.pg_has_role(other_roles.oid, app.oid, 'USAGE'))
ORDER BY other_roles.rolname;

-- PostgreSQL 16+ only: run after version verification to inspect per-membership
-- INHERIT/SET/ADMIN options introduced on pg_auth_members in that version.
SELECT
    granted.rolname AS granted_role,
    member_role.rolname AS member_role,
    grantor.rolname AS grantor_role,
    CASE WHEN m.member = app.oid THEN 'fairshare_app IS MEMBER' ELSE 'ROLE IS MEMBER OF fairshare_app' END AS direction,
    m.admin_option,
    m.inherit_option,
    m.set_option,
    CASE WHEN m.member = app.oid THEN pg_catalog.pg_has_role(m.member, m.roleid, 'SET') END AS fairshare_app_can_set_granted_role,
    CASE WHEN m.roleid = app.oid THEN pg_catalog.pg_has_role(m.member, m.roleid, 'SET') END AS member_can_set_fairshare_app,
    CASE WHEN m.member = app.oid THEN pg_catalog.pg_has_role(m.member, m.roleid, 'USAGE') END AS fairshare_app_has_usage,
    CASE WHEN m.roleid = app.oid THEN pg_catalog.pg_has_role(m.member, m.roleid, 'USAGE') END AS member_has_usage,
    CASE
        WHEN m.roleid = app.oid
             AND member_role.rolname = 'postgres'
             AND grantor.rolname = 'supabase_admin'
             AND m.admin_option IS TRUE
             AND m.inherit_option IS FALSE
             AND m.set_option IS FALSE
             AND NOT pg_catalog.pg_has_role(m.member, m.roleid, 'USAGE')
             AND NOT pg_catalog.pg_has_role(m.member, m.roleid, 'SET')
            THEN 'PASS (VERIFIED POSTGRES ADMIN MEMBERSHIP)'
        ELSE 'BLOCKER'
    END AS membership_status
FROM pg_catalog.pg_auth_members AS m
JOIN pg_catalog.pg_roles AS granted ON granted.oid = m.roleid
JOIN pg_catalog.pg_roles AS member_role ON member_role.oid = m.member
LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = m.grantor
JOIN pg_catalog.pg_roles AS app ON app.rolname = 'fairshare_app'
WHERE m.member = app.oid OR m.roleid = app.oid
ORDER BY direction, granted.rolname, member_role.rolname;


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

-- PostgreSQL 17+ only. Run this statement only when section 1 reports
-- server_version_num >= 170000; MAINTAIN is not referenced in the PG 15-16 base query.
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
    r.oid IS NOT NULL AS role_exists,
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
    END AS service_role_public_maintain_preservation_candidate,
    CASE
        WHEN r.oid IS NULL OR c.oid IS NULL THEN 'NOT VERIFIED'
        WHEN roles.role_name IN ('anon', 'authenticated', 'fairshare_app')
             AND pg_catalog.has_table_privilege(r.rolname, c.oid, 'MAINTAIN') THEN 'BLOCKER'
        WHEN roles.role_name IN ('anon', 'authenticated', 'fairshare_app') THEN 'PASS'
        WHEN roles.role_name = 'service_role'
             AND pg_catalog.has_table_privilege(r.rolname, c.oid, 'MAINTAIN')
             AND EXISTS (
                 SELECT 1 FROM pg_catalog.aclexplode(c.relacl) AS acl
                 WHERE acl.grantee = 0 AND acl.privilege_type = 'MAINTAIN'
             ) THEN 'PRESERVE BEFORE REVOKE'
        ELSE 'REVIEW BASELINE'
    END AS maintain_status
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
-- Explicit creator/scope/object matrix. A missing global function ACL row means
-- PostgreSQL's built-in PUBLIC EXECUTE default is active; it is never reported as clean.
WITH creator_names(creator_name) AS (
    VALUES ('postgres')
), creators AS (
    SELECT creator_names.creator_name, creator.oid AS creator_oid
    FROM creator_names
    LEFT JOIN pg_catalog.pg_roles AS creator ON creator.rolname = creator_names.creator_name
), scopes(scope_oid, scope_name) AS (
    SELECT 0::oid, '<global>'::text
    UNION ALL
    SELECT n.oid, n.nspname
    FROM pg_catalog.pg_namespace AS n
    WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
), object_types(object_code, object_name) AS (
    VALUES ('r'::"char", 'TABLES/VIEWS'), ('S'::"char", 'SEQUENCES'), ('f'::"char", 'FUNCTIONS/ROUTINES')
), matrix AS (
    SELECT creators.creator_name, creators.creator_oid, scopes.scope_oid, scopes.scope_name,
           object_types.object_code, object_types.object_name, d.oid AS default_acl_oid,
           d.defaclacl
    FROM creators
    CROSS JOIN scopes
    CROSS JOIN object_types
    LEFT JOIN pg_catalog.pg_default_acl AS d
      ON d.defaclrole = creators.creator_oid
     AND d.defaclnamespace = scopes.scope_oid
     AND d.defaclobjtype = object_types.object_code
)
SELECT
    'FUTURE OBJECTS (pg_default_acl)'::text AS acl_target_scope,
    matrix.creator_name AS creator_role,
    matrix.creator_oid IS NOT NULL AS creator_role_exists,
    matrix.scope_name AS default_scope,
    matrix.object_name AS object_type,
    matrix.default_acl_oid IS NOT NULL AS custom_default_acl_row_exists,
    CASE WHEN acl.grantee IS NULL THEN '<no explicit ACL entry>'
         WHEN acl.grantee = 0 THEN 'PUBLIC'
         ELSE grantee.rolname
    END AS grantee,
    acl.privilege_type,
    acl.is_grantable,
    CASE WHEN matrix.object_code <> 'f' OR matrix.creator_oid IS NULL THEN NULL
         ELSE (
             NOT EXISTS (
                 SELECT 1 FROM pg_catalog.pg_default_acl AS global_acl
                 WHERE global_acl.defaclrole = matrix.creator_oid
                   AND global_acl.defaclnamespace = 0
                   AND global_acl.defaclobjtype = 'f'
             )
             OR EXISTS (
                 SELECT 1 FROM pg_catalog.pg_default_acl AS global_acl
                 CROSS JOIN LATERAL pg_catalog.aclexplode(global_acl.defaclacl) AS global_entry
                 WHERE global_acl.defaclrole = matrix.creator_oid
                   AND global_acl.defaclnamespace = 0
                   AND global_acl.defaclobjtype = 'f'
                   AND global_entry.grantee = 0
                   AND global_entry.privilege_type = 'EXECUTE'
             )
             OR (matrix.scope_oid <> 0 AND EXISTS (
                 SELECT 1 FROM pg_catalog.pg_default_acl AS schema_acl
                 CROSS JOIN LATERAL pg_catalog.aclexplode(schema_acl.defaclacl) AS schema_entry
                 WHERE schema_acl.defaclrole = matrix.creator_oid
                   AND schema_acl.defaclnamespace = matrix.scope_oid
                   AND schema_acl.defaclobjtype = 'f'
                   AND schema_entry.grantee = 0
                   AND schema_entry.privilege_type = 'EXECUTE'
             ))
         )
    END AS effective_public_execute_default,
    CASE
        WHEN matrix.creator_oid IS NULL THEN 'NOT VERIFIED'
        WHEN matrix.creator_name = 'postgres'
             AND matrix.scope_name = 'public'
             AND acl.grantee IN (0, (SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'anon'),
                                      (SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'authenticated')) THEN 'MIGRATION WILL REVOKE'
        WHEN matrix.creator_name = 'postgres'
             AND matrix.scope_oid = 0
             AND matrix.object_code = 'f'
             AND acl.grantee = 0
             AND acl.privilege_type = 'EXECUTE' THEN 'MIGRATION WILL REVOKE'
        WHEN matrix.creator_name = 'postgres'
             AND matrix.scope_name = 'storage'
             AND matrix.default_acl_oid IS NOT NULL
             AND NOT EXISTS (
                 SELECT 1
                 FROM pg_catalog.pg_default_acl AS s
                 LEFT JOIN LATERAL pg_catalog.aclexplode(s.defaclacl) AS s_acl ON true
                 LEFT JOIN pg_catalog.pg_roles AS s_grantee ON s_grantee.oid = s_acl.grantee
                 WHERE s.defaclrole = matrix.creator_oid
                   AND s.defaclnamespace = matrix.scope_oid
                   AND (
                       s.defaclobjtype NOT IN ('r', 'S', 'f')
                       OR s_acl.grantee IS NULL
                       OR s_acl.grantee = 0
                       OR s_grantee.rolname NOT IN ('postgres', 'anon', 'authenticated', 'service_role')
                       OR s_acl.is_grantable IS DISTINCT FROM false
                       OR (
                           s.defaclobjtype = 'r'
                           AND NOT (
                               s_acl.privilege_type IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER')
                               OR (pg_catalog.current_setting('server_version_num')::integer >= 170000 AND s_acl.privilege_type = 'MAINTAIN')
                           )
                       )
                       OR (
                           s.defaclobjtype = 'S'
                           AND s_acl.privilege_type NOT IN ('SELECT', 'UPDATE', 'USAGE')
                       )
                       OR (
                           s.defaclobjtype = 'f'
                           AND s_acl.privilege_type <> 'EXECUTE'
                       )
                   )
             ) THEN 'SUPABASE-MANAGED BASELINE — PRESERVED.'
        WHEN matrix.creator_name = 'postgres'
             AND matrix.scope_name = 'storage'
             AND matrix.default_acl_oid IS NOT NULL THEN 'BLOCKER'
        WHEN acl.grantee IN (
                 SELECT oid FROM pg_catalog.pg_roles WHERE rolname IN ('anon', 'authenticated')
             ) THEN 'BLOCKER'
        WHEN acl.grantee = 0 THEN 'BLOCKER'
        WHEN matrix.object_code = 'f'
             AND matrix.creator_name = 'postgres'
             AND matrix.scope_name IN ('<global>', 'public')
             AND (
                 NOT EXISTS (
                     SELECT 1 FROM pg_catalog.pg_default_acl AS global_acl
                     WHERE global_acl.defaclrole = matrix.creator_oid
                       AND global_acl.defaclnamespace = 0
                       AND global_acl.defaclobjtype = 'f'
                 )
                 OR EXISTS (
                     SELECT 1 FROM pg_catalog.pg_default_acl AS global_acl
                     CROSS JOIN LATERAL pg_catalog.aclexplode(global_acl.defaclacl) AS global_entry
                     WHERE global_acl.defaclrole = matrix.creator_oid
                       AND global_acl.defaclnamespace = 0
                       AND global_acl.defaclobjtype = 'f'
                       AND global_entry.grantee = 0
                       AND global_entry.privilege_type = 'EXECUTE'
                 )
                 OR (matrix.scope_oid <> 0 AND EXISTS (
                     SELECT 1 FROM pg_catalog.pg_default_acl AS schema_acl
                     CROSS JOIN LATERAL pg_catalog.aclexplode(schema_acl.defaclacl) AS schema_entry
                     WHERE schema_acl.defaclrole = matrix.creator_oid
                       AND schema_acl.defaclnamespace = matrix.scope_oid
                       AND schema_acl.defaclobjtype = 'f'
                       AND schema_entry.grantee = 0
                       AND schema_entry.privilege_type = 'EXECUTE'
                 ))
             ) THEN 'MIGRATION WILL REVOKE'
        WHEN matrix.object_code = 'f'
             AND matrix.creator_name = 'postgres'
             AND matrix.scope_oid <> 0
             AND matrix.scope_name <> 'public'
             AND EXISTS (
                 SELECT 1 FROM pg_catalog.pg_default_acl AS schema_acl
                 CROSS JOIN LATERAL pg_catalog.aclexplode(schema_acl.defaclacl) AS schema_entry
                 WHERE schema_acl.defaclrole = matrix.creator_oid
                   AND schema_acl.defaclnamespace = matrix.scope_oid
                   AND schema_acl.defaclobjtype = 'f'
                   AND schema_entry.grantee = 0
                   AND schema_entry.privilege_type = 'EXECUTE'
             ) THEN 'BLOCKER: UNCHANGED SCHEMA DEFAULT'
        WHEN matrix.object_code = 'f'
             AND matrix.creator_name = 'postgres'
             AND matrix.scope_oid = 0
             AND NOT EXISTS (
                 SELECT 1 FROM pg_catalog.pg_default_acl AS global_acl
                 WHERE global_acl.defaclrole = matrix.creator_oid
                   AND global_acl.defaclnamespace = 0
                   AND global_acl.defaclobjtype = 'f'
             ) THEN 'MIGRATION WILL REVOKE'
        ELSE 'PASS'
    END AS preflight_status
FROM matrix
LEFT JOIN LATERAL pg_catalog.aclexplode(matrix.defaclacl) AS acl ON true
LEFT JOIN pg_catalog.pg_roles AS grantee ON grantee.oid = acl.grantee
ORDER BY matrix.creator_name, matrix.scope_name, matrix.object_name, grantee, acl.privilege_type;

-- Supabase-managed supabase_admin defaults are internal and are not changed or
-- treated as an automatic blocker. Inventory actual owned objects in public.
-- Empty inventory is PASS; an owned object is BLOCKER for extension/admin review;
-- a missing role/catalog evidence is NOT VERIFIED.
WITH admin_role AS (
    SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'supabase_admin'
), owned_objects AS (
    SELECT CASE c.relkind
               WHEN 'r' THEN 'TABLE' WHEN 'p' THEN 'PARTITIONED TABLE'
               WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW'
               WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE'
           END AS object_kind,
           format('%I.%I', n.nspname, c.relname) AS object_name,
           extension.extname AS extension_name
    FROM admin_role a
    JOIN pg_catalog.pg_class c ON c.relowner = a.oid
    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
    LEFT JOIN LATERAL (
        SELECT e.extname
        FROM pg_catalog.pg_depend d
        JOIN pg_catalog.pg_extension e ON e.oid = d.refobjid
        WHERE d.classid = 'pg_catalog.pg_class'::regclass
          AND d.objid = c.oid AND d.deptype = 'e'
        LIMIT 1
    ) extension ON true
    WHERE c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
    UNION ALL
    SELECT CASE p.prokind WHEN 'p' THEN 'PROCEDURE' WHEN 'a' THEN 'AGGREGATE' WHEN 'w' THEN 'WINDOW FUNCTION' ELSE 'FUNCTION' END,
           format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)),
           extension.extname
    FROM admin_role a
    JOIN pg_catalog.pg_proc p ON p.proowner = a.oid
    JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace AND n.nspname = 'public'
    LEFT JOIN LATERAL (
        SELECT e.extname
        FROM pg_catalog.pg_depend d
        JOIN pg_catalog.pg_extension e ON e.oid = d.refobjid
        WHERE d.classid = 'pg_catalog.pg_proc'::regclass
          AND d.objid = p.oid AND d.deptype = 'e'
        LIMIT 1
    ) extension ON true
)
SELECT CASE WHEN NOT EXISTS (SELECT 1 FROM admin_role) THEN 'NOT VERIFIED'
            WHEN EXISTS (SELECT 1 FROM owned_objects) THEN 'BLOCKER'
            ELSE 'PASS'
       END AS inventory_status,
       CASE WHEN NOT EXISTS (SELECT 1 FROM admin_role) THEN 'supabase_admin role is unavailable; ownership inventory cannot be verified.'
            WHEN EXISTS (SELECT 1 FROM owned_objects) THEN 'Objects require extension/administrator review.'
            ELSE 'SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS - no actual owned objects are affected in public.'
       END AS status_detail,
       owned.object_kind,
       owned.object_name,
       COALESCE(owned.extension_name, '<not an extension member>') AS extension_name
FROM (SELECT 1) seed
LEFT JOIN owned_objects owned ON true
ORDER BY owned.object_name;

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
    'EXISTING SEQUENCE OBJECTS'::text AS acl_target_scope,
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

-- Broad, body-free routine inventory for every owner in all non-system schemas.
-- SECURITY DEFINER routines executable by browser roles are marked NEEDS ADMIN REVIEW.
WITH relevant_roles(role_name) AS (
    VALUES ('anon'), ('authenticated'), ('service_role'), ('fairshare_app')
)
SELECT
    n.nspname AS schema_name,
    pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)) AS routine_signature,
    CASE p.prokind
        WHEN 'f' THEN 'function'
        WHEN 'p' THEN 'procedure'
        WHEN 'a' THEN 'aggregate'
        WHEN 'w' THEN 'window function'
        ELSE 'unknown (' || p.prokind::text || ')'
    END AS object_kind,
    owner_role.rolname AS owner,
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
    EXISTS (
        SELECT 1
        FROM pg_catalog.aclexplode(COALESCE(p.proacl, pg_catalog.acldefault('f', p.proowner))) AS acl
        WHERE acl.grantee = 0 AND acl.privilege_type = 'EXECUTE'
    ) AS public_execute_entry,
    relevant_roles.role_name,
    CASE WHEN role.oid IS NULL THEN NULL
         ELSE pg_catalog.has_function_privilege(role.oid, p.oid, 'EXECUTE')
    END AS effective_execute,
    TRUE AS is_non_system_schema,
    (owner_role.rolname <> 'postgres') AS owner_is_not_postgres,
    CASE WHEN p.prosecdef AND relevant_roles.role_name IN ('anon', 'authenticated') AND role.oid IS NOT NULL
              AND pg_catalog.has_function_privilege(role.oid, p.oid, 'EXECUTE')
         THEN 'NEEDS ADMIN REVIEW'
         ELSE 'NO BROWSER EXECUTE REVIEW FLAG'
    END AS security_definer_browser_review
FROM pg_catalog.pg_proc AS p
JOIN pg_catalog.pg_namespace AS n ON n.oid = p.pronamespace
JOIN pg_catalog.pg_roles AS owner_role ON owner_role.oid = p.proowner
JOIN pg_catalog.pg_language AS lang ON lang.oid = p.prolang
CROSS JOIN relevant_roles
LEFT JOIN pg_catalog.pg_roles AS role ON role.rolname = relevant_roles.role_name
WHERE n.nspname !~ '^pg_'
  AND n.nspname <> 'information_schema'
ORDER BY n.nspname, p.proname, routine_signature, relevant_roles.role_name;

-- Detail query for a selected routine after reviewing the broad inventory.
-- Replace the one signature below with the exact routine_signature to inspect.
-- This explicitly selected query reads a body but never invokes the routine.
WITH selected(routine_signature) AS (
    VALUES ('public.fn_task_progress(uuid)'::text)
)
SELECT
    selected.routine_signature AS requested_signature,
    routine.oid IS NOT NULL AS routine_found,
    routine.schema_name,
    routine.routine_name,
    routine.object_kind,
    routine.owner,
    routine.security_definer,
    routine.proconfig,
    CASE WHEN routine.oid IS NULL THEN NULL ELSE pg_catalog.pg_get_functiondef(routine.oid) END AS selected_definition
FROM selected
LEFT JOIN LATERAL (
    SELECT p.oid,
           n.nspname AS schema_name,
           p.proname AS routine_name,
           CASE p.prokind WHEN 'p' THEN 'procedure' WHEN 'a' THEN 'aggregate' WHEN 'w' THEN 'window function' ELSE 'function' END AS object_kind,
           pg_catalog.pg_get_userbyid(p.proowner) AS owner,
           p.prosecdef AS security_definer,
           p.proconfig
    FROM pg_catalog.pg_proc AS p
    JOIN pg_catalog.pg_namespace AS n ON n.oid = p.pronamespace
    WHERE pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid))
          = selected.routine_signature
) AS routine ON true;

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
