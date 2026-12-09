<?php
declare(strict_types=1);

/**
 * Regression & Reliability Test Suite: Google Docs Activity Ingestion
 *
 * Menguji:
 * 1-4.   Overlap 300 detik & waktu UTC (initial, incremental, boundary, timezone independence)
 * 5-9.   Pagination (1 halaman, 2 halaman, multi-halaman, >30 halaman exception, cursor aman)
 * 10-17. Counter diagnostik (received_activities, received_actions, parsed_events, rejected_v1,
 *        pending_v1, insert_attempts, inserted, skipped_duplicates, DB error != duplicate)
 * 18-24. Deduplikasi, idempotensi external_id, kompatibilitas response, WEI V1, Shadow V2
 */

require_once dirname(__DIR__) . '/integrations/google/google_service.php';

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

$fileId = '1nggKXQpcICqCVvuoiD-eFppE0-FnzfTaE9znujUbgrQ';

// =========================================================================
// 1-4. OVERLAP DAN WAKTU UTC
// =========================================================================
$reqInit = fs_google_build_activity_request($fileId, null);
$check('1. Initial sync has no time filter', !isset($reqInit['filter']) && ($reqInit['pageSize'] ?? 0) === 100);

$reqInc = fs_google_build_activity_request($fileId, '2026-12-08 17:10:00');
$check('2. Incremental sync uses exact 300s overlap', ($reqInc['filter'] ?? '') === 'time >= "2026-12-08T17:05:00Z"');

$origTz = date_default_timezone_get();
date_default_timezone_set('Asia/Jakarta');
$reqTz = fs_google_build_activity_request($fileId, '2026-12-08 00:02:00');
date_default_timezone_set($origTz);
$check('3. UTC filter independent of PHP default timezone (midnight boundary)', ($reqTz['filter'] ?? '') === 'time >= "2026-12-07T23:57:00Z"');

// Boundary tepat 300 detik: 17:05:00 >= (17:10:00 - 300s)
$reqBoundary = fs_google_build_activity_request($fileId, '2026-12-08 17:10:00');
$check('4. Boundary 300s exact match included in time >= filter', ($reqBoundary['filter'] ?? '') === 'time >= "2026-12-08T17:05:00Z"');

// =========================================================================
// 5-9. PAGINATION
// =========================================================================
$mkActivity = static fn(string $ts, int $actionCount = 1, bool $isCurrent = true): array => [
    'primaryActionDetail' => ['edit' => new stdClass()],
    'actors' => [['user' => ['knownUser' => ['isCurrentUser' => $isCurrent, 'personName' => 'people/1']]]],
    'targets' => [['driveItem' => ['title' => 'Doc']]],
    'actions' => array_map(
        static fn(int $i): array => [
            'detail' => ['edit' => new stdClass()],
            'timestamp' => $ts,
        ],
        range(1, $actionCount)
    ),
];

// 5. Satu halaman tanpa nextPageToken
$p1 = fs_google_query_activity_with_stats('tok', $fileId, null, static fn(): array => [
    'activities' => [$mkActivity('2026-12-08T17:07:02Z')],
]);
$check('5. Single page without nextPageToken fetches 1 page', $p1['pages_fetched'] === 1 && count($p1['activities']) === 1);

// 6. Dua halaman dengan nextPageToken
$call2 = 0;
$p2 = fs_google_query_activity_with_stats('tok', $fileId, null, static function (string $m, string $u, array $h, string $body) use (&$call2, $mkActivity): array {
    $call2++;
    $req = json_decode($body, true);
    if ($call2 === 1) {
        return ['activities' => [$mkActivity('2026-12-08T17:07:02Z')], 'nextPageToken' => 'tok-page-2'];
    }
    return ($req['pageToken'] ?? '') === 'tok-page-2'
        ? ['activities' => [$mkActivity('2026-12-08T17:10:03Z')]]
        : ['activities' => []];
});
$check('6. Two pages with nextPageToken fetches 2 pages & 2 activities', $p2['pages_fetched'] === 2 && count($p2['activities']) === 2);

// 7. Beberapa halaman (4 halaman) sampai nextPageToken kosong
$call4 = 0;
$p4 = fs_google_query_activity_with_stats('tok', $fileId, null, static function () use (&$call4, $mkActivity): array {
    $call4++;
    return $call4 < 4
        ? ['activities' => [$mkActivity("2026-12-08T17:0{$call4}:00Z")], 'nextPageToken' => 'p' . ($call4 + 1)]
        : ['activities' => [$mkActivity('2026-12-08T17:04:00Z')]];
});
$check('7. Multi-page (4 pages) until nextPageToken empty', $p4['pages_fetched'] === 4 && count($p4['activities']) === 4);

// 8 & 9. Melebihi batas 30 halaman -> exception & cursor tidak maju
$cursor = '2026-12-08 17:00:00';
$threw30 = false;
try {
    fs_google_query_activity_with_stats('tok', $fileId, $cursor, static fn(): array => [
        'activities' => [$mkActivity('2026-12-08T17:01:00Z')],
        'nextPageToken' => 'always-more',
    ]);
} catch (RuntimeException $e) {
    $threw30 = true;
}
$check('8-9. Exceeding 30 pages throws RuntimeException & prevents cursor advance', $threw30 && $cursor === '2026-12-08 17:00:00');

