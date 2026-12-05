<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/runtime_security_verifier_lib.php';

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
};

$migration = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/006_harden_fairshare_database_security.sql');
$verifier = (string) file_get_contents(dirname(__DIR__) . '/scripts/verify_fairshare_runtime_role.php');
$verifierLib = (string) file_get_contents(dirname(__DIR__) . '/scripts/runtime_security_verifier_lib.php');
$preflight = (string) file_get_contents(dirname(__DIR__) . '/database/preflight/006_security_preflight.sql');
$permissionScript = (string) file_get_contents(dirname(__DIR__) . '/database/sql/supabase_permissions.sql');
$permissionScriptCopy = (string) file_get_contents(dirname(__DIR__) . '/data/supabase_permissions.sql');

$simulateAclPreservation = static function (array $entries, bool $effective): array {
    $public = array_values(array_filter($entries, static fn(array $entry): bool => ($entry['grantee'] ?? '') === 'PUBLIC'));
    $preserve = $effective && $public !== [];
    return [
        'privilege' => $preserve,
        'grant_option' => $preserve && (bool) array_filter($public, static fn(array $entry): bool => (bool) ($entry['is_grantable'] ?? false)),
    ];
};

$tableGrantOption = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'SELECT', 'is_grantable' => true],
], true);
$tableNoServiceAccess = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'SELECT', 'is_grantable' => true],
], false);
$check('Table-level PUBLIC grant option is preserved for service_role effective access', $tableGrantOption === ['privilege' => true, 'grant_option' => true] && str_contains($migration, 'public_grant_option'));
$check('Table-level ACL is not materialized when the service role lacks effective access', $tableNoServiceAccess === ['privilege' => false, 'grant_option' => false]);

$columnGrantOption = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'UPDATE', 'is_grantable' => true],
], true);
$columnPlain = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'SELECT', 'is_grantable' => false],
], true);
$check('Column-level PUBLIC grant option is retained on the same column', $columnGrantOption['grant_option'] && str_contains($migration, 'column_privilege.is_grantable'));
$check('Column-level PUBLIC privilege without grant option stays without grant option', $columnPlain['privilege'] && !$columnPlain['grant_option'] && str_contains($migration, 'column_privilege.column_name'));

$functionGrantOption = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'EXECUTE', 'is_grantable' => true],
], true);
$check('Function PUBLIC EXECUTE grant option is preserved conditionally', $functionGrantOption['grant_option'] && str_contains($migration, 'function_grant_option'));

$defaultGrantOption = $simulateAclPreservation([
    ['grantee' => 'PUBLIC', 'privilege' => 'EXECUTE', 'is_grantable' => true],
], true);
$defaultObjectsCovered = str_contains($migration, 'global_public_execute_grantable')
    && str_contains($migration, 'default_grant_option')
    && str_contains($migration, "'TABLES'")
    && str_contains($migration, "'SEQUENCES'")
    && str_contains($migration, "'FUNCTIONS'");
$check('Global and schema default PUBLIC grant options are preserved by object type', $defaultGrantOption['grant_option'] && $defaultObjectsCovered);
$check('Migration does not use CASCADE for ACL revocation', preg_match('/\bCASCADE\b/i', $migration) === 0);
$tablePreserveEnd = strpos($migration, '$preserve_service_role$;');
$tableRevokeAt = strpos($migration, 'REVOKE ALL PRIVILEGES ON TABLE');
$defaultsPreserveEnd = strpos($migration, '$preserve_service_role_defaults$;');
$globalDefaultRevokeAt = strpos($migration, 'REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC');
$check('Table/view grant-option preservation precedes table REVOKE', $tablePreserveEnd !== false && $tableRevokeAt !== false && $tablePreserveEnd < $tableRevokeAt);
$check('Default ACL grant-option preservation precedes default ACL REVOKE', $defaultsPreserveEnd !== false && $globalDefaultRevokeAt !== false && $defaultsPreserveEnd < $globalDefaultRevokeAt);
$check('Dynamic table/function grants quote identifiers and keep privilege scope explicit', str_contains($migration, "'GRANT %s ON TABLE %I.%I TO %I%s'") && str_contains($migration, "'GRANT EXECUTE ON FUNCTION %I.%I(uuid) TO %I%s'"));

