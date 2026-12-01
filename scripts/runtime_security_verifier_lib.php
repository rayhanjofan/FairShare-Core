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
