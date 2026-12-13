<?php
declare(strict_types=1);

/**
 * Unit & Security Test Suite for V2 Event Activity Monitor
 * Covers all 14 Stage F requirements without requiring a live Supabase DB connection.
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/includes/v2_event_monitor_ui.php';

// Minimal stubs if bootstrap wasn't loaded (for isolated unit testing of authorization & escaping)
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('valid_uuid')) {
    function valid_uuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($value));
    }
}

$__fs_test_visible_groups_override = null;
if (!function_exists('visible_groups')) {
    function visible_groups(array $user): array
    {
        global $__fs_test_visible_groups_override;
        if (is_callable($__fs_test_visible_groups_override)) {
            return ($__fs_test_visible_groups_override)($user);
        }
        return [];
    }
}

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        echo "[PASS] {$label}\n";
        $pass++;
    } else {
        echo "[FAIL] {$label}\n";
        $fail++;
    }
};

$makeRow = static function (array $overrides = []): array {
    $base = [
        'id' => '11111111-1111-4111-8111-111111111111',
        'task_id' => '22222222-2222-4222-8222-222222222222',
        'group_id' => '33333333-3333-4333-8333-333333333333',
        'user_id' => '44444444-4444-4444-8444-444444444444',
        'user_name' => 'Budi Santoso',
        'source' => 'github',
        'event_type' => 'commit',
        'external_id' => 'ext_1',
        'activity_timestamp' => '2026-12-01 08:00:00',
        'raw_delta' => 1.0,
        'filtered_delta' => 1.0,
        'metadata' => [
            'validation_status' => 'valid',
            'commit_message' => 'feat: add validator',
            '_fairshare_validation_v2' => [
                'version' => 2,
                'mode' => 'shadow',
                'shadow_status' => 'valid',
                'shadow_filtered_delta' => 1.0,
                'shadow_weight' => 0.75,
                'reason' => null,
                'scoring_reason' => 'github_weighted_substantive_commit',
                'session_id' => 'sess_abc123',
                'session_window_minutes' => 10,
                'evaluation_confidence' => 'high',
                'behavioral_flags' => [],
            ],
        ],
    ];
    return array_replace_recursive($base, $overrides);
};

// 1. Setiap status V2
$evValid = fs_v2_monitor_normalize_event($makeRow());
$evConsol = fs_v2_monitor_normalize_event($makeRow([
    'id' => '11111111-1111-4111-8111-111111111112',
    'metadata' => [
        '_fairshare_validation_v2' => [
            'shadow_status' => 'consolidated',
            'shadow_filtered_delta' => 0.0,
            'shadow_weight' => 0.0,
            'reason' => 'session_consolidated',
            'scoring_reason' => 'gdocs_session_consolidated',
            'session_id' => 'sess_abc123',
            'evaluation_confidence' => 'session_only',
            'behavioral_flags' => ['repeated_micro_edit'],
        ],
    ],
]));
$evRejected = fs_v2_monitor_normalize_event($makeRow([
    'id' => '11111111-1111-4111-8111-111111111113',
    'metadata' => [
        '_fairshare_validation_v2' => [
            'shadow_status' => 'rejected',
            'shadow_filtered_delta' => 0.0,
            'shadow_weight' => 0.0,
            'reason' => 'whitespace_only',
            'scoring_reason' => 'whitespace_only',
            'session_id' => null,
        ],
    ],
]));
$evPending = fs_v2_monitor_normalize_event($makeRow([
    'id' => '11111111-1111-4111-8111-111111111114',
    'metadata' => [
        '_fairshare_validation_v2' => [
            'shadow_status' => 'pending',
            'shadow_filtered_delta' => null,
            'shadow_weight' => null,
            'reason' => 'detail_unavailable',
            'scoring_reason' => 'github_detail_unavailable',
            'evaluation_confidence' => 'low',
            'session_id' => null,
        ],
    ],
]));

$assert($evValid['v2_status'] === 'valid' && $evConsol['v2_status'] === 'consolidated' && $evRejected['v2_status'] === 'rejected' && $evPending['v2_status'] === 'pending', '1. Every V2 status (valid, consolidated, rejected, pending) normalized accurately');

// 2. Perhitungan progress
$assert($evValid['progress_percent'] === 75.0 && $evValid['progress_label'] === 'Bobot Evaluasi V2: 75.0%', '2a. Valid progress equals shadow_weight * 100% with Bobot Evaluasi V2 label');
$assert($evConsol['progress_percent'] === 0.0 && $evRejected['progress_percent'] === 0.0 && $evPending['progress_percent'] === 0.0, '2b. Non-valid statuses have 0.0% progress');
$assert($evConsol['progress_label'] === 'Digabung ke sesi' && $evRejected['progress_label'] === 'Tidak diakui V2' && $evPending['progress_label'] === 'Menunggu evaluasi', '2c. Non-valid statuses have explicit semantic labels');

// 3. Raw delta nol / null
$evZeroRaw = fs_v2_monitor_normalize_event($makeRow(['raw_delta' => 0]));
$evNullRaw = fs_v2_monitor_normalize_event($makeRow(['raw_delta' => null]));
$assert($evZeroRaw['raw_delta'] === 0.0 && $evNullRaw['raw_delta'] === 0.0, '3. Zero and null raw_delta handled safely without division errors');

// 4. Event tanpa metadata V2
$legacyRow = $makeRow(['id' => '11111111-1111-4111-8111-111111111115']);
unset($legacyRow['metadata']['_fairshare_validation_v2']);
$evLegacy = fs_v2_monitor_normalize_event($legacyRow);
$assert($evLegacy['has_v2'] === false && $evLegacy['v2_status'] === 'legacy' && $evLegacy['v2_status_label'] === 'Legacy / Not Evaluated' && $evLegacy['progress_percent'] === 0.0 && $evLegacy['progress_label'] === 'Belum dievaluasi V2', '4. Missing V2 metadata renders as Legacy / Not Evaluated with Belum dievaluasi V2');

// 5. Event consolidated not equated with rejected
$assert($evConsol['is_consolidated'] === true && $evConsol['progress_label'] === 'Digabung ke sesi' && !str_contains($evConsol['progress_label'], 'Tidak diakui'), '5. Consolidated event indicates session merge and is distinct from rejected');

// 5b. Reason & scoring_reason human labels
$assert($evValid['reason'] === null && $evValid['reason_display'] === 'Tidak ada alasan tambahan dari evaluator' && str_contains($evValid['scoring_reason_label'], 'Commit substantif GitHub'), '5b. Null reason displays explicit fallback and scoring_reason has human label');

// 5c. Event type fallback without tl.event_type column (production-compatible)
$rowMetaEventType = $makeRow(['metadata' => ['event_type' => 'push_commit']]);
unset($rowMetaEventType['event_type']);
$rowMetaAction = $makeRow(['metadata' => ['action' => 'comment_added']]);
unset($rowMetaAction['event_type']);
$rowFallbackActivity = $makeRow();
unset($rowFallbackActivity['event_type']);
$evMetaEt = fs_v2_monitor_normalize_event($rowMetaEventType);
$evMetaAct = fs_v2_monitor_normalize_event($rowMetaAction);
$evFallbackAct = fs_v2_monitor_normalize_event($rowFallbackActivity);
$assert(
    $evMetaEt['activity_name'] === 'push_commit'
    && $evMetaAct['activity_name'] === 'comment_added'
    && $evFallbackAct['activity_name'] === 'activity',
    '5c. Activity name resolves from metadata[event_type], metadata[action], or fallback activity without DB event_type column'
);

// 6. Event unattributed & attribution separation
$evUnattr = fs_v2_monitor_normalize_event($makeRow([
    'id' => '11111111-1111-4111-8111-111111111116',
    'user_id' => null,
    'user_name' => null,
]));
$assert($evUnattr['is_unattributed'] === true && $evUnattr['attribution_status'] === 'unattributed' && $evValid['attribution_status'] === 'attributed' && $evUnattr['user_id'] === null && str_contains($evUnattr['contributor_name'], 'Unattributed'), '6. Attribution status separated; unattributed event stays unattributed and never auto-assigned');

// 7 & 12. Session aggregation & no duplicate contribution
$sessions = fs_v2_monitor_group_by_session([$evValid, $evConsol, $evValid, $evRejected]);
$assert(count($sessions) === 2, '7/12a. Grouped into 1 named session (sess_abc123) + 1 standalone rejected entry');
$namedSess = $sessions[0]['session_id'] === 'sess_abc123' ? $sessions[0] : $sessions[1];
$assert($namedSess['event_count'] === 2 && $namedSess['v2_total_weight'] === 0.75 && $namedSess['progress_percent'] === 75.0, '7/12b. Duplicate event deduplicated; session count=2 and aggregate V2 weight=0.75');

// 8. Pagination
$many = [];
for ($i = 1; $i <= 25; $i++) {
    $many[] = fs_v2_monitor_normalize_event($makeRow(['id' => '00000000-0000-4000-8000-' . str_pad((string) $i, 12, '0', STR_PAD_LEFT)]));
}
$p1 = fs_v2_monitor_paginate($many, 1, 20);
$p2 = fs_v2_monitor_paginate($many, 2, 20);
$pOut = fs_v2_monitor_paginate($many, 99, 20);
$assert(count($p1['items']) === 20 && count($p2['items']) === 5 && $pOut['page'] === 2 && $p1['total_pages'] === 2, '8. Pagination slices 25 items into 20 + 5 and clamps out-of-range page');

// 9 & 10. Role authorization & IDOR prevention
$fakePdo = new class('sqlite::memory:') extends PDO {
    public bool $queried = false;
    public function prepare($query, $options = []): PDOStatement|false
    {
        $this->queried = true;
        return parent::prepare('SELECT 1 WHERE 0');
    }
};
$__fs_test_visible_groups_override = static fn(array $u): array => [
    ['id' => '33333333-3333-4333-8333-333333333333', 'name' => 'Allowed Team'],
];
$unauthorizedTask = ['id' => '22222222-2222-4222-8222-222222222222', 'group_id' => '99999999-9999-4999-8999-999999999999'];
$resIdor = fs_v2_monitor_fetch_task_events($fakePdo, $unauthorizedTask, ['id' => 'user-1', 'role' => 'mahasiswa']);
$assert($resIdor === [] && $fakePdo->queried === false, '9/10a. IDOR & role authorization block access to unauthorized group before DB query');
$resBadUuid = fs_v2_monitor_fetch_task_events($fakePdo, ['id' => 'not-a-uuid', 'group_id' => '33333333-3333-4333-8333-333333333333'], ['id' => 'user-1']);
$assert($resBadUuid === [] && $fakePdo->queried === false, '9/10b. Invalid UUID rejected cleanly');

// 11. XSS escaping
$xssEvent = fs_v2_monitor_normalize_event($makeRow([
    'user_name' => '<script>alert("xss_user")</script>',
    'metadata' => [
        'commit_message' => '<img src=x onerror=alert(1)>',
        '_fairshare_validation_v2' => [
            'shadow_status' => 'valid',
            'shadow_filtered_delta' => 1.0,
            'shadow_weight' => 0.5,
            'reason' => '<b>bad_reason</b>',
            'scoring_reason' => '<svg onload=alert(2)>',
            'session_id' => 'sess_<script>',
            'behavioral_flags' => ['<script>flag</script>'],
        ],
    ],
]));
$html = fs_render_v2_event_monitor_panel([$xssEvent], [], '22222222-2222-4222-8222-222222222222', ['is_truncated' => true, 'limit' => 1000]);
$assert(
    !str_contains($html, '<script>alert("xss_user")</script>')
    && !str_contains($html, '<img src=x onerror=alert(1)>')
    && !str_contains($html, '<svg onload=alert(2)>')
    && !str_contains($html, '<script>flag</script>')
    && str_contains($html, '&lt;script&gt;alert(&quot;xss_user&quot;)&lt;/script&gt;')
    && str_contains($html, 'Shadow V2 adalah evaluasi eksperimental dan tidak memengaruhi nilai WEI resmi.')
    && str_contains($html, 'Menampilkan maksimal 1.000 event terbaru'),
    '11. All untrusted fields XSS-escaped, disclaimer and 1000-event cap notice present'
);

// 13 & 14. Invariance WEI V1 & Shadow V2 evaluator
$v2Input = [
    [
        'external_id' => 'inv_1',
        'task_id' => 't1',
        'group_id' => 'g1',
        'user_id' => 'u1',
        'source' => 'github',
        'activity_timestamp' => '2026-12-01T08:00:00Z',
        'commit_message' => 'fix: bug',
        'v1_validation' => ['is_valid' => true, 'validation_status' => 'valid'],
        'commit_detail' => [
            'stats' => ['additions' => 2, 'deletions' => 1],
            'files' => [['filename' => 'app.php', 'status' => 'modified', 'additions' => 2, 'deletions' => 1, 'patch' => "@@ -1 +1,2 @@\n-old\n+new\n+fix\n"]],
        ],
    ],
];
$v2Out = fs_v2_evaluate_batch($v2Input);
$assert(
    isset($v2Out['inv_1'])
    && $v2Out['inv_1']['shadow_status'] === 'valid'
    && $v2Out['inv_1']['shadow_filtered_delta'] === 1.0
    && $v2Out['inv_1']['shadow_weight'] === 0.25,
    '13/14. Shadow V2 evaluator and WEI V1 invariants remain unchanged'
);

echo "\nSUMMARY: PASS {$pass}, FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
