<?php
declare(strict_types=1);

/** Pure helpers shared by the read-only verifier and its fixture-based tests. */
function fs_runtime_target_objects(): array
{
    return [
        'users' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE']],
        'groups' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT']],
        'group_members' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE']],
        'tasks' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE']],
        'telemetry_logs' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE']],
        'notifications' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE']],
        'otp_codes' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE']],
        'user_integrations' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE']],
        'github_user_accounts' => ['kind' => 'table', 'app_privileges' => ['SELECT', 'INSERT', 'UPDATE']],
        'github_app_installations' => ['kind' => 'table', 'app_privileges' => []],
        'github_repositories' => ['kind' => 'table', 'app_privileges' => []],
        'github_sync_state' => ['kind' => 'table', 'app_privileges' => []],
        'v_class_overview' => ['kind' => 'view', 'app_privileges' => ['SELECT']],
        'v_task_activity_summary' => ['kind' => 'view', 'app_privileges' => ['SELECT']],
        'v_team_contribution_summary' => ['kind' => 'view', 'app_privileges' => ['SELECT']],
    ];
}

function fs_runtime_relation_privileges(bool $supportsMaintain): array
{
    $privileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];
    if ($supportsMaintain) {
        $privileges[] = 'MAINTAIN';
    }
    return $privileges;
}

function fs_runtime_as_bool(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    return in_array(strtolower((string) $value), ['1', 't', 'true', 'yes', 'on'], true);
}

function fs_runtime_version_assessment(int $serverVersionNum): array
{
    if ($serverVersionNum < 150000) {
        return [
            'status' => 'FAIL',
            'supports_maintain' => false,
            'supports_membership_options' => false,
            'message' => 'PostgreSQL 15 or newer is required by migration 006.',
        ];
    }
    return [
        'status' => 'PASS',
        'supports_maintain' => $serverVersionNum >= 170000,
        'supports_membership_options' => $serverVersionNum >= 160000,
        'message' => $serverVersionNum >= 170000
            ? 'PostgreSQL 17+ detected; MAINTAIN will be checked.'
            : 'PostgreSQL 15-16 compatibility mode; MAINTAIN check is omitted.',
    ];
}

