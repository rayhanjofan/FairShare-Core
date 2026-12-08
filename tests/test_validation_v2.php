<?php
declare(strict_types=1);

/**
 * FairShare Meaningful Contribution Validation V2 — Comprehensive Test & Simulation Suite
 *
 * Menguji 27+ test cases wajib (Google Docs, GitHub, Regression V1/WEI) dan
 * 16 skenario simulasi Content Volume & Weighted Contribution (Shadow Mode).
 */

require_once dirname(__DIR__) . '/includes/telemetry_validator.php';
require_once dirname(__DIR__) . '/includes/contribution_engine.php';
require_once dirname(__DIR__) . '/includes/validation_v2.php';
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

$taskA = '11111111-1111-4111-8111-111111111111';
$taskB = '11111111-1111-4111-8111-222222222222';
$groupA = '22222222-2222-4222-8222-111111111111';
$classA = '33333333-3333-4333-8333-111111111111';
$user1 = '44444444-4444-4444-8444-111111111111';
$user2 = '44444444-4444-4444-8444-222222222222';

$mkV1Valid = static fn(): array => [
    'is_valid' => true,
    'validation_status' => 'valid',
    'validation_reason' => null,
    'reason_description' => 'Valid V1',
    'raw_delta' => 1.0,
    'filtered_delta' => 1.0,
    'validation_version' => 1,
    'validated_at' => '2026-12-08T00:00:00Z',
    'actor_attributed' => true,
    'attribution_method' => 'oauth_is_current_user',
];

// =========================================================================
// GOOGLE DOCS TESTS (1 - 8)
// =========================================================================

// 1. Lima edit dalam 10 menit: 1 anchor valid + 4 consolidated
$fiveEdits = [];
for ($i = 0; $i < 5; $i++) {
    $min = str_pad((string) ($i * 2), 2, '0', STR_PAD_LEFT);
    $fiveEdits[] = [
        'source' => 'gdocs',
        'external_id' => 'gdoc-5-' . $i,
        'task_id' => $taskA,
        'user_id' => $user1,
        'document_id' => 'doc-1',
        'activity_timestamp' => "2026-12-08 10:{$min}:00",
        'v1_validation' => $mkV1Valid(),
    ];
}
$res1 = fs_v2_evaluate_batch($fiveEdits);
$check(
    '1. GDocs: 5 edits in 10 min -> 1 anchor valid, 4 consolidated',
    $res1['gdoc-5-0']['shadow_status'] === 'valid'
        && (float) $res1['gdoc-5-0']['shadow_filtered_delta'] === 1.0
        && $res1['gdoc-5-1']['shadow_status'] === 'consolidated'
        && $res1['gdoc-5-4']['shadow_status'] === 'consolidated'
        && (float) $res1['gdoc-5-4']['shadow_filtered_delta'] === 0.0
        && $res1['gdoc-5-4']['reason'] === 'session_consolidated'
);

// 2. Dua edit berjarak 30 menit: dua sesi
$res2 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-gap-1', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-gap-2', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:30:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check(
    '2. GDocs: 2 edits 30 min apart -> 2 separate valid sessions',
    $res2['gdoc-gap-1']['shadow_status'] === 'valid'
        && $res2['gdoc-gap-2']['shadow_status'] === 'valid'
        && $res2['gdoc-gap-1']['session_id'] !== $res2['gdoc-gap-2']['session_id']
);

// 3. Dua document_id berbeda: tidak tergabung
$res3 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-doc-a', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-A',
        'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-doc-b', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-B',
        'activity_timestamp' => '2026-12-08 10:05:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check('3. GDocs: different document_id never merged', $res3['gdoc-doc-a']['shadow_status'] === 'valid' && $res3['gdoc-doc-b']['shadow_status'] === 'valid');

// 4. Dua task berbeda: tidak tergabung
$res4 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-task-a', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-task-b', 'task_id' => $taskB,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:05:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check('4. GDocs: different task_id never merged', $res4['gdoc-task-a']['shadow_status'] === 'valid' && $res4['gdoc-task-b']['shadow_status'] === 'valid');

// 5. Dua user berbeda: tidak tergabung
$res5 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-user-1', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-user-2', 'task_id' => $taskA,
        'user_id' => $user2, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:05:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check('5. GDocs: different user_id never merged', $res5['gdoc-user-1']['shadow_status'] === 'valid' && $res5['gdoc-user-2']['shadow_status'] === 'valid');

