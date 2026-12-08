<?php
declare(strict_types=1);

/**
 * FairShare Validation V2 — Read-Only Shadow Report CLI
 *
 * Membandingkan V1 vs Shadow V2 per Group, Task, User, Source, dan simulasi WEI
 * tanpa mengubah baris telemetry produksi.
 *
 * Usage: php scripts/shadow_report_v2.php [group_uuid]
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$groupId = isset($argv[1]) && valid_uuid($argv[1]) ? $argv[1] : null;
$pdo = require_db();

$where = $groupId !== null ? 'WHERE tl.group_id = CAST(:gid AS UUID)' : '';
$stmt = $pdo->prepare("
    SELECT
        tl.id::text AS id,
        tl.task_id::text AS task_id,
        tl.group_id::text AS group_id,
        tl.user_id::text AS user_id,
        tl.source,
        tl.external_id,
        tl.activity_timestamp::text AS activity_timestamp,
        tl.raw_delta,
        tl.filtered_delta,
        tl.metadata
    FROM public.telemetry_logs tl
    {$where}
    ORDER BY tl.activity_timestamp ASC
");
$stmt->execute($groupId !== null ? ['gid' => $groupId] : []);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as &$r) {
    if (is_string($r['metadata'])) {
        $decoded = json_decode($r['metadata'], true);
        $r['metadata'] = is_array($decoded) ? $decoded : [];
    }
    // Jika row historis belum punya _fairshare_validation_v2, evaluasi simulasi in-memory (read-only)
    if (empty($r['metadata']['_fairshare_validation_v2'])) {
        $valStatus = strtolower(trim((string) ($r['metadata']['validation_status'] ?? '')));
        $isV1Valid = in_array($valStatus, ['valid', 'verified', 'terverifikasi'], true) && (float) $r['filtered_delta'] > 0;
        $r['_sim_input'] = [
            'source' => $r['source'],
            'external_id' => $r['external_id'] ?: ('row:' . $r['id']),
            'task_id' => $r['task_id'],
            'user_id' => $r['user_id'],
            'document_id' => $r['metadata']['document_id'] ?? '',
            'repository' => $r['metadata']['repository'] ?? '',
            'activity_timestamp' => $r['activity_timestamp'],
            'v1_validation' => ['is_valid' => $isV1Valid, 'validation_status' => $valStatus ?: 'rejected', 'validation_reason' => $r['metadata']['validation_reason'] ?? null],
        ];
    }
}
unset($r);

$simInputs = array_values(array_filter(array_column($rows, '_sim_input')));
$simMap = $simInputs !== [] ? fs_v2_evaluate_batch($simInputs) : [];
foreach ($rows as &$r) {
    if (empty($r['metadata']['_fairshare_validation_v2']) && isset($r['_sim_input'])) {
        $ext = $r['_sim_input']['external_id'];
        if (isset($simMap[$ext])) {
            $r['metadata']['_fairshare_validation_v2'] = $simMap[$ext];
        }
    }
    unset($r['_sim_input']);
}
unset($r);

$taskWhere = $groupId !== null ? 'WHERE group_id = CAST(:gid AS UUID)' : '';
$tStmt = $pdo->prepare("SELECT id::text AS id, title, weight FROM public.tasks {$taskWhere}");
$tStmt->execute($groupId !== null ? ['gid' => $groupId] : []);
$tasks = $tStmt->fetchAll(PDO::FETCH_ASSOC);

$mStmt = $pdo->prepare("
    SELECT gm.user_id::text AS user_id, u.name
    FROM public.group_members gm
    JOIN public.users u ON u.id = gm.user_id
    WHERE u.role = 'mahasiswa' " . ($groupId !== null ? 'AND gm.group_id = CAST(:gid AS UUID)' : '')
);
$mStmt->execute($groupId !== null ? ['gid' => $groupId] : []);
$members = $mStmt->fetchAll(PDO::FETCH_ASSOC);

$report = fs_v2_build_shadow_report($rows, $tasks, $members);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
