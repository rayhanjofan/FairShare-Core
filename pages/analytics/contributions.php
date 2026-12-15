<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/bootstrap.php';

$user = require_login();
$userId = (string) $user['id'];
$pdo = require_db();

// 1. Otorisasi & Daftar Kelas/Kelompok milik pengguna (server-side)
$allGroups = visible_groups($user);
$myClasses = visible_classes($user);

$classMap = [];
foreach ($myClasses as $cls) {
    $cid = strtolower(trim((string) ($cls['id'] ?? '')));
    if ($cid !== '' && valid_uuid($cid)) {
        $classMap[$cid] = $cls;
    }
}

$groupMap = [];
$groupsByClass = [];
foreach ($allGroups as $grp) {
    $gid = strtolower(trim((string) ($grp['id'] ?? '')));
    if ($gid === '' || !valid_uuid($gid)) {
        continue;
    }
    $pid = strtolower(trim((string) ($grp['parent_group_id'] ?? '')));
    $groupMap[$gid] = $grp;
    if ($pid !== '') {
        $groupsByClass[$pid][] = $grp;
        if (!isset($classMap[$pid])) {
            $classMap[$pid] = [
                'id' => $grp['parent_group_id'],
                'name' => $grp['parent_class_name'] ?? ($grp['course'] ?? 'Kelas Perkuliahan'),
                'semester' => $grp['semester'] ?? null,
                'academic_year' => $grp['academic_year'] ?? null,
            ];
        }
    }
}

// 2. Validasi filter class_id dan group_id dari URL query string
$reqClassId = strtolower(trim((string) ($_GET['class_id'] ?? '')));
$reqGroupId = strtolower(trim((string) ($_GET['group_id'] ?? '')));

$selectedGroup = null;
if ($reqGroupId !== '' && valid_uuid($reqGroupId) && isset($groupMap[$reqGroupId])) {
    $candGroup = $groupMap[$reqGroupId];
    $candParent = strtolower(trim((string) ($candGroup['parent_group_id'] ?? '')));
    if ($reqClassId === '' || $candParent === $reqClassId) {
        $selectedGroup = $candGroup;
    }
}

$selectedClassId = '';
if ($selectedGroup !== null) {
    $selectedClassId = strtolower(trim((string) ($selectedGroup['parent_group_id'] ?? '')));
} elseif ($reqClassId !== '' && valid_uuid($reqClassId) && isset($classMap[$reqClassId])) {
    $selectedClassId = $reqClassId;
    $selectedGroup = $groupsByClass[$selectedClassId][0] ?? null;
} elseif (!empty($allGroups)) {
    $selectedGroup = $allGroups[0];
    $selectedClassId = strtolower(trim((string) ($selectedGroup['parent_group_id'] ?? '')));
}

$selectedGroupId = $selectedGroup ? (string) $selectedGroup['id'] : '';
$selectedClass = $selectedClassId !== '' ? ($classMap[$selectedClassId] ?? null) : null;
$filteredGroups = ($selectedClassId !== '' && isset($groupsByClass[$selectedClassId]))
    ? $groupsByClass[$selectedClassId]
    : $allGroups;

// Parameter filter riwayat aktivitas & pagination
$filterSource = strtolower(trim((string) ($_GET['source'] ?? 'all')));
if (!in_array($filterSource, ['all', 'gdocs', 'github'], true)) {
    $filterSource = 'all';
}
$filterStatus = strtolower(trim((string) ($_GET['status'] ?? 'all')));
if (!in_array($filterStatus, ['all', 'valid', 'pending', 'rejected', 'unverified'], true)) {
    $filterStatus = 'all';
}
$q = trim((string) ($_GET['q'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}
$perPage = 12;
$page = max(1, (int) ($_GET['page'] ?? 1));

$buildContribUrl = static function (array $overrides = []) use (
    $selectedClassId,
    $selectedGroupId,
    $filterSource,
    $filterStatus,
    $q,
    $dateFrom,
    $dateTo,
    $page
): string {
    $params = [
        'class_id' => $selectedClassId,
        'group_id' => $selectedGroupId,
        'source' => $filterSource,
        'status' => $filterStatus,
        'q' => $q,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'page' => $page,
    ];
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) {
            continue;
        }
        if (($k === 'source' || $k === 'status') && $v === 'all') {
            continue;
        }
        if ($k === 'page' && (int) $v <= 1) {
            continue;
        }
        $clean[$k] = $v;
    }
    return 'contributions.php' . ($clean !== [] ? '?' . http_build_query($clean) : '');
};

// 3. Helper SVG icons (konsisten dengan design system, tanpa emoji)
function fs_contrib_svg(string $name, int $size = 18): string
{
    $attrs = 'viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'chart-no-axes-combined' => '<svg ' . $attrs . '><path d="M12 16v5"/><path d="M16 14v7"/><path d="M20 10v11"/><path d="m22 3-8.646 8.646a.5.5 0 0 1-.708 0L9.354 8.354a.5.5 0 0 0-.707 0L2 15"/><path d="M4 18v3"/><path d="M8 14v7"/></svg>',
        'activity' => '<svg ' . $attrs . '><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
        'check-circle' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
        'clock' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        'shield-x' => '<svg ' . $attrs . '><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m14.5 9.5-5 5"/><path d="m9.5 9.5 5 5"/></svg>',
        'github' => '<svg ' . $attrs . '><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.403 5.403 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/></svg>',
        'file-text' => '<svg ' . $attrs . '><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
}

// 4. Metrik Personal & Status Audit untuk kelompok terpilih (sumber resmi WEI V1 & v_team_contribution_summary)
$totalEvents = 0;
$validCount = 0;
$pendingCount = 0;
$rejectedCount = 0;
$unverifiedCount = 0;
$manualCount = 0;
$gdocsEventsCount = 0;
$githubEventsCount = 0;
$totalRawDelta = 0.0;
$totalFilteredDelta = 0.0;
$weiEligibleEvents = 0;
$weiFilteredDelta = 0.0;
$lastActivityAt = null;

$groupWei = null;
$myWeiPercent = null;
$myWeiHasData = false;

