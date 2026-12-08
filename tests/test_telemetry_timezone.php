<?php
declare(strict_types=1);

/**
 * Regression Test: Telemetry Timezone Consistency (UTC Storage, Single Asia/Jakarta Display)
 *
 * Menguji:
 * 1. GitHub webhook timestamp (+07:00 / offset lain) dinormalisasi ke UTC sebelum INSERT.
 * 2. GitHub manual sync timestamp (Z maupun offset lokal) dinormalisasi ke UTC.
 * 3. Google Docs timestamp (RFC 3339 & epoch seconds) tetap konsisten UTC.
 * 4. Konversi tampilan UTC -> Asia/Jakarta tepat satu kali (tidak double conversion), independen dari PHP default timezone.
 * 5. Boundary: pergantian hari (20:00 UTC -> 03:00 WIB hari berikutnya), akhir bulan (31 Mar 23:30 UTC -> 01 Apr 06:30 WIB), dan akhir tahun (31 Dec 2026 20:00 UTC -> 01 Jan 2027 03:00 WIB).
 * 6. Konsistensi helper tampilan yang digunakan oleh Task Detail, Dashboard, Contributions, Audit WEI, Reports, dan Team Detail.
 * 7. Formula WEI, deduplikasi, validation_status, raw_delta, dan filtered_delta tidak berubah.
 */

require_once dirname(__DIR__) . '/includes/telemetry_validator.php';
require_once dirname(__DIR__) . '/includes/contribution_engine.php';
require_once dirname(__DIR__) . '/integrations/github/github_service.php';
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

$originalTz = date_default_timezone_get();

// Test dengan PHP default timezone diset ke Asia/Jakarta untuk memastikan tidak ada ketergantungan/double conversion
date_default_timezone_set('Asia/Jakarta');

$taskId = '11111111-1111-4111-8111-111111111111';
$groupId = '22222222-2222-4222-8222-222222222222';
$userId = '33333333-3333-4333-8333-333333333333';
$taskContext = [
    'task_id' => $taskId,
    'task_type' => 'github',
    'external_resource_id' => 'owner/repo',
    'group_id' => $groupId,
    'group_type' => 'team',
    'parent_group_id' => '44444444-4444-4444-8444-444444444444',
    'parent_class_type' => 'class',
    'member_ids' => [$userId],
];

// 1. GitHub webhook timestamp (+07:00) dinormalisasi ke UTC sebelum INSERT
$insertedRows = [];
$seenKeys = [];
$webhookStats = fs_github_ingest_commits(
    [
        [
            'sha' => '47307e93218fb794e10d65b5bd0eb548302a9965',
            'timestamp' => '2026-12-08T10:46:08+07:00',
            'author_github_id' => 99001,
        ],
        [
            'sha' => 'a36767e8b666c8b8b475ee2f32dd0196dbce87f8',
            'timestamp' => '2026-12-08T10:44:44+07:00',
            'author_github_id' => 99001,
        ],
    ],
    $taskContext,
    static fn(string $gid): ?string => $gid === '99001' ? $userId : null,
    static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx),
    static function (array $row) use (&$insertedRows, &$seenKeys): int {
        $key = $row['task_id'] . '|github|' . $row['external_id'];
        if (isset($seenKeys[$key])) {
            return 0;
        }
        $seenKeys[$key] = true;
        $insertedRows[] = $row;
        return 1;
    },
    'owner/repo',
    'delivery-tz-1'
);

$check(
    '1a. GitHub webhook +07:00 normalized to UTC on ingest',
    count($insertedRows) === 2
        && $insertedRows[0]['activity_timestamp'] === '2026-12-08 03:46:08'
        && $insertedRows[1]['activity_timestamp'] === '2026-12-08 03:44:44'
);