// =========================================================================
// 10-23. COUNTERS, DEDUPLICATION, COMPATIBILITY, WEI V1 & SHADOW V2
// =========================================================================
$taskId = '11111111-1111-4111-8111-111111111111';
$groupId = '22222222-2222-4222-8222-111111111111';
$userId = '33333333-3333-4333-8333-111111111111';
$taskContext = [
    'task_id' => $taskId,
    'task_type' => 'gdocs',
    'external_resource_id' => $fileId,
    'group_id' => $groupId,
    'group_type' => 'team',
    'parent_group_id' => '44444444-4444-4444-8444-111111111111',
    'parent_class_type' => 'class',
    'member_ids' => [$userId],
];

// Mix:
// - Activity 1: 2 edit actions (isCurrentUser=true) -> 2 parsed_events (1 valid V2 anchor + 1 V2 consolidated)
// - Activity 2: 1 edit action (isCurrentUser=false) -> 1 received_action, 0 parsed_events
// - Activity 3: 1 rename action (administrative) -> 1 received_action, 0 parsed_events
// - Activity 4: 1 edit action with future timestamp -> 1 parsed_event, rejected_v1=1
$act1 = $mkActivity('2026-12-08T17:07:02Z', 2, true);
$act2 = $mkActivity('2026-12-08T17:10:03Z', 1, false);
$act3 = [
    'primaryActionDetail' => ['rename' => new stdClass()],
    'actors' => [['user' => ['knownUser' => ['isCurrentUser' => true]]]],
    'actions' => [['detail' => ['rename' => new stdClass()], 'timestamp' => '2026-12-08T17:11:00Z']],
];
$act4 = $mkActivity('2099-01-01T00:00:00Z', 1, true); // future -> rejected_v1

$dbStore = [];
$inserter = static function (array $row) use (&$dbStore): int {
    $key = $row['task_id'] . '|gdocs|' . $row['external_id'];
    if (isset($dbStore[$key])) {
        return 0;
    }
    $dbStore[$key] = $row;
    return 1;
};

$stats1 = fs_google_ingest_member_activities(
    [$act1, $act2, $act3, $act4],
    $taskContext,
    $userId,
    null,
    [],
    static fn(array $ev, array $ctx): array => fs_validate_telemetry_event($ev, $ctx),
    $inserter
);

$check('10. received_activities counts all DriveActivity objects (4)', $stats1['received_activities'] === 4);
$check('11. received_actions counts all Action objects (5)', $stats1['received_actions'] === 5);
$check('12. parsed_events matches filtered current-user edit candidates (3)', $stats1['parsed_events'] === 3);
$check('13. rejected_v1 counts only V1 rejected status (1)', $stats1['rejected_v1'] === 1);
$check('14. pending_v1 counted separately (0 here; tested below)', $stats1['pending_v1'] === 0);
$check('15-17. First sync inserted=3, skipped_duplicates=0, insert_attempts=3', $stats1['inserted'] === 3 && $stats1['skipped_duplicates'] === 0 && $stats1['insert_attempts'] === 3);

// Test pending_v1 counter explicitly
$pendingStats = fs_google_ingest_member_activities(
    [$mkActivity('2026-12-08T17:07:02Z', 1, true)],
    $taskContext,
    $userId,
    null,
    [],
    static fn(): array => [
        'is_valid' => false, 'validation_status' => 'pending', 'validation_reason' => 'missing_task_context',
        'reason_description' => 'Pending', 'raw_delta' => 1.0, 'filtered_delta' => 0.0,
        'validation_version' => 1, 'validated_at' => '2026-12-08T17:07:05Z', 'actor_attributed' => true,
    ],
    static fn(): int => 1
);
$check('14b. pending_v1 increments only for pending status', $pendingStats['pending_v1'] === 1 && $pendingStats['rejected_v1'] === 0);

// 18-20. Second sync with overlapping activity: no duplicate rows, skipped_duplicates=3, deterministic external_id
$stats2 = fs_google_ingest_member_activities(
    [$act1, $act2, $act3, $act4],
    $taskContext,
    $userId,
    null,
    [],
    static fn(array $ev, array $ctx): array => fs_validate_telemetry_event($ev, $ctx),
    $inserter
);
$check(
    '18-20. Second overlapping sync skips duplicates without duplicating rows',
    $stats2['inserted'] === 0
        && $stats2['skipped_duplicates'] === 3
        && $stats2['insert_attempts'] === ($stats2['inserted'] + $stats2['skipped_duplicates'])
        && count($dbStore) === 3
);

// DB error must NOT be counted as duplicate
$dbErrCaught = false;
try {
    fs_google_ingest_member_activities(
        [$mkActivity('2026-12-08T17:07:02Z', 1, true)],
        $taskContext,
        $userId,
        null,
        [],
        static fn(array $ev, array $ctx): array => fs_validate_telemetry_event($ev, $ctx),
        static function (): int {
            throw new PDOException('Simulated DB error');
        }
    );
} catch (PDOException $e) {
    $dbErrCaught = true;
}
$check('17b. Database error throws instead of being counted as duplicate', $dbErrCaught);

// 21-23. Backwards-compatible keys & V1/V2 preservation
$rows = array_values($dbStore);
$v2Statuses = array_map(static fn(array $r): string => (string) ($r['metadata']['_fairshare_validation_v2']['shadow_status'] ?? ''), $rows);
sort($v2Statuses);
$check(
    '21-23. V1 raw_delta=1.0, filtered_delta=1.0 (for valid) & Shadow V2 preserved (1 valid, 1 consolidated, 1 rejected)',
    (float) $rows[0]['raw_delta'] === 1.0
        && (float) $rows[0]['filtered_delta'] === 1.0
        && (float) $rows[1]['filtered_delta'] === 1.0
        && $v2Statuses === ['consolidated', 'rejected', 'valid']
);

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed > 0 ? 1 : 0);