if ($selectedGroupId !== '' && valid_uuid($selectedGroupId)) {
    $dbContrib = fs_get_user_team_contribution($selectedGroupId, $userId, $pdo);
    if ($dbContrib) {
        $totalEvents = (int) ($dbContrib['total_events'] ?? 0);
        $validCount = (int) ($dbContrib['valid_events'] ?? 0);
        $pendingCount = (int) ($dbContrib['pending_events'] ?? 0);
        $rejectedCount = (int) ($dbContrib['rejected_events'] ?? 0);
        $manualCount = (int) ($dbContrib['manual_test_events'] ?? 0);
        $gdocsEventsCount = (int) ($dbContrib['gdocs_events'] ?? 0);
        $githubEventsCount = (int) ($dbContrib['github_events'] ?? 0);
        $totalRawDelta = (float) ($dbContrib['total_raw_delta'] ?? 0.0);
        $totalFilteredDelta = (float) ($dbContrib['total_filtered_delta'] ?? 0.0);
        $weiEligibleEvents = (int) ($dbContrib['wei_eligible_events'] ?? 0);
        $weiFilteredDelta = (float) ($dbContrib['wei_filtered_delta'] ?? 0.0);
        $lastActivityAt = !empty($dbContrib['last_activity_at']) ? (string) $dbContrib['last_activity_at'] : null;
    }

    // Hitung WEI V1 resmi kelompok terpilih (tanpa mengubah rumus engine)
    $groupWei = fs_calculate_group_wei($selectedGroupId, $pdo);
    $myWeiHasData = (bool) ($groupWei['has_sufficient_data'] ?? false);
    $myMemberWei = $groupWei['members'][strtolower($userId)] ?? ($groupWei['members'][$userId] ?? null);
    if ($myWeiHasData && $myMemberWei !== null && $myMemberWei['wei_percent'] !== null) {
        $myWeiPercent = (float) $myMemberWei['wei_percent'];
    }

    // Hitung breakdown status audit yang konsisten dengan total event di kelompok terpilih
    $auditStmt = $pdo->prepare("
        SELECT
            COUNT(*) FILTER (WHERE COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test') AS non_manual_total,
            COUNT(*) FILTER (
                WHERE COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test'
                  AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('valid', 'verified', 'terverifikasi')
            ) AS status_valid,
            COUNT(*) FILTER (
                WHERE COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test'
                  AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('pending', 'menunggu kalibrasi bobot')
            ) AS status_pending,
            COUNT(*) FILTER (
                WHERE COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test'
                  AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('rejected', 'duplicate', 'unattributed')
            ) AS status_rejected,
            COUNT(*) FILTER (
                WHERE COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test'
                  AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) NOT IN ('valid', 'verified', 'terverifikasi', 'pending', 'menunggu kalibrasi bobot', 'rejected', 'duplicate', 'unattributed')
            ) AS status_unverified,
            COUNT(*) FILTER (WHERE COALESCE(tl.metadata->>'entry_mode', '') = 'manual_test') AS status_manual,
            MAX(tl.activity_timestamp)::text AS max_ts
        FROM public.telemetry_logs tl
        WHERE tl.group_id = CAST(:gid AS uuid)
          AND tl.user_id = CAST(:uid AS uuid)
    ");
    $auditStmt->execute(['gid' => $selectedGroupId, 'uid' => $userId]);
    $auditCounts = $auditStmt->fetch(PDO::FETCH_ASSOC);
    if ($auditCounts) {
        $totalEvents = (int) ($auditCounts['non_manual_total'] ?? $totalEvents);
        $validCount = (int) ($auditCounts['status_valid'] ?? $validCount);
        $pendingCount = (int) ($auditCounts['status_pending'] ?? $pendingCount);
        $rejectedCount = (int) ($auditCounts['status_rejected'] ?? $rejectedCount);
        $unverifiedCount = (int) ($auditCounts['status_unverified'] ?? 0);
        $manualCount = (int) ($auditCounts['status_manual'] ?? $manualCount);
        if ($lastActivityAt === null && !empty($auditCounts['max_ts'])) {
            $lastActivityAt = (string) $auditCounts['max_ts'];
        }
    }
}

// 5. Grafik Tren Kontribusi Saya (7 hari terakhir WIB, Filtered Delta V1 resmi)
$trend = fs_get_valid_contribution_trend(
    $pdo,
    $selectedGroupId !== '' ? [$selectedGroupId] : [],
    $userId
);
$dayValues = array_values($trend['days']);
$maxSum = count($dayValues) > 0 ? (float) max(array_column($dayValues, 'sum')) : 0.0;
$yStep = $maxSum <= 4.0 ? 1 : (int) ceil($maxSum / 4.0);
$upperBound = $yStep * 4;
$yTicks = [$upperBound, $yStep * 3, $yStep * 2, $yStep, 0];

$indoMonths = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
];
$indoFullDays = [
    'Min' => 'Minggu', 'Sen' => 'Senin', 'Sel' => 'Selasa',
    'Rab' => 'Rabu', 'Kam' => 'Kamis', 'Jum' => 'Jumat', 'Sab' => 'Sabtu',
];
$barDays = [];
foreach ($dayValues as $d) {
    $parts = explode('-', (string) $d['date']);
    $dayNum = isset($parts[2]) ? ltrim($parts[2], '0') : '';
    $monthName = $indoMonths[$parts[1] ?? ''] ?? ($parts[1] ?? '');
    $yearNum = $parts[0] ?? '';
    $fullDate = trim($dayNum . ' ' . $monthName . ' ' . $yearNum);
    $fullDay = $indoFullDays[$d['label']] ?? $d['label'];
    $sumVal = (float) $d['sum'];
    $evtCount = (int) $d['count'];
    $heightPct = ($upperBound > 0 && $sumVal > 0.0)
        ? min(100.0, round(($sumVal / $upperBound) * 100.0, 2))
        : 0.0;
    $barDays[] = [
        'date' => (string) $d['date'],
        'full_date' => $fullDate,
        'full_day' => $fullDay,
        'label' => (string) $d['label'],
        'sum' => $sumVal,
        'sum_formatted' => number_format($sumVal, 2),
        'count' => $evtCount,
        'height_pct' => $heightPct,
        'aria_label' => $fullDay . ', ' . $fullDate . ': Filtered Delta ' . number_format($sumVal, 2) . ', ' . $evtCount . ' event valid',
    ];
}