// 6. Event datang tidak berurutan: anchor tetap deterministik
$res6 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-ooo-late', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:10:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-ooo-early', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 10:02:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check(
    '6. GDocs: out-of-order events still pick earliest timestamp as deterministic anchor',
    $res6['gdoc-ooo-early']['shadow_status'] === 'valid'
        && $res6['gdoc-ooo-late']['shadow_status'] === 'consolidated'
);

// 7. External ID sama: tidak membuat event duplikat (idempotent via session resolver & DB unique)
$res7a = fs_v2_resolve_sessions([
    ['external_id' => 'same-ext', 'task_id' => $taskA, 'user_id' => $user1, 'source' => 'gdocs', 'document_id' => 'doc-1', 'activity_timestamp' => '2026-12-08 10:00:00'],
]);
$res7b = fs_v2_resolve_sessions([
    ['external_id' => 'same-ext', 'task_id' => $taskA, 'user_id' => $user1, 'source' => 'gdocs', 'document_id' => 'doc-1', 'activity_timestamp' => '2026-12-08 10:00:00'],
]);
$check('7. GDocs: identical external_id produces deterministic idempotent session_id', $res7a['same-ext']['session_id'] === $res7b['same-ext']['session_id']);

// 8. Timestamp melewati tengah malam UTC: sliding session tetap benar (tidak terpotong fixed bucket)
$res8 = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-mid-1', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 23:55:00', 'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'gdoc-mid-2', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-09 00:05:00', 'v1_validation' => $mkV1Valid(),
    ],
]);
$check(
    '8. GDocs: midnight UTC rollover stays in single sliding session',
    $res8['gdoc-mid-1']['shadow_status'] === 'valid'
        && $res8['gdoc-mid-2']['shadow_status'] === 'consolidated'
        && $res8['gdoc-mid-1']['session_id'] === $res8['gdoc-mid-2']['session_id']
);

// 8b. Legacy V1 event 3 menit sebelum event V2 baru: legacy tidak boleh menjadi anchor V2
$res8b = fs_v2_evaluate_batch([
    [
        'source' => 'gdocs', 'external_id' => 'legacy-v1-779ad899', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 04:49:58',
        'is_legacy_v1' => true,
        'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'v2-new-a361eb01', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 04:52:59',
        'v1_validation' => $mkV1Valid(),
    ],
    [
        'source' => 'gdocs', 'external_id' => 'v2-new-0bd1524d', 'task_id' => $taskA,
        'user_id' => $user1, 'document_id' => 'doc-1',
        'activity_timestamp' => '2026-12-08 05:04:27',
        'v1_validation' => $mkV1Valid(),
    ],
]);
$check(
    '8b. GDocs: legacy V1 event 3m before V2 event never becomes V2 anchor',
    !isset($res8b['legacy-v1-779ad899'])
        && $res8b['v2-new-a361eb01']['shadow_status'] === 'valid'
        && (float) $res8b['v2-new-a361eb01']['shadow_weight'] === 1.0
        && $res8b['v2-new-0bd1524d']['shadow_status'] === 'consolidated'
        && $res8b['v2-new-0bd1524d']['reason'] === 'session_consolidated'
);

// 8c. Satu event V2 baru tanpa riwayat V2: harus valid
$res8c = fs_v2_evaluate_batch([[
    'source' => 'gdocs', 'external_id' => 'v2-single', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 06:00:00',
    'v1_validation' => $mkV1Valid(),
]]);
$check(
    '8c. GDocs: single new V2 event without V2 history is valid',
    $res8c['v2-single']['shadow_status'] === 'valid' && (float) $res8c['v2-single']['shadow_filtered_delta'] === 1.0
);

// 8d. Pastikan query history google_service.php memfilter hanya record yang memiliki _fairshare_validation_v2
$googleSrc = file_get_contents(dirname(__DIR__) . '/integrations/google/google_service.php') ?: '';
$check(
    '8d. google_service.php history query filters for _fairshare_validation_v2',
    str_contains($googleSrc, "jsonb_exists(metadata, '_fairshare_validation_v2')")
        && str_contains($googleSrc, "IN ('valid', 'consolidated')")
        && str_contains($googleSrc, "'is_persisted_v2' => true")
);