/** Evaluate future-object ACLs separately from effective ACLs on existing objects. */
function fs_runtime_default_acl_assessment(?array $rows, bool $supportsMaintain = false): array
{
    $storageAllowedGrantees = ['postgres', 'anon', 'authenticated', 'service_role'];
    $storageAllowedPrivileges = [
        'TABLES/VIEWS' => fs_runtime_relation_privileges($supportsMaintain),
        'SEQUENCES' => ['SELECT', 'UPDATE', 'USAGE'],
        'FUNCTIONS/ROUTINES' => ['EXECUTE'],
    ];
    $assessment = [];
    foreach (['postgres'] as $creator) {
        if ($rows === null || $rows === []) {
            $assessment[$creator] = [
                'status' => 'NOT VERIFIED',
                'message' => "Default ACL evidence for creator {$creator} is unavailable.",
                'risks' => [],
            ];
            continue;
        }

        $creatorRows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => (string) ($row['creator_role'] ?? '') === $creator
        ));
        if ($creatorRows === []) {
            $assessment[$creator] = [
                'status' => 'NOT VERIFIED',
                'message' => "Default ACL evidence for creator {$creator} was not returned.",
                'risks' => [],
            ];
            continue;
        }

        $notVerified = false;
        $risks = [];
        $seen = [];
        foreach ($creatorRows as $row) {
            if (!array_key_exists('creator_role_exists', $row)
                || $row['creator_role_exists'] === null
                || !fs_runtime_as_bool($row['creator_role_exists'])) {
                $notVerified = true;
                continue;
            }
            foreach (['default_scope', 'object_type', 'custom_default_acl_row_exists', 'effective_public_execute_default'] as $required) {
                if (!array_key_exists($required, $row)
                    || ($required === 'custom_default_acl_row_exists' && $row[$required] === null)
                    || ($required === 'effective_public_execute_default'
                        && strtolower((string) ($row['object_type'] ?? '')) === 'functions/routines'
                        && $row[$required] === null)) {
                    $notVerified = true;
                }
            }

            $scope = (string) ($row['default_scope'] ?? '<unknown>');
            $objectType = (string) ($row['object_type'] ?? '<unknown>');
            $seen[$scope][$objectType] = true;
            $grantee = (string) ($row['grantee'] ?? '');
            $isCustomRow = fs_runtime_as_bool($row['custom_default_acl_row_exists'] ?? false);
            $privilegeType = strtoupper((string) ($row['privilege_type'] ?? ''));

            if ($creator === 'postgres' && $scope === 'storage' && $isCustomRow) {
                if (!in_array($grantee, $storageAllowedGrantees, true)) {
                    $risks[] = "{$scope} {$objectType} grants {$grantee} {$row['privilege_type']}";
                }
                if (fs_runtime_as_bool($row['is_grantable'] ?? false)) {
                    $risks[] = "{$scope} {$objectType} grants {$grantee} {$row['privilege_type']} WITH GRANT OPTION";
                }
                if (!isset($storageAllowedPrivileges[$objectType])
                    || !in_array($privilegeType, $storageAllowedPrivileges[$objectType], true)) {
                    $risks[] = "{$scope} {$objectType} has disallowed privilege {$privilegeType} for {$grantee}";
                }
                if (strtolower($objectType) === 'functions/routines'
                    && fs_runtime_as_bool($row['effective_public_execute_default'] ?? false)) {
                    $risks[] = "{$scope} FUNCTIONS/ROUTINES have effective PUBLIC EXECUTE";
                }
                continue;
            }

            if (in_array(strtolower($grantee), ['public', 'anon', 'authenticated'], true)) {
                $risks[] = "{$scope} {$objectType} grants {$grantee} {$row['privilege_type']}";
            }
            if (strtolower($objectType) === 'functions/routines'
                && fs_runtime_as_bool($row['effective_public_execute_default'] ?? false)) {
                $risks[] = "{$scope} FUNCTIONS/ROUTINES have effective PUBLIC EXECUTE";
            }
        }
        foreach (['<global>', 'public'] as $requiredScope) {
            foreach (['TABLES/VIEWS', 'SEQUENCES', 'FUNCTIONS/ROUTINES'] as $requiredType) {
                if (!isset($seen[$requiredScope][$requiredType])) {
                    $notVerified = true;
                }
            }
        }
        $risks = array_values(array_unique($risks));
        if ($risks !== []) {
            $assessment[$creator] = [
                'status' => 'FAIL',
                'message' => "Creator {$creator} has unsafe future-object defaults: " . implode('; ', $risks),
                'risks' => $risks,
            ];
        } elseif ($notVerified) {
            $assessment[$creator] = [
                'status' => 'NOT VERIFIED',
                'message' => "Default ACL evidence for creator {$creator} is incomplete.",
                'risks' => [],
            ];
        } else {
            $assessment[$creator] = [
                'status' => 'PASS',
                'message' => "No PUBLIC, anon, authenticated, or effective PUBLIC EXECUTE default was found for creator {$creator}.",
                'risks' => [],
            ];
        }
    }
    return $assessment;
}

/** Supabase-managed defaults are immutable here; assess only actual public ownership. */
function fs_runtime_supabase_admin_object_assessment(?array $rows): array
{
    if ($rows === null || $rows === []) {
        return ['status' => 'NOT VERIFIED', 'objects' => [], 'message' => 'supabase_admin public-object ownership evidence is unavailable.'];
    }

    $objects = [];
    $inventoryStatus = null;
    foreach ($rows as $row) {
        $status = strtoupper((string) ($row['inventory_status'] ?? ''));
        if (!in_array($status, ['PASS', 'BLOCKER', 'NOT VERIFIED'], true)) {
            return ['status' => 'NOT VERIFIED', 'objects' => [], 'message' => 'supabase_admin public-object inventory status is missing or invalid.'];
        }
        $inventoryStatus = $status;
        if (isset($row['object_name']) && (string) $row['object_name'] !== '') {
            $objects[] = trim(
                (string) ($row['object_kind'] ?? 'OBJECT') . ' ' . (string) $row['object_name']
                . ' (extension: ' . (string) ($row['extension_name'] ?? 'unknown') . ')'
            );
        }
    }

    $objects = array_values(array_unique($objects));
    if ($inventoryStatus === 'NOT VERIFIED') {
        return ['status' => 'NOT VERIFIED', 'objects' => $objects, 'message' => 'supabase_admin public-object inventory could not be verified.'];
    }
    if ($objects !== [] || $inventoryStatus === 'BLOCKER') {
        return ['status' => 'FAIL', 'objects' => $objects, 'message' => 'SUPABASE_ADMIN_PUBLIC_OBJECTS: BLOCKER — ' . implode('; ', $objects)];
    }
    if ($inventoryStatus !== 'PASS') {
        return ['status' => 'NOT VERIFIED', 'objects' => [], 'message' => 'supabase_admin public-object inventory is incomplete.'];
    }
    return ['status' => 'PASS', 'objects' => [], 'message' => 'SUPABASE_ADMIN_PUBLIC_OBJECTS: PASS — no actual owned objects are affected in public.'];
}