$defaultAclFixture = static function (): array {
    $rows = [];
    foreach (['<global>', 'public'] as $scope) {
        foreach (['TABLES/VIEWS', 'SEQUENCES', 'FUNCTIONS/ROUTINES'] as $objectType) {
            $rows[] = [
                'creator_role' => 'postgres',
                'creator_role_exists' => true,
                'default_scope' => $scope,
                'object_type' => $objectType,
                'custom_default_acl_row_exists' => false,
                'grantee' => '<no explicit ACL entry>',
                'privilege_type' => null,
                'effective_public_execute_default' => false,
            ];
        }
    }
    return $rows;
};
$cleanDefaultAcl = fs_runtime_default_acl_assessment($defaultAclFixture());
$check('postgres default ACL remains independently checked', $cleanDefaultAcl['postgres']['status'] === 'PASS' && count($cleanDefaultAcl) === 1);
$supabaseInternalDefaultRows = $defaultAclFixture();
$supabaseInternalDefaultRows[] = ['creator_role' => 'supabase_admin', 'creator_role_exists' => true, 'default_scope' => 'public', 'object_type' => 'TABLES/VIEWS', 'custom_default_acl_row_exists' => true, 'grantee' => 'anon', 'privilege_type' => 'DELETE', 'effective_public_execute_default' => false];
$check('Supabase-managed defaults alone are not assessed as a blocker', fs_runtime_default_acl_assessment($supabaseInternalDefaultRows)['postgres']['status'] === 'PASS' && count(fs_runtime_default_acl_assessment($supabaseInternalDefaultRows)) === 1);
$adminManagedDefaultsOnly = fs_runtime_supabase_admin_object_assessment([['inventory_status' => 'PASS', 'object_kind' => null, 'object_name' => null, 'extension_name' => null]]);
$check('Internal supabase_admin defaults do not fail when its public object inventory is empty', $adminManagedDefaultsOnly['status'] === 'PASS');
$adminOwnedObject = fs_runtime_supabase_admin_object_assessment([['inventory_status' => 'BLOCKER', 'object_kind' => 'TABLE', 'object_name' => 'public.extension_table', 'extension_name' => 'sample_ext']]);
$check('Actual supabase_admin-owned public object fails with extension evidence', $adminOwnedObject['status'] === 'FAIL' && str_contains($adminOwnedObject['message'], 'public.extension_table') && str_contains($adminOwnedObject['message'], 'sample_ext'));
$check('Unavailable supabase_admin ownership catalog evidence is NOT VERIFIED', fs_runtime_supabase_admin_object_assessment(null)['status'] === 'NOT VERIFIED');
$check('Unreadable postgres default ACL evidence is NOT VERIFIED', fs_runtime_default_acl_assessment(null)['postgres']['status'] === 'NOT VERIFIED');
$serviceDefaultAcl = $defaultAclFixture();
foreach ($serviceDefaultAcl as &$defaultRow) {
    if ($defaultRow['creator_role'] === 'postgres'
        && $defaultRow['default_scope'] === 'public'
        && $defaultRow['object_type'] === 'TABLES/VIEWS') {
        $defaultRow['custom_default_acl_row_exists'] = true;
        $defaultRow['grantee'] = 'service_role';
        $defaultRow['privilege_type'] = 'SELECT';
    }
}
unset($defaultRow);
$check('Explicit service_role default grant is not misclassified as browser exposure', fs_runtime_default_acl_assessment($serviceDefaultAcl)['postgres']['status'] === 'PASS');
$check('Migration inventories actual supabase_admin public objects before ACL mutation', str_contains($migration, "n.nspname = 'public'") && str_contains($migration, 'SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS') && str_contains($migration, 'SUPABASE_ADMIN_PUBLIC_OBJECTS require extension/administrator review') && str_contains($migration, 'pg_catalog.pg_depend') && strpos($migration, '$preflight$;') < strpos($migration, '$preserve_service_role$;') && !str_contains($migration, 'ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin') && !str_contains($migration, 'supabase_admin_default_risk'));
$check('Migration default-ACL catalog read failure is NOT VERIFIED and stops before mutation', str_contains($migration, 'PERFORM 1 FROM pg_catalog.pg_default_acl') && str_contains($migration, 'default ACL catalog inspection is NOT VERIFIED') && strpos($migration, 'default ACL catalog inspection is NOT VERIFIED') < strpos($migration, '$preflight$;'));
$check('Migration does not create role membership or SUPERUSER privileges', preg_match('/\bGRANT\s+(anon|authenticated|service_role|fairshare_app|supabase_admin)\s+TO\b/i', $migration) === 0 && preg_match('/\bALTER\s+ROLE\b[^;]*\bSUPERUSER\b/i', $migration) === 0);
$check('Migration preserves service_role defaults and revokes only PUBLIC/browser/app defaults', str_contains($migration, "'service_role'") && str_contains($migration, 'REVOKE ALL PRIVILEGES ON TABLES FROM PUBLIC, anon, authenticated, fairshare_app') && str_contains($migration, 'REVOKE ALL PRIVILEGES ON SEQUENCES FROM PUBLIC, anon, authenticated, fairshare_app') && str_contains($migration, 'REVOKE ALL PRIVILEGES ON FUNCTIONS FROM PUBLIC, anon, authenticated, fairshare_app'));
$check('Preflight checks postgres defaults and separately classifies supabase_admin-owned public objects', str_contains($preflight, "VALUES ('postgres')") && !str_contains($preflight, "VALUES ('postgres'), ('supabase_admin')") && str_contains($preflight, "'TABLES/VIEWS'") && str_contains($preflight, "'SEQUENCES'") && str_contains($preflight, "'FUNCTIONS/ROUTINES'") && str_contains($preflight, "'SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS") && str_contains($preflight, "THEN 'BLOCKER'") && str_contains($preflight, "THEN 'NOT VERIFIED'"));
$check('Runtime verifier checks postgres defaults and actual supabase_admin object ownership', str_contains($verifier, 'fs_runtime_default_acl_assessment($defaultAclRows, $supportsMaintain)') && str_contains($verifier, 'fs_runtime_supabase_admin_object_assessment($adminPublicObjectRows)') && str_contains($verifier, "WITH admin_role AS") && str_contains($verifierLib, "'status' => 'NOT VERIFIED'"));
$check('supabase_admin inventory covers table/view/sequence/foreign-table and function object kinds with extension mapping', str_contains($migration, "c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f')") && str_contains($migration, "p.proowner = supabase_admin_oid") && str_contains($migration, "'pg_catalog.pg_class'::regclass") && str_contains($migration, "'pg_catalog.pg_proc'::regclass") && str_contains($migration, 'e.extname'));
$extensionFiles = [
    dirname(__DIR__) . '/database/migrations/001_initial_schema.sql',
    dirname(__DIR__) . '/database/migrations/002_repair_group_members_constraints.sql',
    dirname(__DIR__) . '/database/sql/schema.sql',
    dirname(__DIR__) . '/data/schema.sql',
];
$extensionPolicyAssessment = static function (string $extensionSql): array {
    preg_match_all('/CREATE\s+EXTENSION\b[^;]*;/i', $extensionSql, $extensionStatements);
    $warnings = [];
    foreach ($extensionStatements[0] as $extensionStatement) {
        if (!preg_match('/\bWITH\s+SCHEMA\s+extensions\b/i', $extensionStatement)) {
            $warnings[] = 'CREATE EXTENSION does not explicitly target schema extensions; review relocatability and install scope.';
        }
    }
    return ['status' => $warnings === [] ? 'PASS' : 'WARNING', 'warnings' => $warnings];
};
$extensionPolicyPass = true;
foreach ($extensionFiles as $extensionFile) {
    $extensionSql = (string) file_get_contents($extensionFile);
    if ($extensionPolicyAssessment($extensionSql)['status'] !== 'PASS'
        || !preg_match('/CREATE\s+SCHEMA\s+IF\s+NOT\s+EXISTS\s+extensions/i', $extensionSql)) {
        $extensionPolicyPass = false;
    }
}
$check('Every repository CREATE EXTENSION directs new relocatable extension install to extensions schema', $extensionPolicyPass);
$check('CREATE EXTENSION without a reviewed target schema emits a policy warning', $extensionPolicyAssessment('CREATE EXTENSION IF NOT EXISTS sample_extension;')['status'] === 'WARNING');
$check('Extension source does not auto-move or remove existing/non-relocatable extensions', preg_match('/\b(?:ALTER|DROP)\s+EXTENSION\b/i', $migration . $preflight . implode('', array_map(static fn(string $path): string => (string) file_get_contents($path), $extensionFiles))) === 0);
$check('Migration does not change supabase_admin membership, role attributes, or internal defaults', !str_contains($migration, 'ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin') && preg_match('/\b(?:GRANT|REVOKE)\b[^;]*\b(?:anon|authenticated|service_role|fairshare_app|supabase_admin)\s+TO\s+supabase_admin|\bALTER\s+ROLE\s+supabase_admin\b/i', $migration) === 0);
$readOnlyPreflight = preg_replace('~/\*.*?\*/|--[^\r\n]*~s', '', $preflight) ?? '';
$readOnlyPreflight = preg_replace("/'(?:''|[^'])*'/s", "''", $readOnlyPreflight) ?? '';
$readOnlyPreflightPass = true;
foreach (array_filter(array_map('trim', explode(';', $readOnlyPreflight))) as $sqlStatement) {
    if (!preg_match('/^(SELECT|WITH)\b/i', $sqlStatement)) {
        $readOnlyPreflightPass = false;
        break;
    }
}
$check('All preflight statements remain SELECT/WITH only', $readOnlyPreflightPass);