// 8e. Cross-sync continuity: Batch 1 (A valid) -> Batch 2 +3m (B consolidated, same session_id) -> Batch 3 +3m (C consolidated, same session_id)
$syncEvA = [
    'source' => 'gdocs', 'external_id' => 'cross-A', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 16:00:00', 'v1_validation' => $mkV1Valid(),
];
$batch1Res = fs_v2_evaluate_batch([$syncEvA]);
$sessIdA = $batch1Res['cross-A']['session_id'];

$persistedA = $syncEvA + [
    'is_persisted_v2' => true,
    'persisted_shadow_status' => 'valid',
    'persisted_session_id' => $sessIdA,
];
$syncEvB = [
    'source' => 'gdocs', 'external_id' => 'cross-B', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 16:03:00', 'v1_validation' => $mkV1Valid(),
];
$batch2Res = fs_v2_evaluate_batch([$persistedA, $syncEvB]);

$persistedB = $syncEvB + [
    'is_persisted_v2' => true,
    'persisted_shadow_status' => 'consolidated',
    'persisted_session_id' => $sessIdA,
];
$syncEvC = [
    'source' => 'gdocs', 'external_id' => 'cross-C', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 16:06:00', 'v1_validation' => $mkV1Valid(),
];
$batch3Res = fs_v2_evaluate_batch([$persistedA, $persistedB, $syncEvC]);

$check(
    '8e. Cross-sync normal continuity: Batch 1 valid -> Batch 2 & 3 consolidated with persistent session_id',
    $batch1Res['cross-A']['shadow_status'] === 'valid'
        && $batch2Res['cross-B']['shadow_status'] === 'consolidated'
        && $batch2Res['cross-B']['session_id'] === $sessIdA
        && $batch3Res['cross-C']['shadow_status'] === 'consolidated'
        && $batch3Res['cross-C']['session_id'] === $sessIdA
);

// 8f. Orphan consolidated history (production case: a361eb01 & 0bd1524d consolidated without valid anchor) -> new event 7c5d55f1 must be valid!
$orphanA = [
    'source' => 'gdocs', 'external_id' => 'orphan-a361eb01', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 04:52:59',
    'is_persisted_v2' => true,
    'persisted_shadow_status' => 'consolidated',
    'persisted_session_id' => 'sess_90a88747b6e011d4',
    'v1_validation' => $mkV1Valid(),
];
$orphanB = [
    'source' => 'gdocs', 'external_id' => 'orphan-0bd1524d', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 05:04:27',
    'is_persisted_v2' => true,
    'persisted_shadow_status' => 'consolidated',
    'persisted_session_id' => 'sess_90a88747b6e011d4',
    'v1_validation' => $mkV1Valid(),
];
$newAfterOrphan = [
    'source' => 'gdocs', 'external_id' => 'new-7c5d55f1', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 05:07:29',
    'v1_validation' => $mkV1Valid(),
];
$followUpNew = [
    'source' => 'gdocs', 'external_id' => 'new-follow-up', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 05:10:00',
    'v1_validation' => $mkV1Valid(),
];
$orphanRes = fs_v2_evaluate_batch([$orphanA, $orphanB, $newAfterOrphan, $followUpNew]);
$check(
    '8f. Orphan consolidated history never becomes anchor; new event starts valid session & next consolidates',
    $orphanRes['new-7c5d55f1']['shadow_status'] === 'valid'
        && (float) $orphanRes['new-7c5d55f1']['shadow_weight'] === 1.0
        && $orphanRes['new-7c5d55f1']['session_id'] !== 'sess_90a88747b6e011d4'
        && $orphanRes['new-follow-up']['shadow_status'] === 'consolidated'
        && $orphanRes['new-follow-up']['session_id'] === $orphanRes['new-7c5d55f1']['session_id']
);

// 8g. Legacy V1 + orphan consolidated history -> neither becomes anchor; new event is valid
$legacyV1Row = [
    'source' => 'gdocs', 'external_id' => 'legacy-779ad899', 'task_id' => $taskA,
    'user_id' => $user1, 'document_id' => 'doc-1',
    'activity_timestamp' => '2026-12-08 04:49:58',
    'is_legacy_v1' => true,
    'v1_validation' => $mkV1Valid(),
];
$mixedOrphanRes = fs_v2_evaluate_batch([$legacyV1Row, $orphanA, $orphanB, $newAfterOrphan]);
$check(
    '8g. Legacy V1 + orphan consolidated history -> new event is valid with fresh session_id',
    !isset($mixedOrphanRes['legacy-779ad899'])
        && $mixedOrphanRes['new-7c5d55f1']['shadow_status'] === 'valid'
        && (float) $mixedOrphanRes['new-7c5d55f1']['shadow_weight'] === 1.0
);

