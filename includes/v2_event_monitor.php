<?php
declare(strict_types=1);

/**
 * FairShare V2 Event Activity Monitor — Read-Only Query, Normalization & Session Grouping
 *
 * ATURAN KETAT:
 * - Shadow Mode: TIDAK pernah mengubah WEI V1, contribution_engine.php, atau validation_v2.php.
 * - Event tanpa `_fairshare_validation_v2` ditandai sebagai Legacy / Not Evaluated.
 * - Event unattributed tetap ditampilkan sebagai Unattributed tanpa atribusi otomatis.
 * - Authorization memverifikasi akses tugas dan visible_groups($user).
 */

require_once __DIR__ . '/telemetry_validator.php';
require_once __DIR__ . '/validation_v2.php';

/**
 * Label manusiawi untuk kode `scoring_reason` yang diketahui dari evaluator V2.
 * Tetap mempertahankan kode teknis di detail audit, dan tidak mengarang alasan di luar metadata.
 */
function fs_v2_monitor_human_scoring_reason(?string $code): string
{
    if ($code === null || trim($code) === '') {
        return 'Tidak tersedia';
    }
    $norm = strtolower(trim($code));
    return match ($norm) {
        'v1_validation_failed' => 'Tidak lolos validasi V1',
        'gdocs_session_consolidated' => 'Dikonsolidasikan ke sesi Google Docs',
        'gdocs_weighted_content_diff' => 'Skor konten Google Docs berbobot (diminishing returns)',
        'session_anchor_no_doc_diff' => 'Anchor sesi Google Docs (tanpa diff konten)',
        'whitespace_or_layout_only' => 'Hanya perubahan spasi, tata letak, atau halaman kosong',
        'github_detail_unavailable' => 'Detail commit GitHub belum tersedia (menunggu evaluasi)',
        'empty_commit' => 'Commit kosong tanpa perubahan file',
        'generated_or_lockfile_only' => 'Hanya mengubah lockfile atau file generated',
        'whitespace_only' => 'Hanya perubahan spasi/indentasi',
        'patch_unavailable' => 'Patch diff tidak tersedia atau file biner',
        'commit_session_consolidated' => 'Commit kecil berulang digabung ke sesi GitHub',
        'github_small_meaningful_fix' => 'Perbaikan kecil bermakna pada GitHub',
        'github_weighted_substantive_commit' => 'Commit substantif GitHub berbobot',
        default => ucfirst(str_replace('_', ' ', $norm)),
    };
}