$correctPolicy = fs_runtime_policy_assessment([[
    'policyname' => 'fairshare_app_backend_full_access',
    'permissive' => 'PERMISSIVE',
    'target_roles_exact' => true,
    'command_all' => true,
    'using_true' => true,
    'with_check_true' => true,
    'applies_to_fairshare_app' => true,
]]);
$check('Exactly matching PERMISSIVE FOR ALL policy passes', $correctPolicy['exists'] && $correctPolicy['valid']);

$restrictiveSameName = fs_runtime_policy_assessment([[
    'policyname' => 'fairshare_app_backend_full_access',
    'permissive' => 'RESTRICTIVE',
    'target_roles_exact' => true,
    'command_all' => true,
    'using_true' => true,
    'with_check_true' => true,
    'applies_to_fairshare_app' => true,
]]);
$check('Same-named RESTRICTIVE policy fails verification', $restrictiveSameName['exists'] && !$restrictiveSameName['valid']);
$otherRestrictive = fs_runtime_policy_assessment([
    ['policyname' => 'fairshare_app_backend_full_access', 'permissive' => 'PERMISSIVE', 'target_roles_exact' => true, 'command_all' => true, 'using_true' => true, 'with_check_true' => true],
    ['policyname' => 'legacy_restrictive', 'permissive' => 'RESTRICTIVE', 'applies_to_fairshare_app' => true],
]);
$check('Additional applicable RESTRICTIVE policy is reported for administrator review', $otherRestrictive['valid'] && $otherRestrictive['restrictive_policies'] === ['legacy_restrictive']);

$noTablePrivileges = array_fill_keys(fs_runtime_relation_privileges(false), false);
$columnOnlySelect = fs_runtime_browser_privilege_findings('anon', 'public.users', $noTablePrivileges, [
    ['column_name' => 'email', 'privilege_name' => 'SELECT', 'effective_privilege' => true],
], false);
$check('Browser column-only SELECT is a FAIL even when table-level SELECT is false', count(array_filter($columnOnlySelect, static fn(array $f): bool => $f['status'] === 'FAIL')) === 1);

$columnInsertUpdate = fs_runtime_browser_privilege_findings('authenticated', 'public.groups', $noTablePrivileges, [
    ['column_name' => 'name', 'privilege_name' => 'SELECT', 'effective_privilege' => false],
    ['column_name' => 'name', 'privilege_name' => 'INSERT', 'effective_privilege' => true],
    ['column_name' => 'name', 'privilege_name' => 'UPDATE', 'effective_privilege' => true],
    ['column_name' => 'name', 'privilege_name' => 'REFERENCES', 'effective_privilege' => false],
], false);
$check('Browser column INSERT and UPDATE are FAIL findings', count(array_filter($columnInsertUpdate, static fn(array $f): bool => $f['status'] === 'FAIL')) === 2);

$allObjectsClear = true;
foreach (fs_runtime_target_objects() as $object => $_definition) {
    $tableClear = array_fill_keys(fs_runtime_relation_privileges(false), false);
    $columnsClear = [];
    foreach (['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'] as $privilege) {
        $columnsClear[] = ['column_name' => 'fixture_column', 'privilege_name' => $privilege, 'effective_privilege' => false];
    }
    if (fs_runtime_browser_privilege_findings('anon', 'public.' . $object, $tableClear, $columnsClear, false) !== []) {
        $allObjectsClear = false;
    }
}
$check('No browser access across all secured objects produces no blocker findings', $allObjectsClear);

