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
    $supportsMaintain = $version >= 180000;
    echo 'server_version_num=' . $version . "\n";
    $record('PASS', $supportsMaintain ? 'PostgreSQL 18+ detected; MAINTAIN will be checked.' : 'PostgreSQL 15-17 compatibility mode; MAINTAIN check is omitted.');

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
               EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members m WHERE m.member = r.oid) AS has_membership,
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
            && !fs_runtime_as_bool($target['rolreplication'])
            && !fs_runtime_as_bool($target['has_membership']);
        $record($attrsSafe ? 'PASS' : 'FAIL', 'fairshare_app role attributes and memberships meet the runtime gate.');
        $record(fs_runtime_as_bool($target['can_connect']) ? 'PASS' : 'FAIL', 'fairshare_app has CONNECT on the current database.');
        $record(fs_runtime_as_bool($target['public_usage']) ? 'PASS' : 'FAIL', 'fairshare_app has USAGE on schema public.');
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