/**
 * Normalisasi satu baris telemetry_logs menjadi struktur Event Activity Monitor.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function fs_v2_monitor_normalize_event(array $row): array
{
    $meta = $row['metadata'] ?? null;
    if (!is_array($meta)) {
        $rawJson = (string) ($row['metadata_json'] ?? (is_string($meta) ? $meta : '{}'));
        $decoded = json_decode($rawJson, true);
        $meta = is_array($decoded) ? $decoded : [];
    }

    $v2 = is_array($meta['_fairshare_validation_v2'] ?? null) ? $meta['_fairshare_validation_v2'] : null;
    $hasV2 = $v2 !== null;

    $rawDelta = isset($row['raw_delta']) && is_numeric($row['raw_delta']) ? max(0.0, (float) $row['raw_delta']) : 0.0;
    $v1FilteredDelta = isset($row['filtered_delta']) && is_numeric($row['filtered_delta']) ? max(0.0, (float) $row['filtered_delta']) : 0.0;

    $userId = isset($row['user_id']) && trim((string) $row['user_id']) !== '' ? strtolower(trim((string) $row['user_id'])) : null;
    $userName = trim((string) ($row['user_name'] ?? ''));
    $isUnattributed = $userId === null;
    $attributionStatus = $isUnattributed ? 'unattributed' : 'attributed';
    $contributorName = $isUnattributed
        ? 'Unattributed (Belum Teridentifikasi)'
        : ($userName !== '' ? $userName : 'Anggota');

    $sourceRaw = strtolower(trim((string) ($row['source'] ?? '')));
    $sourceLabel = match ($sourceRaw) {
        'github' => 'GitHub',
        'gdocs' => 'Google Docs',
        default => $sourceRaw !== '' ? strtoupper($sourceRaw) : 'Unknown',
    };

    $rawEventType = trim((string) ($row['event_type'] ?? ''));
    $metaEventType = trim((string) ($meta['event_type'] ?? ''));
    $metaAction = trim((string) ($meta['action'] ?? ''));
    $activityType = $rawEventType !== ''
        ? $rawEventType
        : ($metaEventType !== '' ? $metaEventType : ($metaAction !== '' ? $metaAction : 'activity'));
    $activityDetail = trim((string) ($meta['commit_message'] ?? $meta['description'] ?? $meta['document_title'] ?? ''));
    $activityName = $activityType !== '' ? $activityType : 'activity';

    $timestampUtc = (string) ($row['activity_timestamp'] ?? '');
    $timestampWib = $timestampUtc !== ''
        ? fs_format_utc_to_jakarta($timestampUtc, 'd M Y H:i:s', '—') . ' WIB'
        : '—';
    $dateWib = $timestampUtc !== ''
        ? fs_format_utc_to_jakarta($timestampUtc, 'Y-m-d', '')
        : '';

    $v1Status = strtolower(trim((string) ($meta['validation_status'] ?? '')));

    if (!$hasV2) {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'external_id' => (string) ($row['external_id'] ?? ''),
            'task_id' => strtolower((string) ($row['task_id'] ?? '')),
            'group_id' => strtolower((string) ($row['group_id'] ?? '')),
            'user_id' => $userId,
            'attribution_status' => $attributionStatus,
            'contributor_name' => $contributorName,
            'is_unattributed' => $isUnattributed,
            'source' => $sourceRaw !== '' ? $sourceRaw : 'unknown',
            'source_label' => $sourceLabel,
            'activity_name' => $activityName,
            'activity_detail' => $activityDetail,
            'activity_timestamp' => $timestampUtc,
            'activity_timestamp_wib' => $timestampWib,
            'activity_date_wib' => $dateWib,
            'raw_delta' => $rawDelta,
            'v1_status' => $v1Status !== '' ? $v1Status : 'unknown',
            'v1_filtered_delta' => $v1FilteredDelta,
            'has_v2' => false,
            'v2_status' => 'legacy',
            'v2_status_label' => 'Legacy / Not Evaluated',
            'v2_filtered_delta' => null,
            'v2_weight' => null,
            'progress_percent' => 0.0,
            'progress_label' => 'Belum dievaluasi V2',
            'evaluation_confidence' => null,
            'reason' => null,
            'reason_display' => 'Tidak ada alasan tambahan dari evaluator',
            'scoring_reason' => null,
            'scoring_reason_label' => 'Tidak tersedia',
            'behavioral_flags' => [],
            'session_id' => null,
            'session_window_minutes' => null,
            'is_consolidated' => false,
            'signals' => [],
            'evaluated_at' => null,
        ];
    }

    $v2Status = strtolower(trim((string) ($v2['shadow_status'] ?? 'pending')));
    if (!in_array($v2Status, ['valid', 'consolidated', 'rejected', 'pending'], true)) {
        $v2Status = 'pending';
    }

    $v2FilteredDelta = isset($v2['shadow_filtered_delta']) && $v2['shadow_filtered_delta'] !== null
        ? (float) $v2['shadow_filtered_delta']
        : null;
    $v2Weight = isset($v2['shadow_weight']) && $v2['shadow_weight'] !== null
        ? (float) $v2['shadow_weight']
        : null;

    $sessionId = isset($v2['session_id']) && trim((string) $v2['session_id']) !== ''
        ? trim((string) $v2['session_id'])
        : null;
    $sessionWindow = isset($v2['session_window_minutes']) && is_numeric($v2['session_window_minutes'])
        ? (int) $v2['session_window_minutes']
        : null;

    // Semantik Bobot Evaluasi V2: hanya event valid yang mendapat shadow_weight dalam rentang [0, 100]%
    $progressPercent = 0.0;
    if ($v2Status === 'valid') {
        $boundedWeight = min(1.0, max(0.0, $v2Weight ?? 0.0));
        $progressPercent = min(100.0, max(0.0, round($boundedWeight * 100.0, 1)));
        $progressLabel = 'Bobot Evaluasi V2: ' . number_format($progressPercent, 1) . '%';
    } elseif ($v2Status === 'consolidated') {
        $progressLabel = 'Digabung ke sesi';
    } elseif ($v2Status === 'pending') {
        $progressLabel = 'Menunggu evaluasi';
    } else {
        $progressLabel = 'Tidak diakui V2';
    }

    $statusLabel = match ($v2Status) {
        'valid' => 'Valid',
        'consolidated' => 'Consolidated',
        'rejected' => 'Rejected',
        'pending' => 'Pending',
        default => ucfirst($v2Status),
    };

    $rawReason = isset($v2['reason']) && trim((string) $v2['reason']) !== '' ? trim((string) $v2['reason']) : null;
    $rawScoringReason = isset($v2['scoring_reason']) && trim((string) $v2['scoring_reason']) !== '' ? trim((string) $v2['scoring_reason']) : null;

    $flags = is_array($v2['behavioral_flags'] ?? null)
        ? array_values(array_filter(array_map('strval', $v2['behavioral_flags']), static fn(string $f): bool => $f !== ''))
        : [];

    return [
        'id' => (string) ($row['id'] ?? ''),
        'external_id' => (string) ($row['external_id'] ?? ''),
        'task_id' => strtolower((string) ($row['task_id'] ?? '')),
        'group_id' => strtolower((string) ($row['group_id'] ?? '')),
        'user_id' => $userId,
        'attribution_status' => $attributionStatus,
        'contributor_name' => $contributorName,
        'is_unattributed' => $isUnattributed,
        'source' => $sourceRaw !== '' ? $sourceRaw : 'unknown',
        'source_label' => $sourceLabel,
        'activity_name' => $activityName,
        'activity_detail' => $activityDetail,
        'activity_timestamp' => $timestampUtc,
        'activity_timestamp_wib' => $timestampWib,
        'activity_date_wib' => $dateWib,
        'raw_delta' => $rawDelta,
        'v1_status' => $v1Status !== '' ? $v1Status : 'unknown',
        'v1_filtered_delta' => $v1FilteredDelta,
        'has_v2' => true,
        'v2_status' => $v2Status,
        'v2_status_label' => $statusLabel,
        'v2_filtered_delta' => $v2FilteredDelta,
        'v2_weight' => $v2Weight,
        'progress_percent' => $progressPercent,
        'progress_label' => $progressLabel,
        'evaluation_confidence' => isset($v2['evaluation_confidence']) ? (string) $v2['evaluation_confidence'] : null,
        'reason' => $rawReason,
        'reason_display' => $rawReason ?? 'Tidak ada alasan tambahan dari evaluator',
        'scoring_reason' => $rawScoringReason,
        'scoring_reason_label' => fs_v2_monitor_human_scoring_reason($rawScoringReason),
        'behavioral_flags' => $flags,
        'session_id' => $sessionId,
        'session_window_minutes' => $sessionWindow,
        'is_consolidated' => $v2Status === 'consolidated',
        'signals' => is_array($v2['signals'] ?? null) ? $v2['signals'] : [],
        'evaluated_at' => isset($v2['evaluated_at']) ? (string) $v2['evaluated_at'] : null,
    ];
}

/**
 * Filter daftar event yang sudah dinormalisasi berdasarkan status, kontributor, sumber, dan rentang tanggal.
 *
 * @param array<int, array<string, mixed>> $events
 * @param array<string, string> $filters
 * @return array<int, array<string, mixed>>
 */