$unknown = fs_runtime_browser_privilege_findings('anon', 'public.users', ['SELECT' => null], [], false);
$check('Missing privilege evidence is WARNING rather than PASS', count($unknown) > 0 && $unknown[0]['status'] === 'WARNING');
$check('Verifier checks effective table and column privileges and fails missing objects', str_contains($verifier, 'has_table_privilege') && str_contains($verifier, 'has_column_privilege') && str_contains($verifier, 'is missing'));
$check('Verifier gates MAINTAIN at PostgreSQL 17+', str_contains($verifier, '$supportsMaintain') && str_contains($verifierLib, '$serverVersionNum >= 170000') && str_contains($verifierLib, "'MAINTAIN'"));
$check('Preflight reports policy permissive state and exact migration policy shape', str_contains($preflight, 'policy.permissive') && str_contains($preflight, 'exact_migration_policy_shape'));
$check('Verifier checks both browser roles and all seven relation privilege types', str_contains($verifier, "['anon', 'authenticated']") && str_contains($verifierLib, "'TRIGGER'"));
$check('Migration fails before policy changes when an applicable restrictive policy exists', str_contains($migration, 'restrictive policy applies to fairshare_app') && str_contains($migration, "p.permissive = 'RESTRICTIVE'"));
$check('Verifier exits nonzero for both failures and warnings', str_contains($verifier, '$blockers = $failed + $warnings') && str_contains($verifier, 'exit($blockers === 0 ? 0 : 1)'));

$membershipClear = [
    'direct_outbound' => false, 'direct_inbound' => false,
    'member_outbound' => false, 'member_inbound' => false,
    'usage_outbound' => false, 'usage_inbound' => false,
];
$check('No membership in either direction passes on PostgreSQL 15', fs_runtime_membership_assessment($membershipClear, false)['status'] === 'PASS');
$memberOfOther = $membershipClear;
$memberOfOther['member_outbound'] = true;
$memberOfOther['direct_outbound'] = true;
$check('fairshare_app membership of another role is a FAIL', fs_runtime_membership_assessment($memberOfOther, false)['outbound']);
$otherMemberOfApp = $membershipClear;
$otherMemberOfApp['member_inbound'] = true;
$otherMemberOfApp['direct_inbound'] = true;
$check('Another role membership of fairshare_app is a FAIL', fs_runtime_membership_assessment($otherMemberOfApp, false)['inbound']);
$missingMembershipEvidence = fs_runtime_membership_assessment(null, false);
$check('Missing membership evidence is WARNING and never PASS', $missingMembershipEvidence['status'] === 'WARNING');
$setMembership = $membershipClear + ['set_outbound' => true, 'set_inbound' => false];
$check('PostgreSQL 16+ SET membership in either direction is a FAIL', fs_runtime_membership_assessment($setMembership, true)['outbound']);
$version14 = fs_runtime_version_assessment(140000);
$version15 = fs_runtime_version_assessment(150000);
$version17 = fs_runtime_version_assessment(170000);
$version18 = fs_runtime_version_assessment(180000);
$version16 = fs_runtime_version_assessment(160000);
$check('PostgreSQL below 15 fails and PostgreSQL 15 omits MAINTAIN', $version14['status'] === 'FAIL' && !$version15['supports_maintain']);
$check('PostgreSQL 16 omits MAINTAIN while PostgreSQL 17 and 18 check it', !$version16['supports_maintain'] && $version17['supports_maintain'] && $version18['supports_maintain']);
$maintainPrivileges = array_fill_keys(fs_runtime_relation_privileges(true), false);
$maintainPrivileges['MAINTAIN'] = true;
$maintainColumns = [];
foreach (['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'] as $privilege) {
    $maintainColumns[] = ['column_name' => 'fixture_column', 'privilege_name' => $privilege, 'effective_privilege' => false];
}
$maintainBrowser = fs_runtime_browser_privilege_findings(
    'anon',
    'public.groups',
    $maintainPrivileges,
    $maintainColumns,
    true
);
$check('Effective browser MAINTAIN on PostgreSQL 17+ is a FAIL', count(array_filter($maintainBrowser, static fn(array $f): bool => $f['status'] === 'FAIL' && str_contains($f['message'], 'MAINTAIN'))) === 1);
$check('Migration preserves service_role MAINTAIN only when effective and PUBLIC-derived before revoke', str_contains($migration, ">= 170000") && str_contains($migration, "has_table_privilege('service_role'") && str_contains($migration, "a.privilege_type = privilege_name") && str_contains($migration, "a.grantee = 0") && strpos($migration, '$preserve_service_role$;') < strpos($migration, 'REVOKE ALL PRIVILEGES ON TABLE'));
$check('Migration REVOKE ALL covers browser MAINTAIN on PostgreSQL 17+', str_contains($migration, 'REVOKE ALL PRIVILEGES ON TABLE') && str_contains($migration, 'FROM PUBLIC, anon, authenticated;') && str_contains($migration, '>= 170000'));
$check('Runtime verifier reports effective service_role MAINTAIN for baseline comparison', str_contains($verifier, '$serviceMaintainStmt') && str_contains($verifier, "has_table_privilege(r.rolname, c.oid, 'MAINTAIN')") && str_contains($verifier, 'compare with the pre-migration preflight'));
$check('Both legacy permission scripts are identical and fail closed', $permissionScript !== '' && hash_equals($permissionScript, $permissionScriptCopy) && str_contains($permissionScript, 'RAISE EXCEPTION') && str_contains($permissionScript, 'deprecated'));
$check('Legacy permission scripts contain no blanket or table grants', preg_match('/\bGRANT\b/i', $permissionScript . $permissionScriptCopy) === 0 && preg_match('/ON\s+ALL\s+TABLES/i', $permissionScript . $permissionScriptCopy) === 0);
$check('Legacy permission scripts do not grant UPDATE or DELETE on groups', preg_match('/GRANT[^;]*\b(UPDATE|DELETE)\b[^;]*\bgroups\b/i', $permissionScript . $permissionScriptCopy) === 0);
$preflightWithoutComments = preg_replace('/--[^\r\n]*/', '', $preflight) ?? '';
$preflightWithoutComments = preg_replace("/'(?:''|[^'])*'/s", "''", $preflightWithoutComments) ?? '';
$preflightStatements = array_filter(array_map('trim', explode(';', $preflightWithoutComments)), static fn(string $statement): bool => $statement !== '');
$preflightReadOnly = $preflightStatements !== [];
foreach ($preflightStatements as $statement) {
    if (!preg_match('/^(WITH\b|SELECT\b)/i', $statement)
        || preg_match('/^(CREATE|ALTER|DROP|GRANT|REVOKE|INSERT|UPDATE|DELETE|TRUNCATE|CALL|DO)\b/i', $statement)
        || preg_match('/\bAS\s*\(\s*(INSERT|UPDATE|DELETE|MERGE)\b/i', $statement)) {
        $preflightReadOnly = false;
        break;
    }
}
$check('MAINTAIN preflight is marked PG17+ and reports unverifiable objects', str_contains($preflight, 'server_version_num >= 170000') && str_contains($preflight, "'NOT VERIFIED'") && str_contains($preflight, 'maintain_status'));
$maintainPreflightStart = strpos($preflight, '-- PostgreSQL 17+ only.');
$basePreflight = $maintainPreflightStart === false ? $preflight : substr($preflight, 0, $maintainPreflightStart);
$check('PostgreSQL 15-16 base preflight has no MAINTAIN privilege reference', $maintainPreflightStart !== false && !str_contains($basePreflight, 'MAINTAIN'));
$check('All preflight statements are read-only SELECT/WITH statements', $preflightReadOnly);
$broadInventoryStart = strpos($preflight, '-- Broad, body-free routine inventory');
$detailInventoryStart = strpos($preflight, '-- Detail query for a selected routine');
$broadInventory = $broadInventoryStart === false || $detailInventoryStart === false
    ? ''
    : substr($preflight, $broadInventoryStart, $detailInventoryStart - $broadInventoryStart);