// =========================================================================
// GITHUB TESTS (9 - 19)
// =========================================================================

// 9. Empty commit ditolak dalam V2
$res9 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-empty', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => ['stats' => ['additions' => 0, 'deletions' => 0], 'files' => []],
]]);
$check('9. GitHub: empty commit rejected in V2', $res9['gh-empty']['shadow_status'] === 'rejected' && $res9['gh-empty']['reason'] === 'empty_commit');

// 10. Whitespace-only commit ditolak dalam V2 jika patch lengkap
$res10 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-ws', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => [
        'stats' => ['additions' => 2, 'deletions' => 2],
        'files' => [[
            'filename' => 'src/app.php', 'status' => 'modified', 'additions' => 2, 'deletions' => 2, 'changes' => 4,
            'patch' => "@@ -1,3 +1,3 @@\n-  \$a = 1;\n+    \$a = 1;\n-\n+   ",
        ]],
    ],
]]);
$check('10. GitHub: whitespace-only commit rejected in V2', $res10['gh-ws']['shadow_status'] === 'rejected' && $res10['gh-ws']['reason'] === 'whitespace_only');

// 11. Lockfile-only ditolak dalam V2
$res11 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-lock', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => [
        'stats' => ['additions' => 1500, 'deletions' => 200],
        'files' => [['filename' => 'package-lock.json', 'status' => 'modified', 'additions' => 1500, 'deletions' => 200, 'changes' => 1700, 'patch' => "+lock"]],
    ],
]]);
$check('11. GitHub: lockfile-only commit rejected in V2', $res11['gh-lock']['shadow_status'] === 'rejected' && $res11['gh-lock']['reason'] === 'generated_or_lockfile_only');

// 12. Mixed source + lockfile tetap valid (hanya hitung source)
$res12 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-mixed', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => [
        'stats' => ['additions' => 505, 'deletions' => 100],
        'files' => [
            ['filename' => 'package-lock.json', 'status' => 'modified', 'additions' => 500, 'deletions' => 100, 'changes' => 600, 'patch' => "+lock"],
            ['filename' => 'src/index.js', 'status' => 'modified', 'additions' => 5, 'deletions' => 0, 'changes' => 5, 'patch' => "@@ -1 +1,6 @@\n+const x = 1;\n+const y = 2;\n+const z = 3;\n+const w = 4;\n+export {x,y,z,w};"],
        ],
    ],
]]);
$check(
    '12. GitHub: mixed source + lockfile stays valid and excludes lockfile lines',
    $res12['gh-mixed']['shadow_status'] === 'valid'
        && (int) $res12['gh-mixed']['signals']['substantive_additions'] === 5
        && (int) $res12['gh-mixed']['signals']['generated_files_count'] === 1
);