function fs_v2_monitor_filter_events(array $events, array $filters): array
{
    $status = strtolower(trim((string) ($filters['status'] ?? 'all')));
    $member = strtolower(trim((string) ($filters['member'] ?? 'all')));
    $source = strtolower(trim((string) ($filters['source'] ?? 'all')));
    $dateFrom = trim((string) ($filters['date_from'] ?? ''));
    $dateTo = trim((string) ($filters['date_to'] ?? ''));

    return array_values(array_filter($events, static function (array $ev) use ($status, $member, $source, $dateFrom, $dateTo): bool {
        if ($status !== '' && $status !== 'all' && ($ev['v2_status'] ?? '') !== $status) {
            return false;
        }
        if ($member !== '' && $member !== 'all') {
            if ($member === 'unattributed') {
                if (empty($ev['is_unattributed'])) {
                    return false;
                }
            } elseif (($ev['user_id'] ?? '') !== $member) {
                return false;
            }
        }
        if ($source !== '' && $source !== 'all' && ($ev['source'] ?? '') !== $source) {
            return false;
        }
        $evDate = (string) ($ev['activity_date_wib'] ?? '');
        if ($dateFrom !== '' && ($evDate === '' || $evDate < $dateFrom)) {
            return false;
        }
        if ($dateTo !== '' && ($evDate === '' || $evDate > $dateTo)) {
            return false;
        }
        return true;
    }));
}