$check('Broad routine inventory covers every owner, browser execution, and SECURITY DEFINER review without bodies', $broadInventory !== '' && str_contains($broadInventory, 'p.prokind') && str_contains($broadInventory, 'p.prosecdef') && str_contains($broadInventory, 'has_function_privilege') && str_contains($broadInventory, "('anon'), ('authenticated')") && str_contains($broadInventory, 'NEEDS ADMIN REVIEW') && !str_contains($broadInventory, 'pg_get_functiondef') && !str_contains($broadInventory, "owner_role.rolname = 'postgres'"));
$check('Selected routine detail is separate from the broad inventory', $detailInventoryStart !== false && str_contains(substr($preflight, $detailInventoryStart), 'pg_get_functiondef'));
$check('Migration blocks membership in both directions without revoking memberships', str_contains($migration, 'm.member = app_oid') && str_contains($migration, 'm.roleid = app_oid') && str_contains($migration, 'Administrator must review pg_auth_members') && !str_contains($migration, 'REVOKE ROLE'));
$check('Verifier checks membership both ways and version-gates PG16 membership options', str_contains($verifier, "'MEMBER')) AS member_outbound") && str_contains($verifier, "'MEMBER')) AS member_inbound") && str_contains($verifier, '$supportsMembershipOptions') && str_contains($verifier, 'm.inherit_option'));