$check(
    '1b. Validation status, raw_delta, and filtered_delta preserved on GitHub ingest',
    $webhookStats['inserted'] === 2
        && $webhookStats['valid'] === 2
        && ($insertedRows[0]['metadata']['validation_status'] ?? '') === 'valid'
        && (float) $insertedRows[0]['raw_delta'] === 1.0
        && (float) $insertedRows[0]['filtered_delta'] === 1.0
);

// 2. Deduplikasi tidak berubah
$dupStats = fs_github_ingest_commits(
    [
        [
            'sha' => '47307e93218fb794e10d65b5bd0eb548302a9965',
            'timestamp' => '2026-12-08T10:46:08+07:00',
            'author_github_id' => 99001,
        ],
    ],
    $taskContext,
    static fn(string $gid): ?string => $gid === '99001' ? $userId : null,
    static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx),
    static function (array $row) use (&$insertedRows, &$seenKeys): int {
        $key = $row['task_id'] . '|github|' . $row['external_id'];
        if (isset($seenKeys[$key])) {
            return 0;
        }
        $seenKeys[$key] = true;
        $insertedRows[] = $row;
        return 1;
    },
    'owner/repo',
    'delivery-tz-dup'
);
$check('2. Deduplication skips duplicate commit', $dupStats['inserted'] === 0 && $dupStats['skipped_duplicates'] === 1);

// 3. GitHub manual sync timestamp (UTC Z dan offset negatif -05:00)
$manualSyncRows = [];
fs_github_ingest_commits(
    [
        [
            'sha' => 'd52023fa103e380e255f7df6548486e2e7a1d839',
            'timestamp' => '2026-12-07T15:12:47Z',
            'author_github_id' => 99001,
        ],
        [
            'sha' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'timestamp' => '2026-12-31T20:30:00-05:00',
            'author_github_id' => 99001,
        ],
    ],
    $taskContext,
    static fn(string $gid): ?string => $gid === '99001' ? $userId : null,
    static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx),
    static function (array $row) use (&$manualSyncRows): int {
        $manualSyncRows[] = $row;
        return 1;
    },
    'owner/repo'
);
$check(
    '3. GitHub manual sync Z and -05:00 normalized to UTC',
    count($manualSyncRows) === 2
        && $manualSyncRows[0]['activity_timestamp'] === '2026-12-07 15:12:47'
        && $manualSyncRows[1]['activity_timestamp'] === '2027-01-01 01:30:00'
);

// 4. Google Docs timestamp tetap UTC konsisten
$gdocsUtcZ = fs_google_time_from_activity(['timestamp' => '2026-12-08T03:46:08.123Z']);
$gdocsOffset = fs_google_time_from_activity(['timestamp' => '2026-12-08T10:46:08+07:00']);
$gdocsEpoch = fs_google_time_from_activity(['timestamp' => ['seconds' => 1796701568]]); // 2026-12-08 03:46:08 UTC? Let's verify via gmdate
$check(
    '4. Google Docs timestamps normalized consistently to UTC',
    $gdocsUtcZ === '2026-12-08 03:46:08'
        && $gdocsOffset === '2026-12-08 03:46:08'
        && $gdocsEpoch === gmdate('Y-m-d H:i:s', 1796701568)
);

// 5. Konversi tampilan UTC ke Asia/Jakarta tepat satu kali & independen dari PHP default timezone
$displayUtc = '2026-12-08 03:46:08';
date_default_timezone_set('UTC');
$wibWhenPhpUtc = fs_format_utc_to_jakarta($displayUtc, 'd M Y H:i:s');
date_default_timezone_set('Asia/Jakarta');
$wibWhenPhpJakarta = fs_format_utc_to_jakarta($displayUtc, 'd M Y H:i:s');
date_default_timezone_set('America/New_York');
$wibWhenPhpNy = fs_format_utc_to_jakarta($displayUtc, 'd M Y H:i:s');