/**
 * Kelompokkan event berdasarkan session_id tanpa menghitung ulang event yang sama.
 * Event tanpa session_id dikelompokkan sebagai entri mandiri (standalone).
 *
 * @param array<int, array<string, mixed>> $events
 * @return array<int, array<string, mixed>>
 */
function fs_v2_monitor_group_by_session(array $events): array
{
    $seenKeys = [];
    $groups = [];

    foreach ($events as $ev) {
        $dedupKey = ($ev['id'] ?? '') !== '' ? 'id:' . $ev['id'] : 'ext:' . ($ev['external_id'] ?? '') . '|' . ($ev['activity_timestamp'] ?? '');
        if (isset($seenKeys[$dedupKey])) {
            continue;
        }
        $seenKeys[$dedupKey] = true;

        $sessId = isset($ev['session_id']) && $ev['session_id'] !== null && $ev['session_id'] !== ''
            ? (string) $ev['session_id']
            : null;
        $groupKey = $sessId !== null ? 'sess:' . $sessId : 'standalone:' . $dedupKey;

        if (!isset($groups[$groupKey])) {
            $groups[$groupKey] = [
                'session_id' => $sessId,
                'is_standalone' => $sessId === null,
                'session_window_minutes' => $ev['session_window_minutes'] ?? null,
                'source' => $ev['source'],
                'source_label' => $ev['source_label'],
                'attribution_status' => $ev['attribution_status'] ?? (!empty($ev['is_unattributed']) ? 'unattributed' : 'attributed'),
                'contributor_name' => $ev['contributor_name'],
                'is_unattributed' => $ev['is_unattributed'],
                'event_count' => 0,
                'total_raw_delta' => 0.0,
                'v1_total_filtered_delta' => 0.0,
                'v2_total_filtered_delta' => 0.0,
                'v2_total_weight' => 0.0,
                'progress_percent' => 0.0,
                'progress_label' => 'Belum dievaluasi V2',
                'status_counts' => [
                    'valid' => 0,
                    'consolidated' => 0,
                    'rejected' => 0,
                    'pending' => 0,
                    'legacy' => 0,
                ],
                'primary_status' => $ev['v2_status'],
                'latest_timestamp' => $ev['activity_timestamp'],
                'latest_timestamp_wib' => $ev['activity_timestamp_wib'],
                'earliest_timestamp' => $ev['activity_timestamp'],
                'earliest_timestamp_wib' => $ev['activity_timestamp_wib'],
                'events' => [],
            ];
        }

        $g = &$groups[$groupKey];
        $g['event_count']++;
        $g['total_raw_delta'] += (float) ($ev['raw_delta'] ?? 0.0);
        $g['v1_total_filtered_delta'] += (float) ($ev['v1_filtered_delta'] ?? 0.0);

        $st = (string) ($ev['v2_status'] ?? 'legacy');
        if (isset($g['status_counts'][$st])) {
            $g['status_counts'][$st]++;
        }

        // Hanya event V2 'valid' dengan shadow_weight > 0 yang berkontribusi pada agregat V2
        if ($st === 'valid' && ($ev['v2_weight'] ?? 0.0) > 0) {
            $g['v2_total_weight'] += (float) $ev['v2_weight'];
            $g['v2_total_filtered_delta'] += (float) ($ev['v2_filtered_delta'] ?? 0.0);
            $g['primary_status'] = 'valid';
        }

        if ((string) $ev['activity_timestamp'] > (string) $g['latest_timestamp']) {
            $g['latest_timestamp'] = $ev['activity_timestamp'];
            $g['latest_timestamp_wib'] = $ev['activity_timestamp_wib'];
        }
        if ((string) $ev['activity_timestamp'] < (string) $g['earliest_timestamp']) {
            $g['earliest_timestamp'] = $ev['activity_timestamp'];
            $g['earliest_timestamp_wib'] = $ev['activity_timestamp_wib'];
        }

        $g['events'][] = $ev;
        unset($g);
    }

    $result = array_values($groups);
    foreach ($result as &$g) {
        $g['v2_total_weight'] = round((float) $g['v2_total_weight'], 4);
        $g['progress_percent'] = min(100.0, max(0.0, round(min(1.0, max(0.0, $g['v2_total_weight'])) * 100.0, 1)));
        $g['progress_label'] = match ($g['primary_status']) {
            'valid' => 'Bobot Evaluasi V2: ' . number_format($g['progress_percent'], 1) . '%',
            'consolidated' => 'Digabung ke sesi',
            'pending' => 'Menunggu evaluasi',
            'rejected' => 'Tidak diakui V2',
            default => 'Belum dievaluasi V2',
        };
        usort($g['events'], static fn(array $a, array $b): int => strcmp((string) $a['activity_timestamp'], (string) $b['activity_timestamp']));
    }
    unset($g);

    usort($result, static fn(array $a, array $b): int => strcmp((string) $b['latest_timestamp'], (string) $a['latest_timestamp']));
    return $result;
}