/** Membership in either direction is a blocker; absent evidence is never a pass. */
function fs_runtime_membership_assessment(?array $evidence, bool $supportsSet): array
{
    if ($evidence === null) {
        return ['status' => 'WARNING', 'outbound' => false, 'inbound' => false, 'message' => 'Role membership evidence could not be read.'];
    }
    $required = ['direct_outbound', 'direct_inbound', 'member_outbound', 'member_inbound', 'usage_outbound', 'usage_inbound'];
    if ($supportsSet) {
        $required[] = 'set_outbound';
        $required[] = 'set_inbound';
    }
    foreach ($required as $key) {
        if (!array_key_exists($key, $evidence) || $evidence[$key] === null) {
            return ['status' => 'WARNING', 'outbound' => false, 'inbound' => false, 'message' => "Role membership evidence {$key} is missing."];
        }
    }
    $outbound = fs_runtime_as_bool($evidence['direct_outbound'])
        || fs_runtime_as_bool($evidence['member_outbound'])
        || fs_runtime_as_bool($evidence['usage_outbound'])
        || ($supportsSet && fs_runtime_as_bool($evidence['set_outbound']));
    $inbound = fs_runtime_as_bool($evidence['direct_inbound'])
        || fs_runtime_as_bool($evidence['member_inbound'])
        || fs_runtime_as_bool($evidence['usage_inbound'])
        || ($supportsSet && fs_runtime_as_bool($evidence['set_inbound']));

    // On PostgreSQL 16+, allow only the exact Supabase-managed administrative edge
    // (fairshare_app granted to postgres by supabase_admin with ADMIN OPTION only,
    // INHERIT FALSE, SET FALSE) when no USAGE/SET or other inbound/outbound role exists.
    $verifiedPostgresAdminOnly = false;
    if ($supportsSet
        && !$outbound
        && !fs_runtime_as_bool($evidence['usage_inbound'])
        && !fs_runtime_as_bool($evidence['set_inbound'])
        && isset($evidence['membership_options'])
        && is_array($evidence['membership_options'])
        && count($evidence['membership_options']) === 1) {
        $edge = $evidence['membership_options'][0];
        $isExactAdminEdge = (string) ($edge['granted_role'] ?? '') === 'fairshare_app'
            && (string) ($edge['member_role'] ?? '') === 'postgres'
            && (string) ($edge['grantor_role'] ?? '') === 'supabase_admin'
            && fs_runtime_as_bool($edge['admin_option'] ?? false)
            && !fs_runtime_as_bool($edge['inherit_option'] ?? true)
            && !fs_runtime_as_bool($edge['set_option'] ?? true)
            && !fs_runtime_as_bool($edge['effective_usage'] ?? false)
            && !fs_runtime_as_bool($edge['effective_set'] ?? false);
        $directInboundRoles = trim((string) ($evidence['direct_inbound_roles'] ?? 'postgres'));
        $reachableInboundRoles = trim((string) ($evidence['reachable_inbound_roles'] ?? 'postgres'));
        if ($isExactAdminEdge
            && ($directInboundRoles === 'postgres' || $directInboundRoles === '<none>')
            && ($reachableInboundRoles === 'postgres' || $reachableInboundRoles === '<none>')) {
            $verifiedPostgresAdminOnly = true;
            $inbound = false;
        }
    }

    return [
        'status' => ($outbound || $inbound) ? 'FAIL' : 'PASS',
        'outbound' => $outbound,
        'inbound' => $inbound,
        'verified_postgres_admin_only' => $verifiedPostgresAdminOnly,
        'message' => ($outbound || $inbound)
            ? 'fairshare_app has direct or indirect membership in one or both directions; administrator review is required.'
            : ($verifiedPostgresAdminOnly
                ? 'Only the verified Supabase-managed postgres administrative membership (ADMIN OPTION only, INHERIT FALSE, SET FALSE) exists.'
                : 'No direct or indirect membership exists in either direction.'),
    ];
}