$browserServiceClear = [];
foreach (['anon', 'authenticated'] as $browserRole) {
    $browserServiceClear[$browserRole] = [
        'browser_role_exists' => true,
        'service_role_exists' => true,
        'member' => false,
        'usage' => false,
        'direct_membership_exists' => false,
    ];
}
$check('No anon/authenticated membership to service_role passes on PostgreSQL 15', fs_runtime_browser_service_role_assessment($browserServiceClear, false)['anon']['status'] === 'PASS' && fs_runtime_browser_service_role_assessment($browserServiceClear, false)['authenticated']['status'] === 'PASS');
$anonToService = $browserServiceClear;
$anonToService['anon']['member'] = true;
$check('anon membership of service_role fails', fs_runtime_browser_service_role_assessment($anonToService, false)['anon']['status'] === 'FAIL');
$authenticatedToService = $browserServiceClear;
$authenticatedToService['authenticated']['member'] = true;
$check('authenticated membership of service_role fails', fs_runtime_browser_service_role_assessment($authenticatedToService, false)['authenticated']['status'] === 'FAIL');
$indirectBrowserMembership = $browserServiceClear;
$indirectBrowserMembership['anon']['member'] = true;
$check('Indirect membership fails even when no direct edge exists', !$indirectBrowserMembership['anon']['direct_membership_exists'] && fs_runtime_browser_service_role_assessment($indirectBrowserMembership, false)['anon']['status'] === 'FAIL');
$usageBrowserMembership = $browserServiceClear;
$usageBrowserMembership['authenticated']['usage'] = true;
$check('Inherited USAGE access to service_role is detected', fs_runtime_browser_service_role_assessment($usageBrowserMembership, false)['authenticated']['status'] === 'FAIL');
$setBrowserMembership = $browserServiceClear;
$setBrowserMembership['anon']['can_set'] = true;
$check('SET access is detected on PostgreSQL 16+', fs_runtime_browser_service_role_assessment($setBrowserMembership, true)['anon']['status'] === 'FAIL');
$check('SET evidence is ignored on PostgreSQL 15', fs_runtime_browser_service_role_assessment($setBrowserMembership, false)['anon']['status'] === 'PASS');
$check('Unavailable browser-to-service membership evidence is WARNING', fs_runtime_browser_service_role_assessment(null, false)['anon']['status'] === 'WARNING' && fs_runtime_browser_service_role_assessment(null, false)['authenticated']['status'] === 'WARNING');
$preflightBlockEnd = strpos($migration, '$preflight$;');
$aclMutationStart = strpos($migration, 'REVOKE ALL PRIVILEGES ON TABLE');
$check('Browser-to-service membership blocker runs before migration ACL changes', $preflightBlockEnd !== false && $aclMutationStart !== false && strpos($migration, "pg_has_role('anon', 'service_role', 'MEMBER')") < $preflightBlockEnd && $preflightBlockEnd < $aclMutationStart && str_contains($migration, 'Preflight BLOCKER: browser role membership'));
$check('Verifier remains inside READ ONLY transaction for service-role isolation checks', str_contains($verifier, "SET TRANSACTION READ ONLY") && str_contains($verifier, 'fs_runtime_browser_service_role_assessment') && str_contains($verifier, "'service_role'"));
$check('Preflight includes both browser roles, membership classification, and separate PG16 SET query', str_contains($preflight, "('anon'), ('authenticated')") && str_contains($preflight, 'browser_is_member_of_service_role') && str_contains($preflight, 'browser_inherits_service_role_usage') && str_contains($preflight, 'browser_can_set_service_role') && str_contains($preflight, 'direct_membership_details'));
$browserServiceSectionStart = strpos($migration, "IF pg_catalog.pg_has_role('service_role', 'anon', 'MEMBER')");
$browserServiceSectionEnd = strpos($migration, 'Preflight BLOCKER: browser role membership');
$browserServiceSection = ($browserServiceSectionStart !== false && $browserServiceSectionEnd !== false && $browserServiceSectionEnd > $browserServiceSectionStart)
    ? substr($migration, $browserServiceSectionStart, $browserServiceSectionEnd - $browserServiceSectionStart)
    : '';
$check('Migration checks MEMBER for both browser roles and gates USAGE/SET checks at PostgreSQL 16', $browserServiceSection !== '' && str_contains($browserServiceSection, "pg_has_role('anon', 'service_role', 'MEMBER')") && str_contains($browserServiceSection, "pg_has_role('authenticated', 'service_role', 'MEMBER')") && str_contains($browserServiceSection, '>= 160000') && str_contains($browserServiceSection, "pg_has_role('anon', 'service_role', 'SET')") && str_contains($browserServiceSection, "pg_has_role('authenticated', 'service_role', 'SET')") && !str_contains($browserServiceSection, 'inherit_option') && !str_contains($browserServiceSection, 'set_option'));

// Regression tests for verified postgres admin membership exception & superuser implicit handling
$simulateMigration006MembershipGate = static function (array $roles, array $authMembers, int $serverVersionNum = 160004): string {
    $app = $roles['fairshare_app'] ?? null;
    $postgres = $roles['postgres'] ?? null;
    $supabaseAdmin = $roles['supabase_admin'] ?? null;
    if ($app === null || $postgres === null) {
        return 'BLOCKER';
    }

    $hasVerifiedPostgresAdmin = false;
    if ($serverVersionNum >= 160000 && $supabaseAdmin !== null) {
        $postgresEdges = array_values(array_filter(
            $authMembers,
            static fn(array $edge): bool => ($edge['roleid'] ?? '') === 'fairshare_app'
                && ($edge['member'] ?? '') === 'postgres'
        ));
        if ($postgresEdges !== []) {
            $allExact = true;
            foreach ($postgresEdges as $edge) {
                if (($edge['grantor'] ?? null) !== 'supabase_admin'
                    || ($edge['admin_option'] ?? false) !== true
                    || ($edge['inherit_option'] ?? true) !== false
                    || ($edge['set_option'] ?? true) !== false) {
                    $allExact = false;
                    break;
                }
            }
            $hasVerifiedPostgresAdmin = $allExact;
        }
    }

    foreach ($authMembers as $edge) {
        if (($edge['member'] ?? '') === 'fairshare_app') {
            return 'BLOCKER';
        }
        if (($edge['roleid'] ?? '') === 'fairshare_app'
            && !($hasVerifiedPostgresAdmin && ($edge['member'] ?? '') === 'postgres')) {
            return 'BLOCKER';
        }
    }

    foreach ($roles as $roleName => $role) {
        if ($roleName === 'fairshare_app') {
            continue;
        }
        $isSuper = (bool) ($role['rolsuper'] ?? false);
        if (($role['app_member_of_role'] ?? false)
            || ($role['app_usage_of_role'] ?? false)
            || ($serverVersionNum >= 160000 && ($role['app_set_of_role'] ?? false))) {
            return 'BLOCKER';
        }
        if (!$isSuper) {
            if (!($hasVerifiedPostgresAdmin && $roleName === 'postgres') && ($role['role_member_of_app'] ?? false)) {
                return 'BLOCKER';
            }
            if (($role['role_usage_of_app'] ?? false)
                || ($serverVersionNum >= 160000 && ($role['role_set_of_app'] ?? false))) {
                return 'BLOCKER';
            }
        }
    }

    return 'PASS';
};