/**
 * Pagination ringan untuk daftar event atau sesi.
 *
 * @param array<int, array<string, mixed>> $items
 * @return array{items: array<int, array<string, mixed>>, page: int, per_page: int, total_items: int, total_pages: int}
 */
function fs_v2_monitor_paginate(array $items, int $page = 1, int $perPage = 20): array
{
    $perPage = max(1, min(100, $perPage));
    $totalItems = count($items);
    $totalPages = max(1, (int) ceil($totalItems / $perPage));
    $safePage = max(1, min($totalPages, $page));
    $offset = ($safePage - 1) * $perPage;

    return [
        'items' => array_slice($items, $offset, $perPage),
        'page' => $safePage,
        'per_page' => $perPage,
        'total_items' => $totalItems,
        'total_pages' => $totalPages,
    ];
}

/**
 * Ambil seluruh event tugas secara aman beserta metadata batas 1000 event terbaru.
 * Menggunakan satu query prepared statement PDO tanpa N+1 dan tanpa operator JSONB `?`.
 *
 * @param PDO $pdo
 * @param array<string, mixed> $task
 * @param array<string, mixed> $user
 * @return array{events: array<int, array<string, mixed>>, is_truncated: bool, limit: int}
 */
function fs_v2_monitor_fetch_task_events_with_meta(PDO $pdo, array $task, array $user, int $limit = 1000): array
{
    $safeLimit = max(1, min(1000, $limit));
    $taskId = strtolower(trim((string) ($task['id'] ?? '')));
    $groupId = strtolower(trim((string) ($task['group_id'] ?? '')));
    if (!valid_uuid($taskId) || !valid_uuid($groupId)) {
        return ['events' => [], 'is_truncated' => false, 'limit' => $safeLimit];
    }

    // Verifikasi terhadap visible_groups($user) agar mahasiswa hanya melihat kelompok yang diizinkan
    $allowedGroupIds = array_map(
        static fn(array $g): string => strtolower((string) ($g['id'] ?? '')),
        visible_groups($user)
    );
    if (!in_array($groupId, $allowedGroupIds, true)) {
        return ['events' => [], 'is_truncated' => false, 'limit' => $safeLimit];
    }

    $fetchLimit = $safeLimit + 1;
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
            tl.metadata::text AS metadata_json,
            u.name AS user_name
        FROM public.telemetry_logs tl
        LEFT JOIN public.users u ON u.id = tl.user_id
        WHERE tl.task_id = CAST(:task_id AS UUID)
          AND tl.group_id = CAST(:group_id AS UUID)
        ORDER BY tl.activity_timestamp DESC, tl.created_at DESC
        LIMIT " . $fetchLimit . "
    ");
    $stmt->execute([
        'task_id' => $taskId,
        'group_id' => $groupId,
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $isTruncated = count($rows) > $safeLimit;
    if ($isTruncated) {
        $rows = array_slice($rows, 0, $safeLimit);
    }

    return [
        'events' => array_map('fs_v2_monitor_normalize_event', $rows),
        'is_truncated' => $isTruncated,
        'limit' => $safeLimit,
    ];
}

/**
 * Wrapper kompatibel untuk mengambil daftar event tugas.
 *
 * @param PDO $pdo
 * @param array<string, mixed> $task
 * @param array<string, mixed> $user
 * @return array<int, array<string, mixed>>
 */
function fs_v2_monitor_fetch_task_events(PDO $pdo, array $task, array $user): array
{
    $res = fs_v2_monitor_fetch_task_events_with_meta($pdo, $task, $user, 1000);
    return $res['events'];
}