// 13 & 14. Small bug fix & small security fix tetap valid
$res13 = fs_v2_evaluate_batch([
    [
        'source' => 'github', 'external_id' => 'gh-bugfix', 'task_id' => $taskA, 'user_id' => $user1,
        'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
        'commit_message' => 'fix: handle null user session',
        'commit_detail' => [
            'stats' => ['additions' => 1, 'deletions' => 1],
            'files' => [['filename' => 'includes/auth.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'changes' => 2, 'patch' => "@@ -10 +10 @@\n-\$u = \$_SESSION['user'];\n+\$u = \$_SESSION['user'] ?? null;"]],
        ],
    ],
    [
        'source' => 'github', 'external_id' => 'gh-secfix', 'task_id' => $taskA, 'user_id' => $user2,
        'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:02:00', 'v1_validation' => $mkV1Valid(),
        'commit_message' => 'security: enforce csrf hash_equals',
        'commit_detail' => [
            'stats' => ['additions' => 1, 'deletions' => 1],
            'files' => [['filename' => 'includes/csrf.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'changes' => 2, 'patch' => "@@ -5 +5 @@\n-if (\$a == \$b)\n+if (hash_equals(\$a, \$b))"]],
        ],
    ],
]);
$check('13. GitHub: small 1-line bug fix stays valid', $res13['gh-bugfix']['shadow_status'] === 'valid' && (float) $res13['gh-bugfix']['shadow_weight'] >= 0.25);
$check('14. GitHub: small 1-line security fix stays valid', $res13['gh-secfix']['shadow_status'] === 'valid' && !empty($res13['gh-secfix']['signals']['is_security_signal']));

// 15. Commit substantif berbeda dalam 10 menit TIDAK dikonsolidasi sembarangan
$substantiveCommits = [];
for ($i = 0; $i < 4; $i++) {
    $substantiveCommits[] = [
        'source' => 'github', 'external_id' => 'gh-sub-' . $i, 'task_id' => $taskA, 'user_id' => $user1,
        'repository' => 'org/repo', 'activity_timestamp' => "2026-12-08 11:0{$i}:00", 'v1_validation' => $mkV1Valid(),
        'commit_detail' => [
            'stats' => ['additions' => 10, 'deletions' => 0],
            'files' => [['filename' => 'src/module.php', 'status' => 'modified', 'additions' => 10, 'deletions' => 0, 'changes' => 10, 'patch' => implode("\n", array_fill(0, 10, '+$line = 1;'))]],
        ],
    ];
}
$res15 = fs_v2_evaluate_batch($substantiveCommits);
$check(
    '15. GitHub: 4 substantive commits (>=5 lines) not consolidated',
    $res15['gh-sub-0']['shadow_status'] === 'valid' && $res15['gh-sub-3']['shadow_status'] === 'valid'
);

// 16. >3 trivial commits (<5 substantive lines) pada file sama dalam 10 menit dikonsolidasi
$trivialSplit = [];
for ($i = 0; $i < 4; $i++) {
    $trivialSplit[] = [
        'source' => 'github', 'external_id' => 'gh-split-' . $i, 'task_id' => $taskA, 'user_id' => $user1,
        'repository' => 'org/repo', 'activity_timestamp' => "2026-12-08 12:0{$i}:00", 'v1_validation' => $mkV1Valid(),
        'commit_detail' => [
            'stats' => ['additions' => 1, 'deletions' => 0],
            'files' => [['filename' => 'README.md', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => "+line {$i}"]],
        ],
    ];
}
$res16 = fs_v2_evaluate_batch($trivialSplit);
$check(
    '16. GitHub: >3 trivial commits on overlapping file in 10 min consolidated',
    $res16['gh-split-0']['shadow_status'] === 'valid'
        && $res16['gh-split-1']['shadow_status'] === 'consolidated'
        && $res16['gh-split-3']['reason'] === 'commit_session_consolidated'
        && in_array('commit_splitting', $res16['gh-split-3']['behavioral_flags'], true)
);

// 17. Rate limit -> detail_unavailable -> pending (bukan rejected)
$res17 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-ratelimit', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => null,
]]);
$check(
    '17. GitHub: rate-limited / missing detail -> pending, not rejected',
    $res17['gh-ratelimit']['shadow_status'] === 'pending'
        && $res17['gh-ratelimit']['shadow_filtered_delta'] === null
        && $res17['gh-ratelimit']['reason'] === 'detail_unavailable'
);

// 18. Missing patch tidak otomatis dianggap whitespace-only
$res18 = fs_v2_evaluate_batch([[
    'source' => 'github', 'external_id' => 'gh-nopatch', 'task_id' => $taskA, 'user_id' => $user1,
    'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 10:00:00', 'v1_validation' => $mkV1Valid(),
    'commit_detail' => [
        'stats' => ['additions' => 20, 'deletions' => 5],
        'files' => [['filename' => 'src/big.php', 'status' => 'modified', 'additions' => 20, 'deletions' => 5, 'changes' => 25]],
    ],
]]);
$check('18. GitHub: missing patch never falsely marked whitespace_only', $res18['gh-nopatch']['reason'] !== 'whitespace_only' && $res18['gh-nopatch']['shadow_status'] === 'valid');

// 19-23. Regression: V1 validator, raw_delta, filtered_delta, validation_status & deduplication unchanged when Shadow Mode runs
$taskCtx = [
    'task_id' => $taskA, 'task_type' => 'github', 'external_resource_id' => 'org/repo',
    'group_id' => $groupA, 'group_type' => 'team', 'parent_group_id' => $classA,
    'parent_class_type' => 'class', 'member_ids' => [$user1],
];
$stored = [];
$seen = [];
$ingestStats = fs_github_ingest_commits(
    [
        ['sha' => str_repeat('a', 40), 'timestamp' => '2026-12-08T10:00:00+07:00', 'author_github_id' => 1001, 'message' => 'empty'],
        ['sha' => str_repeat('a', 40), 'timestamp' => '2026-12-08T10:00:00+07:00', 'author_github_id' => 1001, 'message' => 'dup'],
    ],
    $taskCtx,
    static fn(string $gid): ?string => $gid === '1001' ? $user1 : null,
    static fn(array $ev, array $ctx): array => fs_validate_telemetry_event($ev, $ctx),
    static function (array $row) use (&$stored, &$seen): int {
        if (isset($seen[$row['external_id']])) {
            return 0;
        }
        $seen[$row['external_id']] = true;
        $stored[] = $row;
        return 1;
    },
    'org/repo',
    'deliv-1',
    static fn(string $sha): array => ['stats' => ['additions' => 0, 'deletions' => 0], 'files' => []]
);
$check(
    '19-23. Regression: V1 raw_delta=1.0, filtered_delta=1.0, validation_status=valid, dedup intact even when V2 rejects',
    $ingestStats['inserted'] === 1
        && $ingestStats['skipped_duplicates'] === 1
        && (float) $stored[0]['raw_delta'] === 1.0
        && (float) $stored[0]['filtered_delta'] === 1.0
        && $stored[0]['metadata']['validation_status'] === 'valid'
        && $stored[0]['metadata']['_fairshare_validation_v2']['shadow_status'] === 'rejected'
);

// =========================================================================
// 16 SCENARIO SIMULATIONS (F) + SHADOW REPORT V1 vs V2
// =========================================================================
$scenarios = [
    // 1. Edit satu huruf (dengan baseline doc metrics)
    ['id' => 's1_one_letter', 'source' => 'gdocs', 'external_id' => 'sim-1', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 01:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 0, 'words_deleted' => 0, 'non_whitespace_chars_added' => 1, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 0, 'paragraphs_deleted' => 0, 'page_count_before' => 1, 'page_count_after' => 1, 'estimated_pages_filled' => 0.01]],
    // 2. Tambah satu kalimat
    ['id' => 's2_one_sentence', 'source' => 'gdocs', 'external_id' => 'sim-2', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 02:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 12, 'words_deleted' => 0, 'non_whitespace_chars_added' => 65, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 0, 'paragraphs_deleted' => 0, 'page_count_before' => 1, 'page_count_after' => 1, 'estimated_pages_filled' => 0.05]],
    // 3. Tambah satu paragraf
    ['id' => 's3_one_paragraph', 'source' => 'gdocs', 'external_id' => 'sim-3', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 03:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 75, 'words_deleted' => 0, 'non_whitespace_chars_added' => 420, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 1, 'paragraphs_deleted' => 0, 'page_count_before' => 1, 'page_count_after' => 1, 'estimated_pages_filled' => 0.25]],
    // 4. Tambah satu halaman substantif
    ['id' => 's4_one_page', 'source' => 'gdocs', 'external_id' => 'sim-4', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 04:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 350, 'words_deleted' => 0, 'non_whitespace_chars_added' => 2100, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 4, 'paragraphs_deleted' => 0, 'page_count_before' => 1, 'page_count_after' => 2, 'estimated_pages_filled' => 1.0]],
    // 5. Hapus satu paragraf
    ['id' => 's5_del_paragraph', 'source' => 'gdocs', 'external_id' => 'sim-5', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 05:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 0, 'words_deleted' => 60, 'non_whitespace_chars_added' => 0, 'non_whitespace_chars_deleted' => 350, 'paragraphs_added' => 0, 'paragraphs_deleted' => 1, 'page_count_before' => 2, 'page_count_after' => 2, 'estimated_pages_filled' => 0.0]],
    // 6. Menghapus konten berulang / masif
    ['id' => 's6_mass_delete', 'source' => 'gdocs', 'external_id' => 'sim-6', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 06:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 0, 'words_deleted' => 500, 'non_whitespace_chars_added' => 0, 'non_whitespace_chars_deleted' => 2800, 'paragraphs_added' => 0, 'paragraphs_deleted' => 6, 'page_count_before' => 3, 'page_count_after' => 2, 'estimated_pages_filled' => 0.0]],
    // 7. Mengubah font/margin tanpa perubahan konten
    ['id' => 's7_layout_only', 'source' => 'gdocs', 'external_id' => 'sim-7', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 07:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 0, 'words_deleted' => 0, 'non_whitespace_chars_added' => 0, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 0, 'paragraphs_deleted' => 0, 'page_count_before' => 2, 'page_count_after' => 3, 'estimated_pages_filled' => 0.0]],
    // 8. Menambah banyak halaman kosong
    ['id' => 's8_empty_pages', 'source' => 'gdocs', 'external_id' => 'sim-8', 'task_id' => $taskA, 'user_id' => $user1, 'document_id' => 'd1', 'activity_timestamp' => '2026-12-08 08:00:00', 'v1_validation' => $mkV1Valid(),
     'v2_doc_metrics' => ['words_added' => 0, 'words_deleted' => 0, 'non_whitespace_chars_added' => 0, 'non_whitespace_chars_deleted' => 0, 'paragraphs_added' => 0, 'paragraphs_deleted' => 0, 'page_count_before' => 2, 'page_count_after' => 10, 'estimated_pages_filled' => 0.0]],
    // 9. Commit 1 baris bug fix
    ['id' => 's9_1line_fix', 'source' => 'github', 'external_id' => 'sim-9', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 01:00:00', 'v1_validation' => $mkV1Valid(), 'commit_message' => 'fix: null guard',
     'commit_detail' => ['stats' => ['additions' => 1, 'deletions' => 1], 'files' => [['filename' => 'src/a.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'changes' => 2, 'patch' => "-a\n+b"]]]],
    // 10. Commit 100 baris source
    ['id' => 's10_100lines_src', 'source' => 'github', 'external_id' => 'sim-10', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 02:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 100, 'deletions' => 0], 'files' => [['filename' => 'src/b.php', 'status' => 'modified', 'additions' => 100, 'deletions' => 0, 'changes' => 100, 'patch' => implode("\n", array_fill(0, 100, '+$x=1;'))]]]],
    // 11. Commit 100 baris whitespace
    ['id' => 's11_100lines_ws', 'source' => 'github', 'external_id' => 'sim-11', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 03:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 100, 'deletions' => 0], 'files' => [['filename' => 'src/c.php', 'status' => 'modified', 'additions' => 100, 'deletions' => 0, 'changes' => 100, 'patch' => implode("\n", array_fill(0, 100, '+   '))]]]],
    // 12. Commit penambahan file source
    ['id' => 's12_add_src_file', 'source' => 'github', 'external_id' => 'sim-12', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 04:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 25, 'deletions' => 0], 'files' => [['filename' => 'src/new.php', 'status' => 'added', 'additions' => 25, 'deletions' => 0, 'changes' => 25, 'patch' => implode("\n", array_fill(0, 25, '+$n=1;'))]]]],
    // 13. Commit penghapusan file source
    ['id' => 's13_del_src_file', 'source' => 'github', 'external_id' => 'sim-13', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 05:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 0, 'deletions' => 30], 'files' => [['filename' => 'src/old.php', 'status' => 'removed', 'additions' => 0, 'deletions' => 30, 'changes' => 30, 'patch' => implode("\n", array_fill(0, 30, '-$o=1;'))]]]],
    // 14. Commit lockfile-only
    ['id' => 's14_lockfile_only', 'source' => 'github', 'external_id' => 'sim-14', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 06:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 800, 'deletions' => 200], 'files' => [['filename' => 'composer.lock', 'status' => 'modified', 'additions' => 800, 'deletions' => 200, 'changes' => 1000, 'patch' => '+lock']]]],
    // 15. Commit mixed source + generated files
    ['id' => 's15_mixed_src_gen', 'source' => 'github', 'external_id' => 'sim-15', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 07:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 310, 'deletions' => 0], 'files' => [
         ['filename' => 'dist/bundle.min.js', 'status' => 'modified', 'additions' => 300, 'deletions' => 0, 'changes' => 300, 'patch' => '+bundle'],
         ['filename' => 'src/feature.js', 'status' => 'modified', 'additions' => 10, 'deletions' => 0, 'changes' => 10, 'patch' => implode("\n", array_fill(0, 10, '+let a=1;'))],
     ]]],
    // 16. Commit banyak file (5 file) tetapi sedikit perubahan substantif (1 baris per file)
    ['id' => 's16_many_files_small', 'source' => 'github', 'external_id' => 'sim-16', 'task_id' => $taskB, 'user_id' => $user2, 'repository' => 'org/repo', 'activity_timestamp' => '2026-12-08 08:00:00', 'v1_validation' => $mkV1Valid(),
     'commit_detail' => ['stats' => ['additions' => 5, 'deletions' => 0], 'files' => [
         ['filename' => 'src/f1.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+$a=1;'],
         ['filename' => 'src/f2.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+$b=1;'],
         ['filename' => 'src/f3.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+$c=1;'],
         ['filename' => 'src/f4.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+$d=1;'],
         ['filename' => 'src/f5.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+$e=1;'],
     ]]],
];

