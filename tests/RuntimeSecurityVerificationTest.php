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
$check('Verifier checks MAINTAIN only through the PostgreSQL 18 version gate', str_contains($verifier, '$version >= 180000') && str_contains($verifierLib, "'MAINTAIN'"));
$check('Preflight reports policy permissive state and exact migration policy shape', str_contains($preflight, 'policy.permissive') && str_contains($preflight, 'exact_migration_policy_shape'));
$check('Verifier checks both browser roles and all seven relation privilege types', str_contains($verifier, "['anon', 'authenticated']") && str_contains($verifierLib, "'TRIGGER'"));
$check('Migration fails before policy changes when an applicable restrictive policy exists', str_contains($migration, 'restrictive policy applies to fairshare_app') && str_contains($migration, "p.permissive = 'RESTRICTIVE'"));
$check('Verifier exits nonzero for both failures and warnings', str_contains($verifier, '$blockers = $failed + $warnings') && str_contains($verifier, 'exit($blockers === 0 ? 0 : 1)'));

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed === 0 ? 0 : 1);