// 6. Query Riwayat Aktivitas Saya (Server-Side Filter + Pagination, khusus session userId & selectedGroupId)
$historyWhere = [
    'tl.user_id = CAST(:uid AS uuid)',
];
$historyParams = ['uid' => $userId];

if ($selectedGroupId !== '' && valid_uuid($selectedGroupId)) {
    $historyWhere[] = 'tl.group_id = CAST(:gid AS uuid)';
    $historyParams['gid'] = $selectedGroupId;
} else {
    $allowedIds = array_values(array_filter(array_keys($groupMap), static fn(string $id): bool => valid_uuid($id)));
    if ($allowedIds !== []) {
        $historyWhere[] = 'tl.group_id = ANY(CAST(:gids AS uuid[]))';
        $historyParams['gids'] = '{' . implode(',', $allowedIds) . '}';
    } else {
        $historyWhere[] = '1 = 0';
    }
}

if ($filterSource !== 'all') {
    $historyWhere[] = 'LOWER(tl.source) = :source';
    $historyParams['source'] = $filterSource;
}

if ($filterStatus === 'valid') {
    $historyWhere[] = "COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test' AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('valid', 'verified', 'terverifikasi')";
} elseif ($filterStatus === 'pending') {
    $historyWhere[] = "COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test' AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('pending', 'menunggu kalibrasi bobot')";
} elseif ($filterStatus === 'rejected') {
    $historyWhere[] = "COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test' AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('rejected', 'duplicate', 'unattributed')";
} elseif ($filterStatus === 'unverified') {
    $historyWhere[] = "(COALESCE(tl.metadata->>'entry_mode', '') = 'manual_test' OR LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) NOT IN ('valid', 'verified', 'terverifikasi', 'pending', 'menunggu kalibrasi bobot', 'rejected', 'duplicate', 'unattributed'))";
}

if ($q !== '') {
    $historyWhere[] = "(COALESCE(t.title, '') ILIKE :q OR COALESCE(tl.metadata->>'event_type', '') ILIKE :q OR COALESCE(tl.metadata->>'title', '') ILIKE :q OR COALESCE(tl.metadata->>'description', '') ILIKE :q)";
    $historyParams['q'] = '%' . $q . '%';
}

$tzJakarta = new DateTimeZone('Asia/Jakarta');
$tzUtc = new DateTimeZone('UTC');
if ($dateFrom !== '') {
    $dtFrom = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateFrom . ' 00:00:00', $tzJakarta);
    if ($dtFrom) {
        $historyWhere[] = 'tl.activity_timestamp >= CAST(:date_from AS timestamp)';
        $historyParams['date_from'] = $dtFrom->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    }
}
if ($dateTo !== '') {
    $dtTo = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTo . ' 23:59:59', $tzJakarta);
    if ($dtTo) {
        $historyWhere[] = 'tl.activity_timestamp <= CAST(:date_to AS timestamp)';
        $historyParams['date_to'] = $dtTo->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    }
}

$whereSql = implode(' AND ', $historyWhere);

// Export CSV untuk scope & filter aktif (tanpa memutus paginasi normal)
if (($_GET['export'] ?? '') === 'csv') {
    $csvSql = "
        SELECT
            tl.source,
            COALESCE(t.title, 'Tugas Tidak Tertaut') AS task_title,
            COALESCE(NULLIF(tl.metadata->>'event_type',''), NULLIF(tl.metadata->>'title',''), 'Aktivitas') AS activity_title,
            tl.activity_timestamp::text AS activity_timestamp,
            tl.raw_delta,
            tl.filtered_delta,
            tl.metadata,
            g.name AS group_name
        FROM public.telemetry_logs tl
        LEFT JOIN public.tasks t ON t.id = tl.task_id
        JOIN public.groups g ON g.id = tl.group_id
        WHERE $whereSql
        ORDER BY tl.activity_timestamp DESC
    ";
    $csvStmt = $pdo->prepare($csvSql);
    $csvStmt->execute($historyParams);
    $csvRows = $csvStmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fairshare-kontribusi-' . date('Ymd-His') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Waktu (WIB)', 'Sumber', 'Kelompok', 'Tugas', 'Aktivitas', 'Raw Delta', 'Filtered Delta', 'Status Validasi', 'Detail']);
    foreach ($csvRows as $r) {
        $meta = is_string($r['metadata']) ? (json_decode($r['metadata'], true) ?: []) : (is_array($r['metadata']) ? $r['metadata'] : []);
        $vs = strtolower(trim((string) ($meta['validation_status'] ?? '')));
        $em = (string) ($meta['entry_mode'] ?? '');
        $statusLabel = $em === 'manual_test' ? 'Uji Manual' : (in_array($vs, ['valid', 'verified', 'terverifikasi'], true) ? 'Memenuhi kriteria' : (in_array($vs, ['pending', 'menunggu kalibrasi bobot'], true) ? 'Menunggu evaluasi' : (in_array($vs, ['rejected', 'duplicate', 'unattributed'], true) ? 'Tidak memenuhi kriteria' : 'Belum dievaluasi')));
        fputcsv($o, [
            fs_format_utc_to_jakarta((string) $r['activity_timestamp'], 'd M Y H:i') . ' WIB',
            strtoupper((string) $r['source']),
            (string) $r['group_name'],
            (string) $r['task_title'],
            (string) $r['activity_title'],
            number_format((float) $r['raw_delta'], 2),
            number_format((float) $r['filtered_delta'], 2),
            $statusLabel,
            (string) ($meta['description'] ?? ''),
        ]);
    }
    fclose($o);
    exit;
}

$countSql = "
    SELECT COUNT(*)
    FROM public.telemetry_logs tl
    LEFT JOIN public.tasks t ON t.id = tl.task_id
    WHERE $whereSql