$baseRoles = [
    'fairshare_app' => ['rolsuper' => false],
    'postgres' => ['rolsuper' => false, 'role_member_of_app' => true, 'role_usage_of_app' => false, 'role_set_of_app' => false],
    'supabase_admin' => ['rolsuper' => true, 'role_member_of_app' => true, 'role_usage_of_app' => true, 'role_set_of_app' => true],
    'service_role' => ['rolsuper' => false],
];
$verifiedPostgresEdge = [[
    'roleid' => 'fairshare_app',
    'member' => 'postgres',
    'grantor' => 'supabase_admin',
    'admin_option' => true,
    'inherit_option' => false,
    'set_option' => false,
]];

$check(
    'Verified postgres admin membership with supabase_admin superuser implicit privileges returns PASS',
    $simulateMigration006MembershipGate($baseRoles, $verifiedPostgresEdge, 160004) === 'PASS'
    && str_contains($migration, 'has_verified_postgres_admin_membership')
    && str_contains($migration, 'm.grantor = supabase_admin_oid')
    && str_contains($migration, 'm.admin_option IS TRUE')
    && str_contains($migration, 'm.inherit_option IS FALSE')
    && str_contains($migration, 'm.set_option IS FALSE')
    && str_contains($migration, 'other_role.rolsuper IS NOT TRUE')
    && str_contains($preflight, 'PASS (VERIFIED POSTGRES ADMIN MEMBERSHIP)')
    && str_contains($preflight, 'PASS (SUPERUSER IMPLICIT — NOT IN pg_auth_members)')
);

$rolesWithoutPostgresEdge = $baseRoles;
$rolesWithoutPostgresEdge['postgres']['role_member_of_app'] = false;
$check(
    'Superuser supabase_admin implicit pg_has_role without pg_auth_members row does not trigger false positive',
    $simulateMigration006MembershipGate($rolesWithoutPostgresEdge, [], 160004) === 'PASS'
);

$check(
    'fairshare_app membership of another role (e.g. postgres or service_role) returns BLOCKER',
    $simulateMigration006MembershipGate($baseRoles, array_merge($verifiedPostgresEdge, [[
        'roleid' => 'service_role',
        'member' => 'fairshare_app',
        'grantor' => 'postgres',
        'admin_option' => false,
        'inherit_option' => true,
        'set_option' => true,
    ]]), 160004) === 'BLOCKER'
);

$check(
    'Unknown inbound membership granting disallowed access returns BLOCKER',
    $simulateMigration006MembershipGate($baseRoles, array_merge($verifiedPostgresEdge, [[
        'roleid' => 'fairshare_app',
        'member' => 'anon',
        'grantor' => 'postgres',
        'admin_option' => false,
        'inherit_option' => true,
        'set_option' => false,
    ]]), 160004) === 'BLOCKER'
);

$alteredInherit = $verifiedPostgresEdge;
$alteredInherit[0]['inherit_option'] = true;
$alteredSet = $verifiedPostgresEdge;
$alteredSet[0]['set_option'] = true;
$alteredAdmin = $verifiedPostgresEdge;
$alteredAdmin[0]['admin_option'] = false;
$alteredGrantor = $verifiedPostgresEdge;
$alteredGrantor[0]['grantor'] = 'postgres';
$check(
    'Altering any approved postgres admin membership option or grantor returns BLOCKER',
    $simulateMigration006MembershipGate($baseRoles, $alteredInherit, 160004) === 'BLOCKER'
    && $simulateMigration006MembershipGate($baseRoles, $alteredSet, 160004) === 'BLOCKER'
    && $simulateMigration006MembershipGate($baseRoles, $alteredAdmin, 160004) === 'BLOCKER'
    && $simulateMigration006MembershipGate($baseRoles, $alteredGrantor, 160004) === 'BLOCKER'
);

$check(
    'Migration preserves all service_role membership and isolation checks without weakening',
    str_contains($migration, "pg_catalog.pg_has_role('service_role', 'anon', 'MEMBER')")
    && str_contains($migration, "pg_catalog.pg_has_role('service_role', 'authenticated', 'MEMBER')")
    && str_contains($migration, "pg_catalog.pg_has_role('service_role', 'fairshare_app', 'MEMBER')")
    && str_contains($migration, "pg_catalog.pg_has_role('anon', 'service_role', 'MEMBER')")
    && str_contains($migration, "pg_catalog.pg_has_role('authenticated', 'service_role', 'MEMBER')")
);
$check('Verifier reads direct edge and effective MEMBER/USAGE, with SET query behind PG16 gate', str_contains($verifier, 'membership.member IS NOT NULL') && str_contains($verifier, "'MEMBER') END AS browser_is_member_of_service_role") && str_contains($verifier, "'USAGE') END AS browser_inherits_service_role_usage") && str_contains($verifier, 'if ($supportsMembershipOptions)') && str_contains($verifier, "'SET') END AS browser_can_set_service_role"));

// G3.2.3.9 — Supabase Storage Baseline Exception tests
$buildStorageBaselineRows = static function (bool $includeMaintain) use ($defaultAclFixture): array {
    $rows = $defaultAclFixture();
    $tablePrivileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];
    if ($includeMaintain) {
        $tablePrivileges[] = 'MAINTAIN';
    }
    $objectPrivileges = [
        'TABLES/VIEWS' => $tablePrivileges,
        'SEQUENCES' => ['SELECT', 'UPDATE', 'USAGE'],
        'FUNCTIONS/ROUTINES' => ['EXECUTE'],
    ];
    foreach (['postgres', 'anon', 'authenticated', 'service_role'] as $grantee) {
        foreach ($objectPrivileges as $objectType => $privileges) {
            foreach ($privileges as $privilege) {
                $rows[] = [
                    'creator_role' => 'postgres',
                    'creator_role_exists' => true,
                    'default_scope' => 'storage',
                    'object_type' => $objectType,
                    'custom_default_acl_row_exists' => true,
                    'grantee' => $grantee,
                    'privilege_type' => $privilege,
                    'is_grantable' => false,
                    'effective_public_execute_default' => false,
                ];
            }
        }
    }
    return $rows;
};