/** Browser roles must not inherit from, or be able to SET, the Supabase service_role. */
function fs_runtime_browser_service_role_assessment(?array $evidence, bool $supportsSet): array
{
    $assessments = [];
    foreach (['anon', 'authenticated'] as $browserRole) {
        $row = $evidence[$browserRole] ?? null;
        if ($row === null) {
            $assessments[$browserRole] = [
                'status' => 'WARNING',
                'message' => "{$browserRole} to service_role membership evidence could not be read.",
            ];
            continue;
        }
        $required = ['browser_role_exists', 'service_role_exists', 'member', 'usage', 'direct_membership_exists'];
        if ($supportsSet) {
            $required[] = 'can_set';
        }
        $missing = null;
        foreach ($required as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null) {
                $missing = $key;
                break;
            }
        }
        if ($missing !== null
            || !fs_runtime_as_bool($row['browser_role_exists'] ?? false)
            || !fs_runtime_as_bool($row['service_role_exists'] ?? false)) {
            $assessments[$browserRole] = [
                'status' => 'WARNING',
                'message' => $missing === null
                    ? "{$browserRole} or service_role is not visible; isolation is NOT VERIFIED."
                    : "{$browserRole} membership evidence {$missing} is unavailable.",
            ];
            continue;
        }
        $hasAccessPath = fs_runtime_as_bool($row['member'])
            || fs_runtime_as_bool($row['usage'])
            || ($supportsSet && fs_runtime_as_bool($row['can_set']));
        $assessments[$browserRole] = [
            'status' => $hasAccessPath ? 'FAIL' : 'PASS',
            'message' => $hasAccessPath
                ? "{$browserRole} has direct or indirect membership/access to service_role; administrator review is required."
                : "{$browserRole} has no membership/access path to service_role.",
        ];
    }
    return $assessments;
}

/** Return blocker findings for effective browser privileges. NULL/missing values are NOT VERIFIED blockers. */
function fs_runtime_browser_privilege_findings(
    string $role,
    string $object,
    array $tablePrivileges,
    array $columnRows,
    bool $supportsMaintain
): array {
    $findings = [];
    $expectedTable = fs_runtime_relation_privileges($supportsMaintain);
    foreach ($expectedTable as $privilege) {
        if (!array_key_exists($privilege, $tablePrivileges) || $tablePrivileges[$privilege] === null) {
            $findings[] = ['status' => 'WARNING', 'message' => "{$role} {$privilege} {$object} could not be verified."];
        } elseif (fs_runtime_as_bool($tablePrivileges[$privilege])) {
            $findings[] = ['status' => 'FAIL', 'message' => "{$role} still has effective {$privilege} on {$object}."];
        }
    }

    $expectedColumns = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];
    if ($columnRows === []) {
        $findings[] = ['status' => 'WARNING', 'message' => "{$role} column privileges on {$object} could not be verified."];
        return $findings;
    }
    $seen = [];
    foreach ($columnRows as $row) {
        $column = (string) ($row['column_name'] ?? '');
        $privilege = strtoupper((string) ($row['privilege_name'] ?? ''));
        $key = $column . ':' . $privilege;
        if ($column === '' || !in_array($privilege, $expectedColumns, true)) {
            continue;
        }
        $seen[$key] = true;
        if (!array_key_exists('effective_privilege', $row) || $row['effective_privilege'] === null) {
            $findings[] = ['status' => 'WARNING', 'message' => "{$role} {$privilege} on {$object}.{$column} could not be verified."];
        } elseif (fs_runtime_as_bool($row['effective_privilege'])) {
            $findings[] = ['status' => 'FAIL', 'message' => "{$role} still has effective column {$privilege} on {$object}.{$column}."];
        }
    }
    $columns = array_values(array_unique(array_filter(array_map(
        static fn(array $row): string => (string) ($row['column_name'] ?? ''),
        $columnRows
    ))));
    foreach ($columns as $column) {
        foreach ($expectedColumns as $privilege) {
            if (!isset($seen[$column . ':' . $privilege])) {
                $findings[] = ['status' => 'WARNING', 'message' => "{$role} {$privilege} on {$object}.{$column} was not returned by the verifier query."];
            }
        }
    }
    return $findings;
}

/** Verify the exact migration policy and return restrictive policies that need administrator review. */
function fs_runtime_policy_assessment(array $policyRows): array
{
    $expected = null;
    $restrictive = [];
    foreach ($policyRows as $policy) {
        $name = (string) ($policy['policyname'] ?? '');
        if ($name === 'fairshare_app_backend_full_access') {
            $expected = $policy;
        }
        if (
            $name !== 'fairshare_app_backend_full_access'
            && strtoupper((string) ($policy['permissive'] ?? '')) === 'RESTRICTIVE'
            && fs_runtime_as_bool($policy['applies_to_fairshare_app'] ?? false)
        ) {
            $restrictive[] = $name;
        }
    }
    $valid = $expected !== null
        && strtoupper((string) ($expected['permissive'] ?? '')) === 'PERMISSIVE'
        && fs_runtime_as_bool($expected['target_roles_exact'] ?? false)
        && fs_runtime_as_bool($expected['command_all'] ?? false)
        && fs_runtime_as_bool($expected['using_true'] ?? false)
        && fs_runtime_as_bool($expected['with_check_true'] ?? false);
    return [
        'exists' => $expected !== null,
        'valid' => $valid,
        'restrictive_policies' => $restrictive,
    ];
}