$simResults = fs_v2_evaluate_batch($scenarios);
$check(
    '24. Simulation GDocs ordering: 1-letter < 1-sentence < 1-paragraph < 1-page',
    $simResults['sim-1']['shadow_weight'] < $simResults['sim-2']['shadow_weight']
        && $simResults['sim-2']['shadow_weight'] < $simResults['sim-3']['shadow_weight']
        && $simResults['sim-3']['shadow_weight'] < $simResults['sim-4']['shadow_weight']
);
$check(
    '25. Simulation GDocs: layout-only & empty pages rejected, mass deletion flagged',
    $simResults['sim-7']['shadow_status'] === 'rejected'
        && $simResults['sim-8']['shadow_status'] === 'rejected'
        && in_array('possible_churn', $simResults['sim-6']['behavioral_flags'], true)
        && $simResults['sim-6']['shadow_weight'] < $simResults['sim-4']['shadow_weight']
);
$check(
    '26. Simulation GitHub: 100-line whitespace & lockfile rejected; 1-line fix & mixed valid',
    $simResults['sim-11']['shadow_status'] === 'rejected'
        && $simResults['sim-14']['shadow_status'] === 'rejected'
        && $simResults['sim-9']['shadow_status'] === 'valid'
        && $simResults['sim-15']['shadow_status'] === 'valid'
        && $simResults['sim-10']['shadow_weight'] > $simResults['sim-9']['shadow_weight']
);