$check(
    '5. Single UTC->Asia/Jakarta conversion independent of PHP default timezone',
    $wibWhenPhpUtc === '08 Dec 2026 10:46:08'
        && $wibWhenPhpJakarta === '08 Dec 2026 10:46:08'
        && $wibWhenPhpNy === '08 Dec 2026 10:46:08'
);

// 6. Boundary: pergantian hari, akhir bulan, akhir tahun
$dayRollover = fs_format_utc_to_jakarta('2026-12-08 20:15:00', 'Y-m-d H:i:s');
$monthRollover = fs_format_utc_to_jakarta('2026-03-31 23:30:00', 'Y-m-d H:i:s');
$yearRollover = fs_format_utc_to_jakarta('2026-12-31 19:45:00', 'Y-m-d H:i:s');
$check(
    '6. Day, month-end, and year-end boundary rollovers UTC -> WIB',
    $dayRollover === '2026-12-09 03:15:00'
        && $monthRollover === '2026-04-01 06:30:00'
        && $yearRollover === '2027-01-01 02:45:00'
);

// 7. Konsistensi tampilan lintas halaman (Audit WEI, Dashboard, Task Detail, Contributions)
$utcSample = '2026-12-08 03:46:08';
$auditFormatted = fs_format_utc_to_jakarta($utcSample, 'd M Y H:i:s') . ' WIB';
$taskDetailFormatted = fs_format_utc_to_jakarta($utcSample, 'd M Y H:i:s') . ' WIB';
$dashboardFormatted = fs_format_utc_to_jakarta($utcSample, 'd M Y H:i') . ' WIB';
$contributionsDate = fs_format_utc_to_jakarta($utcSample, 'd M Y');
$check(
    '7. Display consistency across Audit WEI, Task Detail, Dashboard, and Contributions',
    $auditFormatted === '08 Dec 2026 10:46:08 WIB'
        && $taskDetailFormatted === '08 Dec 2026 10:46:08 WIB'
        && $dashboardFormatted === '08 Dec 2026 10:46 WIB'
        && $contributionsDate === '08 Dec 2026'
);

// 8. Formula WEI tidak berubah saat timestamp dinormalisasi ke UTC
$userB = '55555555-5555-4555-8555-555555555555';
$wei = fs_compute_wei_from_dataset(
    ['id' => $groupId, 'name' => 'Tim Uji'],
    [
        ['user_id' => $userId, 'name' => 'Mahasiswa A', 'nim_nip' => '101', 'role_in_group' => 'ketua'],
        ['user_id' => $userB, 'name' => 'Mahasiswa B', 'nim_nip' => '102', 'role_in_group' => 'anggota'],
    ],
    [
        ['id' => $taskId, 'title' => 'Repo GitHub', 'task_type' => 'github', 'weight' => 2, 'status' => 'in_progress'],
    ],
    [
        [
            'id' => 'e1',
            'task_id' => $taskId,
            'user_id' => $userId,
            'source' => 'github',
            'external_id' => 'github:commit:1',
            'activity_timestamp' => $insertedRows[0]['activity_timestamp'],
            'raw_delta' => 1.0,
            'filtered_delta' => 1.0,
            'metadata' => ['validation_status' => 'valid'],
        ],
        [
            'id' => 'e2',
            'task_id' => $taskId,
            'user_id' => $userB,
            'source' => 'github',
            'external_id' => 'github:commit:2',
            'activity_timestamp' => $insertedRows[1]['activity_timestamp'],
            'raw_delta' => 1.0,
            'filtered_delta' => 1.0,
            'metadata' => ['validation_status' => 'valid'],
        ],
    ]
);
$check(
    '8. WEI calculation unchanged (50% / 50%)',
    $wei['has_sufficient_data'] === true
        && abs((float) $wei['members'][$userId]['wei_percent'] - 50.0) < 0.001
        && abs((float) $wei['members'][$userB]['wei_percent'] - 50.0) < 0.001
);

date_default_timezone_set($originalTz);

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed > 0 ? 1 : 0);
