<?php
declare(strict_types=1);

/**
 * Read-only inspection of the PHP connection role and FairShare runtime grants.
 * Run manually after migration 006; this script never prints configuration values.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/runtime_security_verifier_lib.php';

$passed = 0;
$warnings = 0;
$failed = 0;
$pdo = null;

$record = static function (string $status, string $message) use (&$passed, &$warnings, &$failed): void {
    if ($status === 'PASS') {
        $passed++;
    } elseif ($status === 'WARNING') {
        $warnings++;
    } else {
        $failed++;
    }
    echo "[{$status}] {$message}\n";
};

try {
    $pdo = require_db();
    $pdo->beginTransaction();
    $pdo->exec('SET TRANSACTION READ ONLY');

    $version = (int) $pdo->query("SELECT current_setting('server_version_num')::integer")->fetchColumn();
    $versionAssessment = fs_runtime_version_assessment($version);
    $supportsMaintain = $versionAssessment['supports_maintain'];
    $supportsMembershipOptions = $versionAssessment['supports_membership_options'];
    echo 'server_version_num=' . $version . "\n";
    $record($versionAssessment['status'], $versionAssessment['message']);

    $defaultAclRows = null;
    try {
        $defaultAclRows = $pdo->query(<<<'SQL'
            WITH creator_names(creator_role) AS (
                VALUES ('postgres')
            ), creators AS (
                SELECT creator_names.creator_role, creator.oid AS creator_oid
                FROM creator_names
                LEFT JOIN pg_catalog.pg_roles creator ON creator.rolname = creator_names.creator_role
            ), scopes(scope_oid, default_scope) AS (
                SELECT 0::oid, '<global>'::text
                UNION ALL
                SELECT n.oid, n.nspname
                FROM pg_catalog.pg_namespace n
                WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
            ), object_types(object_code, object_type) AS (
                VALUES ('r'::"char", 'TABLES/VIEWS'), ('S'::"char", 'SEQUENCES'), ('f'::"char", 'FUNCTIONS/ROUTINES')
            ), matrix AS (
                SELECT creators.creator_role, creators.creator_oid, scopes.scope_oid,
                       scopes.default_scope, object_types.object_code, object_types.object_type,
                       d.oid AS default_acl_oid, d.defaclacl
                FROM creators
                CROSS JOIN scopes
                CROSS JOIN object_types
                LEFT JOIN pg_catalog.pg_default_acl d
                  ON d.defaclrole = creators.creator_oid
                 AND d.defaclnamespace = scopes.scope_oid
                 AND d.defaclobjtype = object_types.object_code
            )
            SELECT matrix.creator_role,
                   matrix.creator_oid IS NOT NULL AS creator_role_exists,
                   matrix.default_scope,
                   matrix.object_type,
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
                                SELECT 1 FROM pg_catalog.pg_default_acl global_acl
                                WHERE global_acl.defaclrole = matrix.creator_oid
                                  AND global_acl.defaclnamespace = 0
                                  AND global_acl.defaclobjtype = 'f'
                            )
                            OR EXISTS (
                                SELECT 1 FROM pg_catalog.pg_default_acl global_acl
                                CROSS JOIN LATERAL pg_catalog.aclexplode(global_acl.defaclacl) global_entry
                                WHERE global_acl.defaclrole = matrix.creator_oid
                                  AND global_acl.defaclnamespace = 0
                                  AND global_acl.defaclobjtype = 'f'
                                  AND global_entry.grantee = 0
                                  AND global_entry.privilege_type = 'EXECUTE'
                            )
                            OR (matrix.scope_oid <> 0 AND EXISTS (
                                SELECT 1 FROM pg_catalog.pg_default_acl schema_acl
                                CROSS JOIN LATERAL pg_catalog.aclexplode(schema_acl.defaclacl) schema_entry
                                WHERE schema_acl.defaclrole = matrix.creator_oid
                                  AND schema_acl.defaclnamespace = matrix.scope_oid
                                  AND schema_acl.defaclobjtype = 'f'
                                  AND schema_entry.grantee = 0
                                  AND schema_entry.privilege_type = 'EXECUTE'
                            ))
                        )
                   END AS effective_public_execute_default
            FROM matrix
            LEFT JOIN LATERAL pg_catalog.aclexplode(matrix.defaclacl) acl ON true
            LEFT JOIN pg_catalog.pg_roles grantee ON grantee.oid = acl.grantee
            ORDER BY matrix.creator_role, matrix.default_scope, matrix.object_type, grantee, acl.privilege_type
        SQL)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        $defaultAclRows = null;
    }
    foreach (fs_runtime_default_acl_assessment($defaultAclRows, $supportsMaintain) as $creatorRole => $finding) {
        $record($finding['status'], $finding['message']);
    }

    $adminPublicObjectRows = null;
    try {
        $adminPublicObjectRows = $pdo->query(<<<'SQL'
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
                   owned.object_kind, owned.object_name,
                   COALESCE(owned.extension_name, '<not an extension member>') AS extension_name
            FROM (SELECT 1) seed
            LEFT JOIN owned_objects owned ON true
            ORDER BY owned.object_name
        SQL)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        $adminPublicObjectRows = null;
    }
    $adminObjectAssessment = fs_runtime_supabase_admin_object_assessment($adminPublicObjectRows);
    $record($adminObjectAssessment['status'], $adminObjectAssessment['message']);

    $currentStmt = $pdo->query(<<<'SQL'
        SELECT current_user::text AS current_user_name,
               r.rolcanlogin, r.rolsuper, r.rolbypassrls,
               r.rolcreatedb, r.rolcreaterole, r.rolreplication, r.rolinherit
        FROM pg_catalog.pg_roles r
        WHERE r.rolname = current_user
    SQL);
    $current = $currentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($current === null) {
        $record('FAIL', 'Could not resolve current_user metadata.');
    } else {
        echo 'current_user=' . (string) $current['current_user_name'] . "\n";
        $record('PASS', 'Current role attributes are readable.');
        foreach ([
            'rolcanlogin' => true,
            'rolsuper' => false,
            'rolbypassrls' => false,
            'rolcreatedb' => false,
            'rolcreaterole' => false,
            'rolreplication' => false,
        ] as $attribute => $expected) {
            $actual = fs_runtime_as_bool($current[$attribute] ?? null);
            $record($actual === $expected ? 'PASS' : 'FAIL', "current_user {$attribute}=" . ($actual ? 'true' : 'false') . '.');
        }
        $record('PASS', 'current_user INHERIT=' . (fs_runtime_as_bool($current['rolinherit'] ?? null) ? 'true' : 'false') . ' (informational).');
        $isApp = (string) $current['current_user_name'] === 'fairshare_app';
        $record($isApp ? 'PASS' : 'FAIL', 'PHP connection ' . ($isApp ? 'is using' : 'is not using') . ' fairshare_app.');
    }

    $targetStmt = $pdo->prepare(<<<'SQL'
        SELECT r.oid IS NOT NULL AS role_exists,
               r.rolcanlogin, r.rolsuper, r.rolbypassrls, r.rolcreatedb, r.rolcreaterole, r.rolreplication,
               CASE WHEN r.oid IS NULL THEN NULL ELSE has_database_privilege(r.rolname, current_database(), 'CONNECT') END AS can_connect,
               CASE WHEN r.oid IS NULL THEN NULL ELSE has_schema_privilege(r.rolname, 'public', 'USAGE') END AS public_usage
        FROM (SELECT 1) seed
        LEFT JOIN pg_catalog.pg_roles r ON r.rolname = 'fairshare_app'
    SQL);
    $targetStmt->execute();
    $target = $targetStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $appRoleExists = $target !== null && fs_runtime_as_bool($target['role_exists'] ?? false);
    if (!$appRoleExists) {
        $record('FAIL', 'Role fairshare_app does not exist.');
    } else {
        $attrsSafe = fs_runtime_as_bool($target['rolcanlogin'])
            && !fs_runtime_as_bool($target['rolsuper'])
            && !fs_runtime_as_bool($target['rolbypassrls'])
            && !fs_runtime_as_bool($target['rolcreatedb'])
            && !fs_runtime_as_bool($target['rolcreaterole'])
            && !fs_runtime_as_bool($target['rolreplication']);
        $record($attrsSafe ? 'PASS' : 'FAIL', 'fairshare_app role attributes meet the runtime gate.');
        $record(fs_runtime_as_bool($target['can_connect']) ? 'PASS' : 'FAIL', 'fairshare_app has CONNECT on the current database.');
        $record(fs_runtime_as_bool($target['public_usage']) ? 'PASS' : 'FAIL', 'fairshare_app has USAGE on schema public.');
    }

    if ($appRoleExists) {
        $membershipStmt = $pdo->query(<<<'SQL'
            WITH app_role AS (
                SELECT oid, rolinherit FROM pg_catalog.pg_roles WHERE rolname = 'fairshare_app'
            ), other_roles AS (
                SELECT r.oid, r.rolname, r.rolsuper FROM pg_catalog.pg_roles r, app_role app WHERE r.oid <> app.oid
            )
            SELECT app.rolinherit,
                   EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = app.oid) AS direct_outbound,
                   EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.roleid = app.oid) AS direct_inbound,
                   EXISTS (SELECT 1 FROM other_roles r WHERE pg_catalog.pg_has_role(app.oid, r.oid, 'MEMBER')) AS member_outbound,
                   EXISTS (SELECT 1 FROM other_roles r WHERE r.rolsuper IS NOT TRUE AND pg_catalog.pg_has_role(r.oid, app.oid, 'MEMBER')) AS member_inbound,
                   EXISTS (SELECT 1 FROM other_roles r WHERE pg_catalog.pg_has_role(app.oid, r.oid, 'USAGE')) AS usage_outbound,
                   EXISTS (SELECT 1 FROM other_roles r WHERE r.rolsuper IS NOT TRUE AND pg_catalog.pg_has_role(r.oid, app.oid, 'USAGE')) AS usage_inbound,
                   COALESCE((
                       SELECT string_agg(granted.rolname, ', ' ORDER BY granted.rolname)
                       FROM pg_catalog.pg_auth_members m
                       JOIN pg_catalog.pg_roles granted ON granted.oid = m.roleid
                       WHERE m.member = app.oid
                   ), '<none>') AS direct_outbound_roles,
                   COALESCE((
                       SELECT string_agg(member_role.rolname, ', ' ORDER BY member_role.rolname)
                       FROM pg_catalog.pg_auth_members m
                       JOIN pg_catalog.pg_roles member_role ON member_role.oid = m.member
                       WHERE m.roleid = app.oid
                   ), '<none>') AS direct_inbound_roles,
                   COALESCE((
                       SELECT string_agg(r.rolname, ', ' ORDER BY r.rolname)
                       FROM other_roles r WHERE pg_catalog.pg_has_role(app.oid, r.oid, 'MEMBER')
                   ), '<none>') AS reachable_outbound_roles,
                   COALESCE((
                       SELECT string_agg(r.rolname, ', ' ORDER BY r.rolname)
                       FROM other_roles r WHERE r.rolsuper IS NOT TRUE AND pg_catalog.pg_has_role(r.oid, app.oid, 'MEMBER')
                   ), '<none>') AS reachable_inbound_roles
            FROM app_role app
        SQL);
        $membershipEvidence = $membershipStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($membershipEvidence !== null && $supportsMembershipOptions) {
            $membershipSetStmt = $pdo->query(<<<'SQL'
                WITH app_role AS (
                    SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'fairshare_app'
                ), other_roles AS (
                    SELECT r.oid, r.rolname, r.rolsuper FROM pg_catalog.pg_roles r, app_role app WHERE r.oid <> app.oid
                )
                SELECT EXISTS (SELECT 1 FROM other_roles r, app_role a WHERE pg_catalog.pg_has_role(a.oid, r.oid, 'SET')) AS set_outbound,
                       EXISTS (SELECT 1 FROM other_roles r, app_role a WHERE r.rolsuper IS NOT TRUE AND pg_catalog.pg_has_role(r.oid, a.oid, 'SET')) AS set_inbound,
                       COALESCE((SELECT string_agg(r.rolname, ', ' ORDER BY r.rolname) FROM other_roles r, app_role a WHERE pg_catalog.pg_has_role(a.oid, r.oid, 'SET')), '<none>') AS set_outbound_roles,
                       COALESCE((SELECT string_agg(r.rolname, ', ' ORDER BY r.rolname) FROM other_roles r, app_role a WHERE r.rolsuper IS NOT TRUE AND pg_catalog.pg_has_role(r.oid, a.oid, 'SET')), '<none>') AS set_inbound_members
                FROM app_role
            SQL);
            $setEvidence = $membershipSetStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($setEvidence !== null) {
                $membershipEvidence = array_merge($membershipEvidence, $setEvidence);
            }
            $membershipOptionsStmt = $pdo->query(<<<'SQL'
                WITH app_role AS (
                    SELECT oid FROM pg_catalog.pg_roles WHERE rolname = 'fairshare_app'
                )
                SELECT granted.rolname AS granted_role,
                       member_role.rolname AS member_role,
                       grantor.rolname AS grantor_role,
                       m.admin_option,
                       m.inherit_option,
                       m.set_option,
                       pg_catalog.pg_has_role(m.member, m.roleid, 'USAGE') AS effective_usage,
                       pg_catalog.pg_has_role(m.member, m.roleid, 'SET') AS effective_set
                FROM pg_catalog.pg_auth_members m
                CROSS JOIN app_role app
                JOIN pg_catalog.pg_roles granted ON granted.oid = m.roleid
                JOIN pg_catalog.pg_roles member_role ON member_role.oid = m.member
                LEFT JOIN pg_catalog.pg_roles grantor ON grantor.oid = m.grantor
                WHERE m.member = app.oid OR m.roleid = app.oid
                ORDER BY granted.rolname, member_role.rolname
            SQL);
            $membershipEvidence['membership_options'] = $membershipOptionsStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $membershipAssessment = fs_runtime_membership_assessment($membershipEvidence, $supportsMembershipOptions);
        $record($membershipAssessment['status'], $membershipAssessment['message']);
        if ($membershipEvidence !== null) {
            echo 'fairshare_app.rolinherit=' . (fs_runtime_as_bool($membershipEvidence['rolinherit']) ? 'true' : 'false') . "\n";
            if ($membershipAssessment['outbound']) {
                echo 'membership_outbound_direct=' . $membershipEvidence['direct_outbound_roles'] . "\n";
                echo 'membership_outbound_reachable=' . $membershipEvidence['reachable_outbound_roles'] . "\n";
            }
            if ($membershipAssessment['inbound']) {
                echo 'membership_inbound_direct=' . $membershipEvidence['direct_inbound_roles'] . "\n";
                echo 'membership_inbound_reachable=' . $membershipEvidence['reachable_inbound_roles'] . "\n";
            }
            if ($membershipAssessment['outbound'] && $supportsMembershipOptions) {
                echo 'membership_set_outbound=' . ($membershipEvidence['set_outbound_roles'] ?? '<unavailable>') . "\n";
            }
            if ($membershipAssessment['inbound'] && $supportsMembershipOptions) {
                echo 'membership_set_inbound=' . ($membershipEvidence['set_inbound_members'] ?? '<unavailable>') . "\n";
            }
            foreach ($membershipEvidence['membership_options'] ?? [] as $membershipOption) {
                echo 'membership_option=' . (string) $membershipOption['member_role'] . ' -> '
                    . (string) $membershipOption['granted_role']
                    . ' admin=' . (fs_runtime_as_bool($membershipOption['admin_option']) ? 'true' : 'false')
                    . ' inherit=' . (fs_runtime_as_bool($membershipOption['inherit_option']) ? 'true' : 'false')
                    . ' set=' . (fs_runtime_as_bool($membershipOption['set_option']) ? 'true' : 'false')
                    . ' effective_usage=' . (fs_runtime_as_bool($membershipOption['effective_usage']) ? 'true' : 'false')
                    . ' effective_set=' . (fs_runtime_as_bool($membershipOption['effective_set']) ? 'true' : 'false') . "\n";
            }
        }
    }

    $roleExistsStmt = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = :role_name)');
    $browserRoles = [];
    foreach (['anon', 'authenticated'] as $browserRole) {
        $roleExistsStmt->execute(['role_name' => $browserRole]);
        $exists = fs_runtime_as_bool($roleExistsStmt->fetchColumn());
        $record($exists ? 'PASS' : 'FAIL', $exists ? "Browser role {$browserRole} exists." : "Required browser role {$browserRole} is missing.");
        if ($exists) {
            $browserRoles[] = $browserRole;
        }
    }

    $serviceIsolationEvidence = null;
    try {
        $serviceIsolationStmt = $pdo->query(<<<'SQL'
            SELECT browser_names.role_name AS browser_role,
                   browser.oid IS NOT NULL AS browser_role_exists,
                   service_role.oid IS NOT NULL AS service_role_exists,
                   CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
                        ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'MEMBER') END AS browser_is_member_of_service_role,
                   CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
                        ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'USAGE') END AS browser_inherits_service_role_usage,
                   CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
                        ELSE membership.member IS NOT NULL END AS direct_membership_exists,
                   CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
                        ELSE NULL::boolean END AS can_set,
                   grantor.rolname AS direct_membership_grantor,
                   pg_catalog.pg_auth_members.admin_option AS direct_membership_admin_option
            FROM (VALUES ('anon'), ('authenticated')) AS browser_names(role_name)
            LEFT JOIN pg_catalog.pg_roles AS browser ON browser.rolname = browser_names.role_name
            LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
            LEFT JOIN pg_catalog.pg_auth_members AS membership
                   ON membership.member = browser.oid
                  AND membership.roleid = service_role.oid
            LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = membership.grantor
            ORDER BY browser_names.role_name
        SQL);
        $serviceIsolationRows = $serviceIsolationStmt->fetchAll(PDO::FETCH_ASSOC);
        $serviceIsolationEvidence = [];
        foreach ($serviceIsolationRows as $row) {
            $row['member'] = $row['browser_is_member_of_service_role'];
            $row['usage'] = $row['browser_inherits_service_role_usage'];
            $serviceIsolationEvidence[(string) $row['browser_role']] = $row;
        }
        if ($supportsMembershipOptions) {
            $serviceSetStmt = $pdo->query(<<<'SQL'
                SELECT browser_names.role_name AS browser_role,
                       CASE WHEN browser.oid IS NULL OR service_role.oid IS NULL THEN NULL
                            ELSE pg_catalog.pg_has_role(browser.oid, service_role.oid, 'SET') END AS browser_can_set_service_role,
                       membership.admin_option AS direct_membership_admin_option,
                       membership.inherit_option AS direct_membership_inherit_option,
                       membership.set_option AS direct_membership_set_option,
                       grantor.rolname AS direct_membership_grantor
                FROM (VALUES ('anon'), ('authenticated')) AS browser_names(role_name)
                LEFT JOIN pg_catalog.pg_roles AS browser ON browser.rolname = browser_names.role_name
                LEFT JOIN pg_catalog.pg_roles AS service_role ON service_role.rolname = 'service_role'
                LEFT JOIN pg_catalog.pg_auth_members AS membership
                       ON membership.member = browser.oid AND membership.roleid = service_role.oid
                LEFT JOIN pg_catalog.pg_roles AS grantor ON grantor.oid = membership.grantor
                ORDER BY browser_names.role_name
            SQL);
            foreach ($serviceSetStmt->fetchAll(PDO::FETCH_ASSOC) as $setRow) {
                $roleName = (string) $setRow['browser_role'];
                if (isset($serviceIsolationEvidence[$roleName])) {
                    $serviceIsolationEvidence[$roleName]['can_set'] = $setRow['browser_can_set_service_role'];
                }
            }
        }
    } catch (Throwable) {
        $serviceIsolationEvidence = null;
    }
    foreach (fs_runtime_browser_service_role_assessment($serviceIsolationEvidence, $supportsMembershipOptions) as $browserRole => $finding) {
        $record($finding['status'], $finding['message']);
        if (isset($serviceIsolationEvidence[$browserRole])) {
            $evidence = $serviceIsolationEvidence[$browserRole];
            $renderEvidence = static fn(mixed $value): string => $value === null
                ? 'NOT VERIFIED'
                : (fs_runtime_as_bool($value) ? 'true' : 'false');
            echo $browserRole . ' -> service_role direct=' . $renderEvidence($evidence['direct_membership_exists'])
                . ' MEMBER=' . $renderEvidence($evidence['member'])
                . ' USAGE=' . $renderEvidence($evidence['usage']);
            if ($supportsMembershipOptions) {
                echo ' SET=' . $renderEvidence($evidence['can_set'] ?? null);
                if (fs_runtime_as_bool($evidence['direct_membership_exists'] ?? false)) {
                    echo ' direct_admin=' . (fs_runtime_as_bool($evidence['direct_membership_admin_option'] ?? null) ? 'true' : 'false')
                        . ' direct_inherit=' . (fs_runtime_as_bool($evidence['direct_membership_inherit_option'] ?? null) ? 'true' : 'false')
                        . ' direct_set=' . (fs_runtime_as_bool($evidence['direct_membership_set_option'] ?? null) ? 'true' : 'false')
                        . ' grantor=' . (string) ($evidence['direct_membership_grantor'] ?? '<unavailable>');
                }
            }
            echo "\n";
        }
    }

    $objects = fs_runtime_target_objects();
    $relationStmt = $pdo->prepare(<<<'SQL'
        SELECT c.relkind, c.relrowsecurity, c.relforcerowsecurity,
               CASE WHEN c.relkind = 'v'
                    THEN 'security_invoker=true' = ANY(COALESCE(c.reloptions, ARRAY[]::text[]))
                    ELSE NULL
               END AS security_invoker
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relname = :relname
    SQL);
    $appPrivilegeStmt = $pdo->prepare(
        'SELECT pg_catalog.has_table_privilege(:role_name, :object_name, :privilege_name)'
    );
    $browserTableStmt = $pdo->prepare(
        'SELECT pg_catalog.has_table_privilege(:role_name, :object_name, :privilege_name)'
    );
    $serviceMaintainStmt = $supportsMaintain ? $pdo->prepare(<<<'SQL'
        SELECT r.oid IS NOT NULL AS role_exists,
               CASE WHEN r.oid IS NULL THEN NULL
                    ELSE pg_catalog.has_table_privilege(r.rolname, c.oid, 'MAINTAIN')
               END AS effective_maintain
        FROM pg_catalog.pg_roles r
        JOIN pg_catalog.pg_class c ON c.relname = :relname
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
        WHERE r.rolname = 'service_role'
        LIMIT 1
    SQL) : null;
    $browserColumnStmt = $pdo->prepare(<<<'SQL'
        SELECT a.attname AS column_name,
               requested.privilege_name,
               pg_catalog.has_column_privilege(:role_name, c.oid, a.attname, requested.privilege_name) AS effective_privilege
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
        CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS requested(privilege_name)
        WHERE n.nspname = 'public'
          AND c.relname = :relname
          AND a.attnum > 0
          AND NOT a.attisdropped
        ORDER BY a.attnum, requested.privilege_name
    SQL);
    $policyStmt = $pdo->prepare(<<<'SQL'
        SELECT p.policyname,
               p.permissive,
               p.roles = ARRAY['fairshare_app']::name[] AS target_roles_exact,
               p.cmd = 'ALL' AS command_all,
               p.qual IS NOT DISTINCT FROM 'true' AS using_true,
               p.with_check IS NOT DISTINCT FROM 'true' AS with_check_true,
               EXISTS (
                   SELECT 1
                   FROM unnest(p.roles) AS assigned(role_name)
                   LEFT JOIN pg_catalog.pg_roles assigned_role ON assigned_role.rolname = assigned.role_name
                   WHERE assigned.role_name = 'public'
                      OR (assigned_role.oid IS NOT NULL AND EXISTS (
                          SELECT 1 FROM pg_catalog.pg_roles app_role
                          WHERE app_role.rolname = 'fairshare_app'
                            AND pg_catalog.pg_has_role(app_role.oid, assigned_role.oid, 'MEMBER')
                      ))
               ) AS applies_to_fairshare_app
        FROM pg_catalog.pg_policies p
        WHERE p.schemaname = 'public' AND p.tablename = :relname
        ORDER BY p.policyname
    SQL);

    $availableObjects = [];
    $appRelationPrivileges = fs_runtime_relation_privileges($supportsMaintain);
    foreach ($objects as $object => $definition) {
        $relationStmt->execute(['relname' => $object]);
        $relation = $relationStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($relation === null) {
            $record('FAIL', "Required {$definition['kind']} public.{$object} is missing.");
            continue;
        }
        $expectedKind = $definition['kind'] === 'view'
            ? (string) $relation['relkind'] === 'v'
            : in_array((string) $relation['relkind'], ['r', 'p'], true);
        if (!$expectedKind) {
            $record('FAIL', "public.{$object} has unexpected relation kind {$relation['relkind']}.");
            continue;
        }
        $availableObjects[$object] = $definition;

        if ($serviceMaintainStmt instanceof PDOStatement) {
            $serviceMaintainStmt->execute(['relname' => $object]);
            $serviceMaintain = $serviceMaintainStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($serviceMaintain === null || !fs_runtime_as_bool($serviceMaintain['role_exists'] ?? false)
                || !array_key_exists('effective_maintain', $serviceMaintain)
                || $serviceMaintain['effective_maintain'] === null) {
                $record('WARNING', "service_role MAINTAIN on public.{$object} could not be verified; compare with the preflight baseline.");
            } else {
                echo '[INFO] service_role MAINTAIN public.' . $object . '='
                    . (fs_runtime_as_bool($serviceMaintain['effective_maintain']) ? 'true' : 'false')
                    . "; compare with the pre-migration preflight to confirm PUBLIC-derived access was preserved.\n";
            }
        }

        if ($definition['kind'] === 'table') {
            $record(fs_runtime_as_bool($relation['relrowsecurity']) ? 'PASS' : 'FAIL', "RLS is enabled on public.{$object}.");
            $record(!fs_runtime_as_bool($relation['relforcerowsecurity']) ? 'PASS' : 'FAIL', "FORCE RLS is disabled on public.{$object}.");

            $policyStmt->execute(['relname' => $object]);
            $policyAssessment = fs_runtime_policy_assessment($policyStmt->fetchAll(PDO::FETCH_ASSOC));
            if (!$policyAssessment['exists']) {
                $record('FAIL', "Expected fairshare_app_backend_full_access policy is missing on public.{$object}.");
            } elseif (!$policyAssessment['valid']) {
                $record('FAIL', "Expected backend policy on public.{$object} is not PERMISSIVE FOR ALL TO fairshare_app USING (true) WITH CHECK (true).");
            } else {
                $record('PASS', "Expected backend policy on public.{$object} has the exact permissive migration shape.");
            }
            foreach ($policyAssessment['restrictive_policies'] as $policyName) {
                $record('WARNING', "Restrictive policy {$policyName} also applies to fairshare_app on public.{$object}; administrator review is required.");
            }
        } else {
            $record(fs_runtime_as_bool($relation['security_invoker']) ? 'PASS' : 'FAIL',
                fs_runtime_as_bool($relation['security_invoker'])
                    ? "public.{$object} has security_invoker=true."
                    : "public.{$object} exists but security_invoker=false.");
        }

        if ($appRoleExists) {
            foreach ($definition['app_privileges'] as $privilege) {
                $appPrivilegeStmt->execute([
                    'role_name' => 'fairshare_app',
                    'object_name' => 'public.' . $object,
                    'privilege_name' => $privilege,
                ]);
                $value = $appPrivilegeStmt->fetchColumn();
                $record($value === false ? 'WARNING' : (fs_runtime_as_bool($value) ? 'PASS' : 'FAIL'),
                    "fairshare_app {$privilege} public.{$object}.");
            }
        }

        foreach ($browserRoles as $browserRole) {
            $tableEffective = [];
            foreach (fs_runtime_relation_privileges($supportsMaintain) as $privilege) {
                $browserTableStmt->execute([
                    'role_name' => $browserRole,
                    'object_name' => 'public.' . $object,
                    'privilege_name' => $privilege,
                ]);
                $value = $browserTableStmt->fetchColumn();
                $tableEffective[$privilege] = $value === false ? null : $value;
            }
            $browserColumnStmt->execute(['role_name' => $browserRole, 'relname' => $object]);
            $columnRows = $browserColumnStmt->fetchAll(PDO::FETCH_ASSOC);
            $browserFindings = fs_runtime_browser_privilege_findings(
                $browserRole,
                'public.' . $object,
                $tableEffective,
                $columnRows,
                $supportsMaintain
            );
            foreach ($browserFindings as $finding) {
                $record($finding['status'], $finding['message']);
            }
            if ($browserFindings === []) {
                $record('PASS', "{$browserRole} has no effective table/view or column privileges on public.{$object}.");
            }
        }
    }

    $functionStmt = $pdo->prepare(
        'SELECT pg_catalog.has_function_privilege(:role_name, :function_name, :privilege_name)'
    );
    $functionExistsStmt = $pdo->prepare('SELECT pg_catalog.to_regprocedure(:function_name) IS NOT NULL');
    foreach (['public.fn_group_wei_summary(uuid)', 'public.fn_task_progress(uuid)'] as $function) {
        $functionExistsStmt->execute(['function_name' => $function]);
        if (!fs_runtime_as_bool($functionExistsStmt->fetchColumn())) {
            $record('FAIL', "{$function} is missing.");
            continue;
        }
        if ($appRoleExists) {
            $functionStmt->execute(['role_name' => 'fairshare_app', 'function_name' => $function, 'privilege_name' => 'EXECUTE']);
            $record(fs_runtime_as_bool($functionStmt->fetchColumn()) ? 'PASS' : 'FAIL', "fairshare_app EXECUTE {$function}.");
        }
        foreach ($browserRoles as $browserRole) {
            $functionStmt->execute(['role_name' => $browserRole, 'function_name' => $function, 'privilege_name' => 'EXECUTE']);
            $hasExecute = fs_runtime_as_bool($functionStmt->fetchColumn());
            $record(!$hasExecute ? 'PASS' : 'FAIL', "{$browserRole} has no EXECUTE on {$function}.");
        }
    }

    $pdo->commit();
} catch (Throwable) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $record('FAIL', 'Connection or metadata inspection failed. Review protected server logs; no configuration values are displayed.');
}

echo "\nSUMMARY: PASS {$passed}, WARNING {$warnings}, FAIL {$failed}\n";
$blockers = $failed + $warnings;
echo "BLOCKERS: {$blockers}\n";
exit($blockers === 0 ? 0 : 1);