// Build Shadow Report V1 vs V2
$simRows = [];
foreach ($scenarios as $sc) {
    $ext = $sc['external_id'];
    $simRows[] = [
        'group_id' => $groupA,
        'task_id' => $sc['task_id'],
        'user_id' => $sc['user_id'],
        'source' => $sc['source'],
        'raw_delta' => 1.0,
        'filtered_delta' => 1.0,
        'metadata' => [
            'validation_status' => 'valid',
            '_fairshare_validation_v2' => $simResults[$ext],
        ],
    ];
}
$report = fs_v2_build_shadow_report(
    $simRows,
    [
        ['id' => $taskA, 'title' => 'Laporan Google Docs', 'weight' => 1],
        ['id' => $taskB, 'title' => 'Repo GitHub', 'weight' => 1],
    ],
    [
        ['user_id' => $user1, 'name' => 'Mahasiswa Docs'],
        ['user_id' => $user2, 'name' => 'Mahasiswa GitHub'],
    ]
);
$check(
    '27. Shadow Report V1 vs V2 generates group/task/user/source & WEI comparison',
    $report['summary']['v1_events'] === 16
        && $report['summary']['v2_rejected'] === 4
        && isset($report['by_group'][$groupA], $report['by_task'][$taskA], $report['by_source']['gdocs'], $report['wei_comparison'][$user1])
);

echo "\n--- SIMULATION TABLE (16 SCENARIOS) ---\n";
foreach ($scenarios as $sc) {
    $r = $simResults[$sc['external_id']];
    printf(
        "%-22s | src=%-6s | v1=1.00 | v2_status=%-12s | v2_weight=%-6s | reason=%s\n",
        $sc['id'],
        $sc['source'],
        $r['shadow_status'],
        $r['shadow_weight'] === null ? 'null' : number_format((float) $r['shadow_weight'], 4),
        $r['reason'] ?? '-'
    );
}

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed > 0 ? 1 : 0);