";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($historyParams);
$totalFilteredRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalFilteredRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listSql = "
    SELECT
        tl.id::text AS id,
        tl.task_id::text AS task_id,
        tl.source,
        tl.external_id,
        tl.raw_delta,
        tl.filtered_delta,
        tl.activity_timestamp::text AS activity_timestamp,
        tl.metadata,
        COALESCE(t.title, 'Tugas Tidak Tertaut') AS task_title,
        g.name AS group_name
    FROM public.telemetry_logs tl
    LEFT JOIN public.tasks t ON t.id = tl.task_id
    JOIN public.groups g ON g.id = tl.group_id
    WHERE $whereSql
    ORDER BY tl.activity_timestamp DESC
    LIMIT :limit OFFSET :offset
";
$listStmt = $pdo->prepare($listSql);
foreach ($historyParams as $k => $v) {
    $listStmt->bindValue(':' . $k, $v);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$historyRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// 7. Context labels
$activeClassName = $selectedClass ? (string) ($selectedClass['name'] ?? 'Kelas Perkuliahan') : '';
$activeSemester = $selectedClass && !empty($selectedClass['semester']) ? fs_format_semester_label($selectedClass['semester']) : '';
$activeAcademicYear = $selectedClass ? trim((string) ($selectedClass['academic_year'] ?? '')) : '';
$activeGroupName = $selectedGroup ? (string) ($selectedGroup['name'] ?? '') : '';

layout_start('Kontribusi Saya', 'contributions');
page_heading(
    'FAIRSHARE / KONTRIBUSI SAYA',
    'Kontribusi Saya',
    'Pantau aktivitas, kontribusi tervalidasi, dan perkembangan pekerjaanmu.',
    button('↓ Ekspor CSV', $buildContribUrl(['export' => 'csv', 'page' => null]), 'secondary')
);
?>

<!-- CONTEXT BAR & FILTER KELAS / KELOMPOK -->
<section class="panel contrib-context-panel">
    <div class="contrib-context-inner">
        <div class="contrib-context-info">
            <div class="contrib-context-eyebrow">KONTEKS AKTIF</div>
            <?php if ($selectedGroup): ?>
                <div class="contrib-context-title">
                    <strong><?= e($activeGroupName) ?></strong>
                    <span class="pill purple">WEI V1 Resmi</span>
                </div>
                <div class="contrib-context-meta">
                    <span><?= e($activeClassName) ?></span>
                    <?php if ($activeSemester !== ''): ?>
                        <span aria-hidden="true">·</span>
                        <span><?= e($activeSemester) ?></span>
                    <?php endif; ?>
                    <?php if ($activeAcademicYear !== ''): ?>
                        <span aria-hidden="true">·</span>
                        <span><?= e($activeAcademicYear) ?></span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="contrib-context-title"><strong>Belum Tergabung ke Kelompok</strong></div>
                <div class="contrib-context-meta">Bergabung ke kelas dan kelompok terlebih dahulu untuk melihat ringkasan kontribusi WEI.</div>
            <?php endif; ?>
        </div>

        <?php if (count($allGroups) > 1 || count($classMap) > 1): ?>
            <form class="contrib-context-filters" method="get" action="contributions.php">
                <div class="contrib-filter-field">
                    <label for="contribClassFilter">Kelas</label>
                    <select id="contribClassFilter" name="class_id" onchange="this.form.group_id.value=''; this.form.submit();">
                        <?php foreach ($classMap as $cid => $cls): ?>
                            <option value="<?= e($cid) ?>" <?= $cid === $selectedClassId ? 'selected' : '' ?>>
                                <?= e((string) ($cls['name'] ?? 'Kelas')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="contrib-filter-field">
                    <label for="contribGroupFilter">Kelompok</label>
                    <select id="contribGroupFilter" name="group_id" onchange="this.form.submit();">
                        <?php foreach ($filteredGroups as $fg): ?>
                            <?php $fgId = strtolower((string) $fg['id']); ?>
                            <option value="<?= e($fgId) ?>" <?= $fgId === strtolower($selectedGroupId) ? 'selected' : '' ?>>
                                <?= e((string) $fg['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($filterSource !== 'all'): ?><input type="hidden" name="source" value="<?= e($filterSource) ?>"><?php endif; ?>
                <?php if ($filterStatus !== 'all'): ?><input type="hidden" name="status" value="<?= e($filterStatus) ?>"><?php endif; ?>
                <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                <?php if ($dateFrom !== ''): ?><input type="hidden" name="date_from" value="<?= e($dateFrom) ?>"><?php endif; ?>
                <?php if ($dateTo !== ''): ?><input type="hidden" name="date_to" value="<?= e($dateTo) ?>"><?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
</section>

<!-- PART C: RINGKASAN KONTRIBUSI SAYA -->
<section class="contrib-summary-section" aria-labelledby="contribSummaryHeading">
    <div class="contrib-section-head">
        <div>
            <h2 id="contribSummaryHeading">Ringkasan Kontribusi Saya</h2>
            <p>Ringkasan kontribusi pribadimu pada <?= $selectedGroup ? 'kelompok <b>' . e($activeGroupName) . '</b>' : 'kelompok terpilih' ?>.</p>
        </div>
    </div>

    <div class="stats-grid four-stats contrib-kpi-grid">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">WEI SCORE SAYA</span>
                <span class="stat-icon violet"><?= fs_contrib_svg('chart-no-axes-combined') ?></span>
            </div>
            <div class="stat-number">
                <?php if ($myWeiPercent !== null): ?>
                    <?= number_format($myWeiPercent, 1) ?><small>%</small>
                <?php else: ?>
                    <span class="contrib-empty-metric">Belum cukup data</span>
                <?php endif; ?>
            </div>
            <div class="stat-foot">
                <span class="pill <?= $myWeiPercent !== null ? 'purple' : 'waiting' ?>">
                    <?= $myWeiPercent !== null ? 'Tervalidasi Resmi' : 'Menunggu Aktivitas' ?>
                </span>
                <span class="muted">Porsi kontribusi berbobot pada kelompok ini</span>
            </div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">TOTAL AKTIVITAS</span>
                <span class="stat-icon blue"><?= fs_contrib_svg('activity') ?></span>
            </div>
            <div class="stat-number">
                <?= $totalEvents ?><small> aktivitas</small>
            </div>
            <div class="stat-foot">
                <span class="pill blue-pill">Docs: <?= $gdocsEventsCount ?> · Git: <?= $githubEventsCount ?></span>
                <span class="muted">Raw delta tercatat: <?= number_format($totalRawDelta, 2) ?></span>
            </div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">AKTIVITAS VALID WEI V1</span>
                <span class="stat-icon green"><?= fs_contrib_svg('check-circle') ?></span>
            </div>
            <div class="stat-number">
                <?= $validCount ?><small> valid</small>
            </div>
            <div class="stat-foot">
                <span class="pill green-pill">Filtered Delta: <?= number_format($weiFilteredDelta, 2) ?></span>
                <span class="muted"><?= $weiEligibleEvents ?> aktivitas memenuhi syarat WEI</span>
            </div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">AKTIVITAS TERAKHIR</span>
                <span class="stat-icon orange"><?= fs_contrib_svg('clock') ?></span>
            </div>
            <div class="stat-number contrib-last-ts">
                <?php if ($lastActivityAt !== null): ?>
                    <?= e(fs_format_utc_to_jakarta($lastActivityAt, 'd M Y')) ?><small> <?= e(fs_format_utc_to_jakarta($lastActivityAt, 'H:i')) ?> WIB</small>
                <?php else: ?>
                    <span class="contrib-empty-metric">Belum ada</span>
                <?php endif; ?>
            </div>
            <div class="stat-foot">
                <span class="muted">Waktu sinkronisasi aktivitas terakhirmu</span>
            </div>
        </article>
    </div>
</section>

<!-- PART D: STATUS AUDIT AKTIVITAS (VALIDASI WEI V1) -->
<section class="panel contrib-audit-section" aria-labelledby="auditStatusHeading">
    <div class="panel-heading">
        <div>
            <div class="panel-title" id="auditStatusHeading">Status Audit Aktivitas (Validasi WEI V1)</div>
            <div class="panel-sub">Klasifikasi seluruh <?= $totalEvents ?> aktivitas pada kelompok terpilih berdasarkan kriteria validasi resmi WEI V1. Evaluasi eksperimental Shadow V2 ditampilkan terpisah di bagian bawah.</div>
        </div>
        <span class="counter"><?= $totalEvents ?> total aktivitas</span>
    </div>

    <div class="contrib-audit-grid">
        <article class="contrib-audit-card is-valid" title="Aktivitas lolos seluruh pemeriksaan integritas dan dihitung ke WEI V1.">
            <div class="contrib-audit-icon valid"><?= fs_contrib_svg('check-circle') ?></div>
            <div class="contrib-audit-body">
                <div class="contrib-audit-head">
                    <strong>Memenuhi kriteria</strong>
                    <span class="contrib-audit-count"><?= $validCount ?></span>
                </div>
                <p>Aktivitas terverifikasi dan dihitung dalam skor resmi WEI V1.</p>
            </div>
        </article>

        <article class="contrib-audit-card is-pending" title="Aktivitas masih menunggu proses kalibrasi atau sinkronisasi lanjutan.">
            <div class="contrib-audit-icon pending"><?= fs_contrib_svg('clock') ?></div>
            <div class="contrib-audit-body">
                <div class="contrib-audit-head">
                    <strong>Menunggu evaluasi</strong>
                    <span class="contrib-audit-count"><?= $pendingCount ?></span>
                </div>
                <p>Aktivitas tercatat namun belum selesai diproses validasinya.</p>
            </div>
        </article>

        <article class="contrib-audit-card is-rejected" title="Aktivitas duplikat, di luar dokumen tugas, atau belum teridentifikasi.">
            <div class="contrib-audit-icon rejected"><?= fs_contrib_svg('shield-x') ?></div>
            <div class="contrib-audit-body">
                <div class="contrib-audit-head">
                    <strong>Tidak memenuhi kriteria</strong>
                    <span class="contrib-audit-count"><?= $rejectedCount ?></span>
                </div>
                <p>Tidak dihitung karena duplikat, di luar scope, atau tidak valid.</p>
            </div>
        </article>

        <article class="contrib-audit-card is-unverified" title="Aktivitas tanpa status validasi baku atau catatan uji mandiri.">
            <div class="contrib-audit-icon muted"><?= fs_contrib_svg('activity') ?></div>
            <div class="contrib-audit-body">
                <div class="contrib-audit-head">
                    <strong>Belum dievaluasi</strong>
                    <span class="contrib-audit-count"><?= $unverifiedCount ?></span>
                </div>
                <p>Aktivitas tercatat sebelum validasi berjalan<?= $manualCount > 0 ? " (+ $manualCount catatan uji manual)" : '' ?>.</p>
            </div>
        </article>
    </div>
</section>

<!-- PART E: TREN KONTRIBUSI SAYA & PORSI WEI V1 -->
<div class="content-grid dashboard-grid contrib-trend-grid">
    <section class="panel chart-panel">
        <div class="panel-heading">
            <div>
                <div class="panel-title">Tren Kontribusi Saya</div>
                <div class="panel-sub">Filtered Delta V1 harian dari aktivitas tervalidasi (WIB)</div>
            </div>
            <span class="counter">7 hari terakhir</span>
        </div>
        <div class="chart-legend">
            <span><i></i> Kontribusi valid kamu<?= $selectedGroup ? ' · ' . e($activeGroupName) : '' ?></span>
            <span class="legend-muted"><?= (int) $trend['total_events'] ?> event valid · <?= number_format((float) $trend['total_filtered_delta'], 2) ?> Filtered Delta</span>
        </div>

        <?php if ((int) $trend['total_events'] === 0): ?>
            <div class="empty-state contrib-chart-empty">
                <span class="empty-icon"><?= fs_contrib_svg('chart-no-axes-combined', 24) ?></span>
                <b>Belum ada aktivitas tervalidasi dalam 7 hari terakhir</b>
                <p>Kontribusi harianmu akan muncul di sini setelah aktivitas Google Docs atau GitHub pada tugas kelompok tervalidasi.</p>
            </div>
        <?php else: ?>
            <div class="fs-bar-chart" data-fs-bar-chart role="img" aria-label="Diagram batang tren kontribusi pribadi 7 hari terakhir (WIB)">
                <div class="fs-bar-y" aria-hidden="true">
                    <?php foreach ($yTicks as $tick): ?>
                        <span><?= (int) $tick ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="fs-bar-plot" data-fs-bar-plot>
                    <div class="fs-bar-grid" aria-hidden="true">
                        <span></span><span></span><span></span><span></span><span></span>
                    </div>
                    <div class="fs-bar-cols">
                        <?php foreach ($barDays as $d): ?>
                            <div class="fs-bar-col<?= $d['sum'] > 0 ? ' has-value' : ' is-zero' ?>"
                                 tabindex="0"
                                 role="button"
                                 aria-label="<?= e($d['aria_label']) ?>"
                                 title="<?= e($d['full_date'] . ' · Filtered Delta: ' . $d['sum_formatted'] . ' · Valid Events: ' . $d['count'] . ' event') ?>"
                                 data-bar-date="<?= e($d['full_date']) ?>"
                                 data-bar-delta="<?= e($d['sum_formatted']) ?>"
                                 data-bar-events="<?= (int) $d['count'] ?> event">
                                <div class="fs-bar-track">
                                    <?php if ($d['sum'] > 0): ?>
                                        <span class="fs-bar-fill" style="height: <?= number_format($d['height_pct'], 2, '.', '') ?>%;"></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="fs-bar-tooltip" data-fs-bar-tooltip role="tooltip" hidden>
                        <div class="fs-bar-tooltip-date" data-tt-date></div>
                        <div class="fs-bar-tooltip-row"><span>Filtered Delta</span><strong data-tt-delta></strong></div>
                        <div class="fs-bar-tooltip-row"><span>Valid Events</span><strong data-tt-events></strong></div>
                    </div>
                </div>
            </div>
            <div class="fs-bar-x" aria-hidden="true">
                <?php foreach ($barDays as $d): ?>
                    <span title="<?= e($d['full_date']) ?>"><?= e($d['label']) ?></span>
                <?php endforeach; ?>
            </div>
            <div class="chart-note">Sumber: telemetri tervalidasi resmi WEI V1. Arahkan kursor atau fokuskan batang untuk melihat tanggal, jumlah event valid, dan Filtered Delta.</div>
        <?php endif; ?>
    </section>

    <section class="panel factor-panel">
        <div class="panel-heading">
            <div>
                <div class="panel-title">Porsi Kontribusi WEI V1</div>
                <div class="panel-sub">Ringkasan indikator kontribusi personal pada kelompok terpilih</div>
            </div>
        </div>
        <div class="factor-item">
            <div class="factor-head">
                <span>Porsi Kontribusi WEI V1</span>
                <b><?= $myWeiPercent !== null ? number_format($myWeiPercent, 1) . '%' : 'Belum cukup data' ?></b>
            </div>
            <div class="mini-progress factor-track">
                <span style="width:<?= $myWeiPercent !== null ? min(100, $myWeiPercent) : 0 ?>%"></span>
            </div>
            <small class="muted">Rata-rata tertimbang porsi Filtered Delta kamu pada tugas berbobot kelompok.</small>
        </div>
        <div class="factor-item">
            <div class="factor-head">
                <span>Hari Aktif (7 hari)</span>
                <b><?= (int) $trend['active_days'] ?> / 7 hari</b>
            </div>
            <div class="mini-progress green-progress factor-track">
                <span style="width:<?= min(100, (int) round(((int) $trend['active_days'] / 7) * 100)) ?>%"></span>
            </div>
            <small class="muted">Jumlah hari dengan minimal 1 aktivitas tervalidasi WEI V1.</small>
        </div>
        <div class="factor-callout">
            <span aria-hidden="true"><?= fs_contrib_svg('chart-no-axes-combined', 16) ?></span>
            <p>Indikator ini menggambarkan kontribusi aktivitas tervalidasi WEI V1 kamu, bukan persentase penyelesaian tugas WBS.</p>
        </div>
    </section>
</div>

<!-- PART F: PERBANDINGAN KONTRIBUSI ANGGOTA (SEKUNDER) -->
<?php if ($selectedGroup): ?>
    <section class="panel contrib-comparison-panel" style="margin-bottom:24px;">
        <div class="panel-heading">
            <div>
                <div class="panel-title">Perbandingan Kontribusi Anggota</div>
                <div class="panel-sub">Distribusi WEI V1 seluruh anggota dalam kelompok <b><?= e($activeGroupName) ?></b> menggunakan basis tugas berbobot yang sama.</div>
            </div>
            <span class="status-badge <?= $myWeiHasData ? 'good' : 'waiting' ?>">
                <?= $myWeiHasData ? ((int) ($groupWei['valid_tasks_count'] ?? 0) . ' tugas dinilai') : 'Belum Cukup Data' ?>
            </span>
        </div>

        <?php if (!$myWeiHasData || empty($groupWei['members'])): ?>
            <div class="empty-state">
                <b>Belum ada data kontribusi kelompok</b>
                <p>Perbandingan anggota akan muncul setelah ada aktivitas tervalidasi pada tugas berbobot di kelompok ini.</p>
            </div>
        <?php else: ?>
            <?php
            // Urutkan agar akun login selalu berada di posisi pertama tanpa duplikasi
            $sortedMembers = [];
            foreach ($groupWei['members'] as $mUid => $mInfo) {
                $isMe = strtolower((string) $mUid) === strtolower($userId);
                $entry = ['uid' => (string) $mUid, 'info' => $mInfo, 'is_me' => $isMe];
                if ($isMe) {
                    array_unshift($sortedMembers, $entry);
                } else {
                    $sortedMembers[] = $entry;
                }
            }
            ?>
            <div class="contrib-members-list">
                <?php foreach ($sortedMembers as $item): ?>
                    <?php
                    $mInfo = $item['info'];
                    $isMe = $item['is_me'];
                    $weiPct = $mInfo['wei_percent'] !== null ? round((float) $mInfo['wei_percent'], 1) : 0.0;
                    ?>
                    <div class="contrib-member-row<?= $isMe ? ' is-me' : '' ?>">
                        <div class="contrib-member-top">
                            <div class="contrib-member-identity">
                                <b class="contrib-member-name"><?= e($mInfo['name']) ?></b>
                                <?php if ($isMe): ?>
                                    <span class="pill purple contrib-you-badge">Anda</span>
                                <?php endif; ?>
                                <span class="contrib-member-role">
                                    <?= ($mInfo['role_in_group'] ?? '') === 'ketua' ? 'Project Manager' : 'Anggota' ?>
                                </span>
                            </div>
                            <b class="contrib-member-wei"><?= number_format($weiPct, 1) ?>%</b>
                        </div>
                        <div class="mini-progress contrib-member-progress">
                            <span style="width:<?= min(100, $weiPct) ?>%; background:<?= $isMe ? '#6366f1' : '#10b981' ?>;"></span>
                        </div>
                        <div class="contrib-member-metrics">
                            <span>Filtered Delta: <b><?= number_format((float) $mInfo['filtered_delta_total'], 1) ?></b></span>
                            <span>Raw Delta: <b><?= number_format((float) $mInfo['raw_delta_total'], 1) ?></b></span>
                            <span>Aktivitas Valid: <b><?= (int) $mInfo['valid_events_count'] ?></b> event</span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="contrib-basis-note">
                Dasar perhitungan: Nilai WEI V1 (%) merupakan rata-rata tertimbang dari pangsa Filtered Delta setiap anggota terhadap total Filtered Delta kelompok pada seluruh tugas WBS berbobot (bobot 1–5).
            </p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<!-- PART G: RIWAYAT AKTIVITAS SAYA (SERVER-SIDE PAGINATION & FILTER) -->
<section class="panel contrib-history-panel">
    <div class="panel-heading contrib-history-head">
        <div>
            <div class="panel-title">Riwayat Aktivitas Saya</div>
            <div class="panel-sub">Menampilkan <?= count($historyRows) ?> dari <?= $totalFilteredRows ?> aktivitas pada scope terpilih (halaman <?= $page ?> dari <?= $totalPages ?>).</div>
        </div>
    </div>

    <form class="contrib-history-filters" method="get" action="contributions.php">
        <input type="hidden" name="class_id" value="<?= e($selectedClassId) ?>">
        <input type="hidden" name="group_id" value="<?= e($selectedGroupId) ?>">
        <div class="contrib-filter-search">
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Cari judul tugas atau aktivitas..." aria-label="Cari judul tugas atau aktivitas">
        </div>
        <select name="source" aria-label="Filter sumber aktivitas">
            <option value="all" <?= $filterSource === 'all' ? 'selected' : '' ?>>Semua Sumber</option>
            <option value="gdocs" <?= $filterSource === 'gdocs' ? 'selected' : '' ?>>Google Docs</option>
            <option value="github" <?= $filterSource === 'github' ? 'selected' : '' ?>>GitHub</option>
        </select>
        <select name="status" aria-label="Filter status validasi">
            <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>Semua Status</option>
            <option value="valid" <?= $filterStatus === 'valid' ? 'selected' : '' ?>>Memenuhi kriteria</option>
            <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Menunggu evaluasi</option>
            <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Tidak memenuhi kriteria</option>
            <option value="unverified" <?= $filterStatus === 'unverified' ? 'selected' : '' ?>>Belum dievaluasi</option>
        </select>
        <input type="date" name="date_from" value="<?= e($dateFrom) ?>" aria-label="Dari tanggal" title="Dari tanggal">
        <input type="date" name="date_to" value="<?= e($dateTo) ?>" aria-label="Sampai tanggal" title="Sampai tanggal">
        <button class="btn primary small" type="submit">Terapkan</button>
        <?php if ($filterSource !== 'all' || $filterStatus !== 'all' || $q !== '' || $dateFrom !== '' || $dateTo !== ''): ?>
            <a class="btn secondary small" href="<?= e($buildContribUrl(['source' => 'all', 'status' => 'all', 'q' => '', 'date_from' => '', 'date_to' => '', 'page' => 1])) ?>">Reset</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap">
        <table class="data-table contrib-history-table">
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>Sumber</th>
                    <th>Tugas</th>
                    <th>Aktivitas</th>
                    <th class="num-col">Delta</th>
                    <th>Status Validasi</th>
                    <th>Detail</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$historyRows): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <b>Belum ada aktivitas yang cocok</b>
                                <p>Ubah filter pencarian atau sinkronkan dokumen Google Docs / repositori GitHub pada tugas kelompokmu.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($historyRows as $hr): ?>
                        <?php
                        $meta = is_string($hr['metadata']) ? (json_decode($hr['metadata'], true) ?: []) : (is_array($hr['metadata']) ? $hr['metadata'] : []);
                        $srcLower = strtolower((string) ($hr['source'] ?? ''));
                        $srcLabel = $srcLower === 'github' ? 'GitHub' : ($srcLower === 'gdocs' ? 'Google Docs' : strtoupper($srcLower));
                        $actTitle = trim((string) ($meta['event_type'] ?? $meta['title'] ?? ''));
                        if ($actTitle === '') {
                            $actTitle = $srcLower === 'github' ? 'Commit GitHub' : 'Suntingan Google Docs';
                        }
                        $actDesc = trim((string) ($meta['description'] ?? ''));
                        $valStatus = strtolower(trim((string) ($meta['validation_status'] ?? '')));
                        $entryMode = (string) ($meta['entry_mode'] ?? '');
                        $valReason = $meta['validation_reason'] ?? null;

                        if ($entryMode === 'manual_test') {
                            $badgeClass = '';
                            $statusText = 'Uji Manual';
                        } elseif (in_array($valStatus, ['valid', 'verified', 'terverifikasi'], true)) {
                            $badgeClass = 'good';
                            $statusText = 'Memenuhi kriteria';
                        } elseif (in_array($valStatus, ['pending', 'menunggu kalibrasi bobot'], true)) {
                            $badgeClass = 'waiting';
                            $statusText = 'Menunggu evaluasi';
                        } elseif (in_array($valStatus, ['rejected', 'duplicate', 'unattributed'], true)) {
                            $badgeClass = 'danger';
                            $statusText = 'Tidak memenuhi kriteria';
                        } else {
                            $badgeClass = 'waiting';
                            $statusText = 'Belum dievaluasi';
                        }
                        $wibTime = !empty($hr['activity_timestamp'])
                            ? fs_format_utc_to_jakarta((string) $hr['activity_timestamp'], 'd M Y H:i') . ' WIB'
                            : '—';
                        ?>
                        <tr>
                            <td class="nowrap-cell"><small><?= e($wibTime) ?></small></td>
                            <td class="nowrap-cell">
                                <span class="contrib-source-pill <?= $srcLower === 'github' ? 'is-github' : 'is-gdocs' ?>">
                                    <?= fs_contrib_svg($srcLower === 'github' ? 'github' : 'file-text', 14) ?>
                                    <span><?= e($srcLabel) ?></span>
                                </span>
                            </td>
                            <td>
                                <strong><?= e((string) $hr['task_title']) ?></strong>
                                <div class="muted" style="font-size:11px;"><?= e((string) $hr['group_name']) ?></div>
                            </td>
                            <td>
                                <span class="contrib-act-title"><?= e($actTitle) ?></span>
                                <?php if ($actDesc !== ''): ?>
                                    <div class="contrib-act-desc"><?= e($actDesc) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num-col nowrap-cell">
                                <strong><?= number_format((float) $hr['filtered_delta'], 2) ?></strong>
                                <div class="muted" style="font-size:11px;">Raw: <?= number_format((float) $hr['raw_delta'], 2) ?></div>
                            </td>
                            <td>
                                <span class="status-badge <?= $badgeClass ?>"><?= e($statusText) ?></span>
                                <?php if (!empty($valReason)): ?>
                                    <div class="contrib-reason-sub"><?= e(fs_validation_reason_text((string) $valReason)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <details class="v2-audit-details">
                                    <summary>Lihat</summary>
                                    <div class="v2-audit-details-body">
                                        <div><span>ID Event:</span> <code><?= e(substr((string) $hr['id'], 0, 12)) ?>…</code></div>
                                        <?php if (!empty($hr['external_id'])): ?>
                                            <div><span>External ID:</span> <code><?= e((string) $hr['external_id']) ?></code></div>
                                        <?php endif; ?>
                                        <div><span>Status baku:</span> <code><?= e($valStatus !== '' ? $valStatus : 'none') ?></code></div>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <nav class="contrib-pagination" aria-label="Navigasi halaman riwayat aktivitas">
            <a class="btn secondary small<?= $page <= 1 ? ' is-disabled' : '' ?>"
               href="<?= e($buildContribUrl(['page' => max(1, $page - 1)])) ?>"
               <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>← Sebelumnya</a>
            <span class="contrib-page-info">Halaman <b><?= $page ?></b> dari <b><?= $totalPages ?></b></span>
            <a class="btn secondary small<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
               href="<?= e($buildContribUrl(['page' => min($totalPages, $page + 1)])) ?>"
               <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Berikutnya →</a>
        </nav>
    <?php endif; ?>
</section>

<!-- PANEL SIMULASI UJI MANUAL (TIDAK MEMENGARUHI WEI RESMI) -->
<section class="panel task-create-panel" style="margin-top:24px;">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Catatan Telemetri Uji (Simulasi Manual)</div>
            <div class="panel-sub">Gunakan hanya untuk menguji penyimpanan database. Catatan manual diberi tanda khusus dan <b>tidak diperhitungkan dalam evaluasi skor WEI resmi</b>.</div>
        </div>
        <span class="status-badge waiting">Uji Mandiri</span>
    </div>

    <?php if (!$allGroups): ?>
        <div class="flash error">Buat atau gabung kelompok sebelum mencatat aktivitas uji.</div>
    <?php else: ?>
        <form method="post" action="actions/add_telemetry.php" class="form-grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <div class="field-wide">
                <label>Deskripsi aktivitas uji <span class="text-danger">*</span></label>
                <input name="title" maxlength="50" required placeholder="Contoh: Pengujian koneksi">
            </div>
            <div>
                <label>Kelompok <span class="text-danger">*</span></label>
                <select name="group_id" required>
                    <?php foreach ($allGroups as $g): ?>
                        <option value="<?= e($g['id']) ?>" <?= (string) $g['id'] === $selectedGroupId ? 'selected' : '' ?>><?= e($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Jenis sumber yang disimulasikan</label>
                <select name="source">
                    <option value="gdocs">Google Docs</option>
                    <option value="github">GitHub</option>
                </select>
            </div>
            <div>
                <label>Delta uji (0–100)</label>
                <input type="number" name="points" min="0" max="100" step="0.01" value="1" required>
            </div>
            <div class="field-actions">
                <button class="btn secondary" type="submit">Simpan Catatan Uji Manual →</button>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php
$shadowV2 = fs_get_shadow_v2_dataset(
    $user,
    $pdo,
    $selectedGroupId !== '' ? $selectedGroupId : null,
    $userId
);
echo fs_render_shadow_v2_panel($shadowV2, [
    'show_comparison' => true,
    'show_detail' => true,
    'max_detail_rows' => 25,
]);
?>

<div class="factor-callout wei-disclaimer-callout">
    <span class="wei-disclaimer-icon" aria-hidden="true"><?= fs_contrib_svg('chart-no-axes-combined', 18) ?></span>
    <p><b>Batasan Penilaian FairShare:</b> Weighted Effort Index (WEI) adalah indikator proporsi kontribusi aktivitas kolaboratif yang berhasil dikumpulkan dan divalidasi FairShare, bukan ukuran mutlak kualitas pekerjaan maupun nilai akademik otomatis mahasiswa.</p>
</div>

<?php layout_end(); ?>