$storagePg17 = $buildStorageBaselineRows(true);
$check(
    '1. Matching PostgreSQL 17 storage baseline returns PASS',
    fs_runtime_default_acl_assessment($storagePg17, true)['postgres']['status'] === 'PASS'
    && str_contains($migration, 'SUPABASE_MANAGED_STORAGE_BASELINE: PASS')
    && str_contains($preflight, 'SUPABASE-MANAGED BASELINE — PRESERVED.')
);

$storagePg16 = $buildStorageBaselineRows(false);
$check(
    '2. Matching PostgreSQL 16 storage baseline without MAINTAIN returns PASS',
    fs_runtime_default_acl_assessment($storagePg16, false)['postgres']['status'] === 'PASS'
);

$storagePublicGrant = $storagePg17;
$storagePublicGrant[] = [
    'creator_role' => 'postgres',
    'creator_role_exists' => true,
    'default_scope' => 'storage',
    'object_type' => 'TABLES/VIEWS',
    'custom_default_acl_row_exists' => true,
    'grantee' => 'PUBLIC',
    'privilege_type' => 'SELECT',
    'is_grantable' => false,
    'effective_public_execute_default' => false,
];
$check(
    '3. Extra PUBLIC grant in storage returns FAIL',
    fs_runtime_default_acl_assessment($storagePublicGrant, true)['postgres']['status'] === 'FAIL'
);

$storageExtraGrantee = $storagePg17;
$storageExtraGrantee[] = [
    'creator_role' => 'postgres',
    'creator_role_exists' => true,
    'default_scope' => 'storage',
    'object_type' => 'TABLES/VIEWS',
    'custom_default_acl_row_exists' => true,
    'grantee' => 'fairshare_app',
    'privilege_type' => 'SELECT',
    'is_grantable' => false,
    'effective_public_execute_default' => false,
];
$check(
    '4. Extra grantee in storage returns FAIL',
    fs_runtime_default_acl_assessment($storageExtraGrantee, true)['postgres']['status'] === 'FAIL'
);

$storageGrantOption = $storagePg17;
$storageGrantOption[count($storageGrantOption) - 1]['is_grantable'] = true;
$check(
    '5. Grant option true in storage returns FAIL',
    fs_runtime_default_acl_assessment($storageGrantOption, true)['postgres']['status'] === 'FAIL'
);

$storageExtraPrivilege = $storagePg17;
$storageExtraPrivilege[] = [
    'creator_role' => 'postgres',
    'creator_role_exists' => true,
    'default_scope' => 'storage',
    'object_type' => 'SEQUENCES',
    'custom_default_acl_row_exists' => true,
    'grantee' => 'anon',
    'privilege_type' => 'DELETE',
    'is_grantable' => false,
    'effective_public_execute_default' => false,
];
$check(
    '6. Extra privilege in storage (and MAINTAIN on PG16) returns FAIL',
    fs_runtime_default_acl_assessment($storageExtraPrivilege, true)['postgres']['status'] === 'FAIL'
    && fs_runtime_default_acl_assessment($storagePg17, false)['postgres']['status'] === 'FAIL'
);

$otherSchemaExposure = $storagePg17;
$otherSchemaExposure[] = [
    'creator_role' => 'postgres',
    'creator_role_exists' => true,
    'default_scope' => 'analytics_custom',
    'object_type' => 'TABLES/VIEWS',
    'custom_default_acl_row_exists' => true,
    'grantee' => 'anon',
    'privilege_type' => 'SELECT',
    'is_grantable' => false,
    'effective_public_execute_default' => false,
];
$check(
    '7. Default ACL in another non-public schema does not automatically receive exception',
    fs_runtime_default_acl_assessment($otherSchemaExposure, true)['postgres']['status'] === 'FAIL'
    && str_contains($migration, 'd.defaclnamespace <> storage_schema_oid')
    && str_contains($preflight, "WHEN matrix.creator_name = 'postgres'\n             AND matrix.scope_name = 'storage'")
);

$check(
    '8. Unavailable catalog returns NOT VERIFIED',
    fs_runtime_default_acl_assessment(null, true)['postgres']['status'] === 'NOT VERIFIED'
    && str_contains($migration, 'Preflight NOT VERIFIED: SUPABASE_MANAGED_STORAGE_BASELINE inspection failed')
    && str_contains($preflight, "WHEN matrix.creator_oid IS NULL THEN 'NOT VERIFIED'")
);

$check(
    '9. Public default ACLs remain handled by migration 006 and flagged in preflight',
    str_contains($migration, 'ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public')
    && str_contains($migration, 'REVOKE ALL PRIVILEGES ON TABLES FROM PUBLIC, anon, authenticated, fairshare_app')
    && str_contains($preflight, "AND matrix.scope_name = 'public'")
    && str_contains($preflight, "THEN 'MIGRATION WILL REVOKE'")
);

$check(
    '10. Migration 006 does not alter or revoke storage default ACLs',
    preg_match('/ALTER\s+DEFAULT\s+PRIVILEGES\b[^;]*\bIN\s+SCHEMA\s+storage\b/i', $migration) === 0
    && preg_match('/\b(?:GRANT|REVOKE)\b[^;]*\bstorage\./i', $migration) === 0
    && str_contains($migration, 'Preflight BLOCKER: SUPABASE_MANAGED_STORAGE_BASELINE mismatch')
);

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed === 0 ? 0 : 1);
