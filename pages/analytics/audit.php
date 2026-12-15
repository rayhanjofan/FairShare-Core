<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/bootstrap.php';
require_once FS_ROOT . '/integrations/google/google_service.php';
require_once FS_ROOT . '/integrations/github/github_service.php';

$user = require_login();
$userId = (string) $user['id'];
$teacher = is_teacher($user);
$isAdmin = (($user['role'] ?? '') === 'admin');
$pdo = require_db();

// 1. Otorisasi & Daftar Kelas/Kelompok yang dapat diakses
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
            ];
        }
    }
}

// 2. Filter Konteks (class_id & group_id tervalidasi server-side)
$reqClassId = strtolower(trim((string) ($_GET['class_id'] ?? 'all')));
$reqGroupId = strtolower(trim((string) ($_GET['group_id'] ?? 'all')));

$selectedClassId = ($reqClassId !== 'all' && valid_uuid($reqClassId) && isset($classMap[$reqClassId])) ? $reqClassId : 'all';
$filteredGroups = ($selectedClassId !== 'all' && isset($groupsByClass[$selectedClassId]))
    ? $groupsByClass[$selectedClassId]
    : $allGroups;

$selectedGroup = null;
$selectedGroupId = 'all';
if ($reqGroupId !== 'all' && valid_uuid($reqGroupId) && isset($groupMap[$reqGroupId])) {
    $cand = $groupMap[$reqGroupId];
    $candParent = strtolower(trim((string) ($cand['parent_group_id'] ?? '')));
    if ($selectedClassId === 'all' || $candParent === $selectedClassId) {
        $selectedGroup = $cand;
        $selectedGroupId = $reqGroupId;
        if ($selectedClassId === 'all' && $candParent !== '') {
            $selectedClassId = $candParent;
            $filteredGroups = $groupsByClass[$selectedClassId] ?? $allGroups;
        }
    }
}

$scopedGroupIds = [];
if ($selectedGroupId !== 'all') {
    $scopedGroupIds = [$selectedGroupId];
} else {
    foreach ($filteredGroups as $fg) {
        $fgId = strtolower(trim((string) ($fg['id'] ?? '')));
        if ($fgId !== '' && valid_uuid($fgId)) {
            $scopedGroupIds[] = $fgId;
        }
    }
}

// Ketua kelompok (PM) dapat melihat aktivitas anggota pada kelompok yang ia pimpin
$isGroupLeader = false;
if (!$teacher && $selectedGroup !== null) {
    $pmUid = strtolower(trim((string) ($selectedGroup['project_manager']['user_id'] ?? '')));
    $isGroupLeader = ($pmUid !== '' && $pmUid === strtolower($userId));
}
$canSeeGroupMembers = $teacher || $isGroupLeader;

// Daftar anggota pada cakupan terpilih (hanya jika $canSeeGroupMembers)
$memberOptions = [];
if ($canSeeGroupMembers && $scopedGroupIds !== []) {
    $mStmt = $pdo->prepare("
        SELECT DISTINCT u.id::text AS id, u.name
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        WHERE gm.group_id = ANY(CAST(:gids AS uuid[]))
          AND u.role = 'mahasiswa'
        ORDER BY u.name ASC
    ");
    $mStmt->execute(['gids' => '{' . implode(',', $scopedGroupIds) . '}']);
    foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
        $memberOptions[strtolower((string) $mr['id'])] = (string) $mr['name'];
    }
}

// Filter tambahan
$filterMember = strtolower(trim((string) ($_GET['member_id'] ?? 'all')));
if (!$canSeeGroupMembers || $filterMember === 'all' || !valid_uuid($filterMember) || !isset($memberOptions[$filterMember])) {
    $filterMember = 'all';
}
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
$perPage = 15;
$page = max(1, (int) ($_GET['page'] ?? 1));

$buildAuditUrl = static function (array $overrides = []) use (
    $selectedClassId,
    $selectedGroupId,
    $filterMember,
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
        'member_id' => $filterMember,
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
        if (in_array($k, ['class_id', 'group_id', 'member_id', 'source', 'status'], true) && $v === 'all') {
            continue;
        }
        if ($k === 'page' && (int) $v <= 1) {
            continue;
        }
        $clean[$k] = $v;
    }
    return 'audit.php' . ($clean !== [] ? '?' . http_build_query($clean) : '');
};

// Helper ikon & label manusiawi
function fs_audit_svg(string $name, int $size = 18): string
{
    $attrs = 'viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'activity' => '<svg ' . $attrs . '><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
        'shield-check' => '<svg ' . $attrs . '><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
        'plug-zap' => '<svg ' . $attrs . '><path d="M6.3 20.3a2.4 2.4 0 0 0 3.4 0L12 18l-6-6-2.3 2.3a2.4 2.4 0 0 0 0 3.4Z"/><path d="m2 22 3-3"/><path d="M7.5 13.5 10 11"/><path d="M10.5 16.5 13 14"/><path d="m18 3-4 4h6l-4 4"/></svg>',
        'clock' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        'file-text' => '<svg ' . $attrs . '><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        'github' => '<svg ' . $attrs . '><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.403 5.403 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
}

function fs_audit_human_activity_label(string $source, string $rawTitle): string
{
    $norm = strtolower(trim($rawTitle));
    $src = strtolower(trim($source));
    if ($src === 'gdocs') {
        return match ($norm) {
            'edit', 'update', 'document_edit', 'gdocs_edit' => 'Dokumen diperbarui',
            'create', 'document_create' => 'Dokumen dibuat',
            'comment', 'reply' => 'Komentar pada dokumen',
            default => ($rawTitle !== '' && !str_contains($norm, '_')) ? $rawTitle : 'Aktivitas kolaborasi dokumen',
        };
    }
    if ($src === 'github') {
        return match ($norm) {
            'push', 'commit', 'github_push', 'github_commit' => 'Perubahan repositori',
            'pull_request', 'pr_merge' => 'Kontribusi pull request',
            default => ($rawTitle !== '' && !str_contains($norm, '_')) ? $rawTitle : 'Aktivitas kode tercatat',
        };
    }
    return $rawTitle !== '' ? $rawTitle : 'Aktivitas kolaborasi';
}

// 3. Scope Dasar SQL (sama persis untuk kartu ringkasan & riwayat kolaborasi)
// Hanya menghitung aktivitas kolaborasi Google Docs / GitHub dan mengecualikan manual_test.
$baseWhere = [
    "COALESCE(tl.metadata->>'entry_mode', '') <> 'manual_test'",
    "LOWER(tl.source) IN ('gdocs', 'github')",
];
$baseParams = [];

if ($scopedGroupIds !== []) {
    $baseWhere[] = 'tl.group_id = ANY(CAST(:scoped_gids AS uuid[]))';
    $baseParams['scoped_gids'] = '{' . implode(',', $scopedGroupIds) . '}';
} else {
    $baseWhere[] = '1 = 0';
}

if (!$canSeeGroupMembers) {
    $baseWhere[] = 'tl.user_id = CAST(:self_uid AS uuid)';
    $baseParams['self_uid'] = $userId;
}

$baseWhereSql = implode(' AND ', $baseWhere);

// 4. Ringkasan Audit & Status Sumber (Query terpisah dari filter tabel pencarian agar kartu tetap merepresentasikan scope kelas/kelompok)
// Kriteria valid_events diselaraskan persis dengan aturan kelayakan resmi WEI V1 (fn_group_wei_summary).
$summaryStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_events,
        COUNT(*) FILTER (
            WHERE tl.task_id IS NOT NULL
              AND tl.user_id IS NOT NULL
              AND tl.raw_delta >= 0
              AND tl.filtered_delta > 0
              AND LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('valid', 'verified', 'terverifikasi')
              AND EXISTS (
                  SELECT 1 FROM public.tasks t
                  WHERE t.id = tl.task_id AND t.group_id = tl.group_id
              )
              AND EXISTS (
                  SELECT 1
                  FROM public.group_members gm
                  JOIN public.users u ON u.id = gm.user_id
                  WHERE gm.group_id = tl.group_id
                    AND gm.user_id = tl.user_id
                    AND u.role = 'mahasiswa'
              )
        ) AS valid_events,
        COUNT(*) FILTER (WHERE LOWER(tl.source) = 'gdocs') AS gdocs_events,
        COUNT(*) FILTER (WHERE LOWER(tl.source) = 'github') AS github_events,
        MAX(tl.activity_timestamp)::text AS last_activity_at,
        MAX(tl.activity_timestamp) FILTER (WHERE LOWER(tl.source) = 'gdocs')::text AS last_gdocs_at,
        MAX(tl.activity_timestamp) FILTER (WHERE LOWER(tl.source) = 'github')::text AS last_github_at
    FROM public.telemetry_logs tl
    JOIN public.groups g ON g.id = tl.group_id AND g.group_type = 'team'
    WHERE $baseWhereSql
");
$summaryStmt->execute($baseParams);
$summaryRow = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$totalRecorded = (int) ($summaryRow['total_events'] ?? 0);
$totalValidated = (int) ($summaryRow['valid_events'] ?? 0);
$gdocsCount = (int) ($summaryRow['gdocs_events'] ?? 0);
$githubCount = (int) ($summaryRow['github_events'] ?? 0);
$lastActivityAt = !empty($summaryRow['last_activity_at']) ? (string) $summaryRow['last_activity_at'] : null;
$lastGdocsAt = !empty($summaryRow['last_gdocs_at']) ? (string) $summaryRow['last_gdocs_at'] : null;
$lastGithubAt = !empty($summaryRow['last_github_at']) ? (string) $summaryRow['last_github_at'] : null;

// Status koneksi layanan (konservatif: bedakan akun terdaftar, izin aktif, dan kesiapan app)
$apiSummary = fs_get_api_integrations_summary($user);
$googleConnected = in_array('google', $apiSummary['providers'] ?? [], true);
$googleConnectedCount = (int) (($apiSummary['details_by_provider']['google'] ?? 0));
$googleHasRecordOnly = false;
if (!$googleConnected && !$teacher) {
    $gRecStmt = $pdo->prepare("SELECT 1 FROM public.user_integrations WHERE user_id = CAST(:uid AS uuid) AND provider = 'google' LIMIT 1");
    $gRecStmt->execute(['uid' => $userId]);
    $googleHasRecordOnly = (bool) $gRecStmt->fetchColumn();
}
$googlePillClass = $googleConnected ? 'success' : ($googleHasRecordOnly ? 'warning' : 'muted');
$googleStatusText = $googleConnected
    ? ($teacher ? "Aktif ($googleConnectedCount akun)" : 'Terhubung (Audit aktif)')
    : ($googleHasRecordOnly ? 'Perlu izin / hubungkan ulang' : 'Belum terhubung');

$githubConnectedCount = 0;
$githubActiveInstallCount = 0;
if (fs_github_app_schema_available($pdo)) {
    try {
        if ($canSeeGroupMembers && $scopedGroupIds !== []) {
            $ghConnStmt = $pdo->prepare("
                SELECT COUNT(DISTINCT ga.user_id)
                FROM public.github_user_accounts ga
                JOIN public.group_members gm ON gm.user_id = ga.user_id
                WHERE ga.disconnected_at IS NULL
                  AND gm.group_id = ANY(CAST(:gids AS uuid[]))
            ");
            $ghConnStmt->execute(['gids' => '{' . implode(',', $scopedGroupIds) . '}']);
            $githubConnectedCount = (int) $ghConnStmt->fetchColumn();

            $ghInstStmt = $pdo->prepare("
                SELECT COUNT(DISTINCT ga.user_id)
                FROM public.github_user_accounts ga
                JOIN public.group_members gm ON gm.user_id = ga.user_id
                JOIN public.github_app_installations gi ON gi.user_id = ga.user_id AND gi.status = 'active'
                WHERE ga.disconnected_at IS NULL
                  AND gm.group_id = ANY(CAST(:gids AS uuid[]))
            ");
            $ghInstStmt->execute(['gids' => '{' . implode(',', $scopedGroupIds) . '}']);
            $githubActiveInstallCount = (int) $ghInstStmt->fetchColumn();
        } else {
            $ghConnStmt = $pdo->prepare("SELECT COUNT(*) FROM public.github_user_accounts WHERE user_id = CAST(:uid AS uuid) AND disconnected_at IS NULL");
            $ghConnStmt->execute(['uid' => $userId]);
            $githubConnectedCount = (int) $ghConnStmt->fetchColumn();

            $ghInstStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM public.github_user_accounts ga
                JOIN public.github_app_installations gi ON gi.user_id = ga.user_id AND gi.status = 'active'
                WHERE ga.user_id = CAST(:uid AS uuid) AND ga.disconnected_at IS NULL
            ");
            $ghInstStmt->execute(['uid' => $userId]);
            $githubActiveInstallCount = (int) $ghInstStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $githubConnectedCount = 0;
        $githubActiveInstallCount = 0;
    }
}
$githubReady = $githubActiveInstallCount > 0;
$githubAccountOnly = !$githubReady && $githubConnectedCount > 0;
$githubPillClass = $githubReady ? 'success' : ($githubAccountOnly ? 'warning' : 'muted');
$githubStatusText = $githubReady
    ? ($teacher ? "Aktif ($githubActiveInstallCount akun)" : 'Terhubung (App aktif)')
    : ($githubAccountOnly ? ($teacher ? "Terverifikasi ($githubConnectedCount akun, App belum aktif)" : 'Terverifikasi (App belum terpasang)') : 'Belum terhubung');

$connectedServicesCount = ($googleConnected ? 1 : 0) + ($githubReady ? 1 : 0);

// 5. Filter Riwayat Aktivitas Kolaborasi & Pagination Server-Side
$listWhere = $baseWhere;
$listParams = $baseParams;

if ($filterMember !== 'all') {
    $listWhere[] = 'tl.user_id = CAST(:member_uid AS uuid)';
    $listParams['member_uid'] = $filterMember;
}
if ($filterSource !== 'all') {
    $listWhere[] = 'LOWER(tl.source) = :source';
    $listParams['source'] = $filterSource;
}
if ($filterStatus === 'valid') {
    $listWhere[] = "LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('valid', 'verified', 'terverifikasi')";
} elseif ($filterStatus === 'pending') {
    $listWhere[] = "LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('pending', 'menunggu kalibrasi bobot')";
} elseif ($filterStatus === 'rejected') {
    $listWhere[] = "LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) IN ('rejected', 'duplicate', 'unattributed')";
} elseif ($filterStatus === 'unverified') {
    $listWhere[] = "LOWER(TRIM(COALESCE(tl.metadata->>'validation_status', ''))) NOT IN ('valid', 'verified', 'terverifikasi', 'pending', 'menunggu kalibrasi bobot', 'rejected', 'duplicate', 'unattributed')";
}
if ($q !== '') {
    $listWhere[] = "(COALESCE(t.title, '') ILIKE :q OR COALESCE(u.name, '') ILIKE :q OR COALESCE(tl.metadata->>'event_type', '') ILIKE :q OR COALESCE(tl.metadata->>'title', '') ILIKE :q OR COALESCE(tl.metadata->>'description', '') ILIKE :q)";
    $listParams['q'] = '%' . $q . '%';
}

$tzJakarta = new DateTimeZone('Asia/Jakarta');
$tzUtc = new DateTimeZone('UTC');
if ($dateFrom !== '') {
    $dtFrom = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateFrom . ' 00:00:00', $tzJakarta);
    if ($dtFrom) {
        $listWhere[] = 'tl.activity_timestamp >= CAST(:date_from AS timestamp)';
        $listParams['date_from'] = $dtFrom->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    }
}
if ($dateTo !== '') {
    $dtTo = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTo . ' 23:59:59', $tzJakarta);
    if ($dtTo) {
        $listWhere[] = 'tl.activity_timestamp <= CAST(:date_to AS timestamp)';
        $listParams['date_to'] = $dtTo->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    }
}

$listWhereSql = implode(' AND ', $listWhere);

if (($_GET['export'] ?? '') === 'csv') {
    $csvSql = "
        SELECT
            tl.source,
            COALESCE(NULLIF(tl.metadata->>'event_type',''), NULLIF(tl.metadata->>'title',''), '') AS raw_event,
            COALESCE(t.title, 'Tugas Tidak Tertaut') AS task_title,
            COALESCE(u.name, 'Belum Teridentifikasi') AS member_name,
            g.name AS group_name,
            tl.activity_timestamp::text AS activity_timestamp,
            tl.metadata
        FROM public.telemetry_logs tl
        LEFT JOIN public.users u ON u.id = tl.user_id
        LEFT JOIN public.tasks t ON t.id = tl.task_id
        JOIN public.groups g ON g.id = tl.group_id AND g.group_type = 'team'
        WHERE $listWhereSql
        ORDER BY tl.activity_timestamp DESC
    ";
    $csvStmt = $pdo->prepare($csvSql);
    $csvStmt->execute($listParams);
    $csvRows = $csvStmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fairshare-audit-kontribusi-' . date('Ymd-His') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Aktivitas', 'Tugas', 'Anggota', 'Kelompok', 'Sumber', 'Waktu (WIB)', 'Status Validasi']);
    foreach ($csvRows as $r) {
        $meta = is_string($r['metadata']) ? (json_decode($r['metadata'], true) ?: []) : (is_array($r['metadata']) ? $r['metadata'] : []);
        $vs = strtolower(trim((string) ($meta['validation_status'] ?? '')));
        $statusText = in_array($vs, ['valid', 'verified', 'terverifikasi'], true)
            ? 'Memenuhi kriteria'
            : (in_array($vs, ['pending', 'menunggu kalibrasi bobot'], true)
                ? 'Menunggu evaluasi'
                : (in_array($vs, ['rejected', 'duplicate', 'unattributed'], true) ? 'Tidak memenuhi kriteria' : 'Belum dievaluasi'));
        $srcText = strtolower((string) $r['source']) === 'github' ? 'GitHub' : 'Google Docs';
        fputcsv($o, [
            fs_audit_human_activity_label((string) $r['source'], (string) $r['raw_event']),
            (string) $r['task_title'],
            (string) $r['member_name'],
            (string) $r['group_name'],
            $srcText,
            fs_format_utc_to_jakarta((string) $r['activity_timestamp'], 'd M Y H:i') . ' WIB',
            $statusText,
        ]);
    }
    fclose($o);
    exit;
}

$countStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM public.telemetry_logs tl
    LEFT JOIN public.users u ON u.id = tl.user_id
    LEFT JOIN public.tasks t ON t.id = tl.task_id
    JOIN public.groups g ON g.id = tl.group_id AND g.group_type = 'team'
    WHERE $listWhereSql
");
$countStmt->execute($listParams);
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare("
    SELECT
        tl.id::text AS id,
        tl.source,
        tl.raw_delta,
        tl.filtered_delta,
        tl.activity_timestamp::text AS activity_timestamp,
        tl.metadata,
        COALESCE(NULLIF(tl.metadata->>'event_type',''), NULLIF(tl.metadata->>'title',''), '') AS raw_event,
        COALESCE(t.title, 'Tugas Tidak Tertaut') AS task_title,
        COALESCE(u.name, 'Belum Teridentifikasi') AS member_name,
        g.name AS group_name
    FROM public.telemetry_logs tl
    LEFT JOIN public.users u ON u.id = tl.user_id
    LEFT JOIN public.tasks t ON t.id = tl.task_id
    JOIN public.groups g ON g.id = tl.group_id AND g.group_type = 'team'
    WHERE $listWhereSql
    ORDER BY tl.activity_timestamp DESC
    LIMIT :limit OFFSET :offset
");
foreach ($listParams as $k => $v) {
    $listStmt->bindValue(':' . $k, $v);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$auditRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Audit & Kontribusi';
layout_start($pageTitle, 'audit');
page_heading(
    $teacher ? 'DOSEN / MONITORING & AUDIT' : 'ANALISIS / AUDIT & KONTRIBUSI',
    $pageTitle,
    'Pantau aktivitas kolaborasi, sumber data, dan status validasi kontribusi kelompok.',
    button('↓ Ekspor CSV', $buildAuditUrl(['export' => 'csv', 'page' => null]), 'secondary')
);

if ($teacher) {
    echo monitoring_tabs('audit');
}
?>

<!-- KONTEKS & FILTER KELAS / KELOMPOK -->
<?php if (count($allGroups) > 1 || count($classMap) > 1): ?>
    <section class="panel audit-scope-panel">
        <form class="audit-scope-form" method="get" action="audit.php">
            <div class="contrib-filter-field">
                <label for="auditClassFilter">Kelas</label>
                <select id="auditClassFilter" name="class_id" onchange="this.form.group_id.value='all'; this.form.submit();">
                    <option value="all" <?= $selectedClassId === 'all' ? 'selected' : '' ?>>Semua Kelas</option>
                    <?php foreach ($classMap as $cid => $cls): ?>
                        <option value="<?= e($cid) ?>" <?= $cid === $selectedClassId ? 'selected' : '' ?>>
                            <?= e((string) ($cls['name'] ?? 'Kelas')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="contrib-filter-field">
                <label for="auditGroupFilter">Kelompok</label>
                <select id="auditGroupFilter" name="group_id" onchange="this.form.submit();">
                    <option value="all" <?= $selectedGroupId === 'all' ? 'selected' : '' ?>>Semua Kelompok</option>
                    <?php foreach ($filteredGroups as $fg): ?>
                        <?php $fgId = strtolower((string) $fg['id']); ?>
                        <option value="<?= e($fgId) ?>" <?= $fgId === $selectedGroupId ? 'selected' : '' ?>>
                            <?= e((string) $fg['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($filterSource !== 'all'): ?><input type="hidden" name="source" value="<?= e($filterSource) ?>"><?php endif; ?>
            <?php if ($filterStatus !== 'all'): ?><input type="hidden" name="status" value="<?= e($filterStatus) ?>"><?php endif; ?>
            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
        </form>
    </section>
<?php endif; ?>

<!-- A. RINGKASAN AUDIT -->
<div class="stats-grid four-stats audit-kpi-grid">
    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">AKTIVITAS TERCATAT</span>
            <span class="stat-icon blue"><?= fs_audit_svg('activity') ?></span>
        </div>
        <div class="stat-number"><?= $totalRecorded ?><small> aktivitas</small></div>
        <div class="stat-foot">
            <span class="muted">Google Docs: <?= $gdocsCount ?> · GitHub: <?= $githubCount ?></span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">AKTIVITAS TERVALIDASI</span>
            <span class="stat-icon green"><?= fs_audit_svg('shield-check') ?></span>
        </div>
        <div class="stat-number"><?= $totalValidated ?><small> valid</small></div>
        <div class="stat-foot">
            <span class="pill green-pill">Kriteria WEI V1</span>
            <span class="muted"><?= $totalRecorded > 0 ? round(($totalValidated / $totalRecorded) * 100, 1) : 0 ?>% dari tercatat</span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">SUMBER AKTIVITAS</span>
            <span class="stat-icon violet"><?= fs_audit_svg('plug-zap') ?></span>
        </div>
        <div class="stat-number"><?= $connectedServicesCount ?><small> / 2 terhubung</small></div>
        <div class="stat-foot">
            <span class="muted">Google Docs &amp; GitHub sesuai status koneksi</span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">AKTIVITAS TERAKHIR</span>
            <span class="stat-icon orange"><?= fs_audit_svg('clock') ?></span>
        </div>
        <div class="stat-number contrib-last-ts">
            <?php if ($lastActivityAt !== null): ?>
                <?= e(fs_format_utc_to_jakarta($lastActivityAt, 'd M Y')) ?><small> <?= e(fs_format_utc_to_jakarta($lastActivityAt, 'H:i')) ?> WIB</small>
            <?php else: ?>
                <span class="contrib-empty-metric">Belum ada</span>
            <?php endif; ?>
        </div>
        <div class="stat-foot">
            <span class="muted">Pembaruan aktivitas kolaborasi terbaru</span>
        </div>
    </article>
</div>

<!-- B. SUMBER AKTIVITAS -->
<section class="panel audit-sources-panel">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Sumber Aktivitas Kolaborasi</div>
            <div class="panel-sub">Status koneksi layanan dan penerimaan aktivitas pada cakupan yang dipilih.</div>
        </div>
    </div>
    <div class="audit-sources-grid">
        <article class="audit-source-card">
            <div class="audit-source-head">
                <div class="integ-logo is-google" aria-hidden="true"><?= fs_audit_svg('file-text', 20) ?></div>
                <div>
                    <h3>Google Docs</h3>
                    <p>Mencatat riwayat penyuntingan dokumen tugas kelompok.</p>
                </div>
                <span class="status-pill <?= $googlePillClass ?>">
                    <?= e($googleStatusText) ?>
                </span>
            </div>
            <div class="audit-source-meta">
                <span>Aktivitas diterima: <b><?= $gdocsCount ?></b></span>
                <span><?= $lastGdocsAt ? 'Terakhir: ' . e(fs_format_utc_to_jakarta($lastGdocsAt, 'd M Y H:i')) . ' WIB' : 'Belum ada aktivitas yang disinkronkan' ?></span>
            </div>
        </article>

        <article class="audit-source-card">
            <div class="audit-source-head">
                <div class="integ-logo is-github" aria-hidden="true"><?= fs_audit_svg('github', 20) ?></div>
                <div>
                    <h3>GitHub</h3>
                    <p>Mencatat perubahan kode dan commit pada repositori tugas.</p>
                </div>
                <span class="status-pill <?= $githubPillClass ?>">
                    <?= e($githubStatusText) ?>
                </span>
            </div>
            <div class="audit-source-meta">
                <span>Aktivitas diterima: <b><?= $githubCount ?></b></span>
                <span><?= $lastGithubAt ? 'Terakhir: ' . e(fs_format_utc_to_jakarta($lastGithubAt, 'd M Y H:i')) . ' WIB' : 'Belum ada aktivitas yang disinkronkan' ?></span>
            </div>
        </article>
    </div>
</section>

<!-- C. RIWAYAT AKTIVITAS KOLABORASI -->
<section class="panel audit-history-panel">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Riwayat Aktivitas Kolaborasi</div>
            <div class="panel-sub">Menampilkan <?= count($auditRows) ?> dari <?= $totalRows ?> aktivitas kolaborasi (halaman <?= $page ?> dari <?= $totalPages ?>).</div>
        </div>
        <span class="pill purple class-count-badge"><?= $totalRows ?> aktivitas</span>
    </div>

    <form class="contrib-history-filters" method="get" action="audit.php">
        <input type="hidden" name="class_id" value="<?= e($selectedClassId) ?>">
        <input type="hidden" name="group_id" value="<?= e($selectedGroupId) ?>">
        <div class="contrib-filter-search">
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Cari aktivitas, tugas, atau anggota..." aria-label="Cari aktivitas">
        </div>
        <?php if ($canSeeGroupMembers && count($memberOptions) > 0): ?>
            <select name="member_id" aria-label="Filter anggota">
                <option value="all" <?= $filterMember === 'all' ? 'selected' : '' ?>>Semua Anggota</option>
                <?php foreach ($memberOptions as $mUid => $mName): ?>
                    <option value="<?= e($mUid) ?>" <?= $mUid === $filterMember ? 'selected' : '' ?>><?= e($mName) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select name="source" aria-label="Filter sumber">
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
        <input type="date" name="date_from" value="<?= e($dateFrom) ?>" aria-label="Dari tanggal">
        <input type="date" name="date_to" value="<?= e($dateTo) ?>" aria-label="Sampai tanggal">
        <button class="btn primary small" type="submit">Terapkan</button>
        <?php if ($filterMember !== 'all' || $filterSource !== 'all' || $filterStatus !== 'all' || $q !== '' || $dateFrom !== '' || $dateTo !== ''): ?>
            <a class="btn secondary small" href="<?= e($buildAuditUrl(['member_id' => 'all', 'source' => 'all', 'status' => 'all', 'q' => '', 'date_from' => '', 'date_to' => '', 'page' => 1])) ?>">Reset</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap">
        <table class="data-table audit-collab-table">
            <thead>
                <tr>
                    <th>Aktivitas</th>
                    <th>Anggota</th>
                    <th>Sumber</th>
                    <th>Waktu</th>
                    <th>Status Validasi</th>
                    <th>Detail</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$auditRows): ?>
                    <tr>
                        <td colspan="6">
                            <div class="empty-state">
                                <b>Belum ada aktivitas kolaborasi tercatat</b>
                                <p>Aktivitas Google Docs atau GitHub akan muncul di sini setelah dokumen atau repositori disinkronkan pada tugas kelompok.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($auditRows as $ar): ?>
                        <?php
                        $meta = is_string($ar['metadata']) ? (json_decode($ar['metadata'], true) ?: []) : (is_array($ar['metadata']) ? $ar['metadata'] : []);
                        $srcLower = strtolower((string) ($ar['source'] ?? ''));
                        $srcLabel = $srcLower === 'github' ? 'GitHub' : 'Google Docs';
                        $humanLabel = fs_audit_human_activity_label($srcLower, (string) ($ar['raw_event'] ?? ''));
                        $vs = strtolower(trim((string) ($meta['validation_status'] ?? '')));
                        $valReason = trim((string) ($meta['validation_reason'] ?? ''));
                        if (in_array($vs, ['valid', 'verified', 'terverifikasi'], true)) {
                            $badgeClass = 'good';
                            $statusLabel = 'Memenuhi kriteria';
                        } elseif (in_array($vs, ['pending', 'menunggu kalibrasi bobot'], true)) {
                            $badgeClass = 'waiting';
                            $statusLabel = 'Menunggu evaluasi';
                        } elseif (in_array($vs, ['rejected', 'duplicate', 'unattributed'], true)) {
                            $badgeClass = 'danger';
                            $statusLabel = 'Tidak memenuhi kriteria';
                        } else {
                            $badgeClass = 'waiting';
                            $statusLabel = 'Belum dievaluasi';
                        }
                        $wibTime = !empty($ar['activity_timestamp'])
                            ? fs_format_utc_to_jakarta((string) $ar['activity_timestamp'], 'd M Y H:i') . ' WIB'
                            : '—';
                        $descText = trim((string) ($meta['description'] ?? ''));
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($humanLabel) ?></strong>
                                <div class="muted" style="font-size:11px;"><?= e((string) $ar['task_title']) ?> · <?= e((string) $ar['group_name']) ?></div>
                            </td>
                            <td class="nowrap-cell"><?= e((string) $ar['member_name']) ?></td>
                            <td class="nowrap-cell">
                                <span class="contrib-source-pill <?= $srcLower === 'github' ? 'is-github' : 'is-gdocs' ?>">
                                    <?= fs_audit_svg($srcLower === 'github' ? 'github' : 'file-text', 14) ?>
                                    <span><?= e($srcLabel) ?></span>
                                </span>
                            </td>
                            <td class="nowrap-cell"><small><?= e($wibTime) ?></small></td>
                            <td>
                                <span class="status-badge <?= $badgeClass ?>"><?= e($statusLabel) ?></span>
                                <?php if ($valReason !== ''): ?>
                                    <div class="contrib-reason-sub"><?= e(fs_validation_reason_text($valReason)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <details class="v2-audit-details">
                                    <summary>Lihat</summary>
                                    <div class="v2-audit-details-body">
                                        <div><span>Tugas:</span> <?= e((string) $ar['task_title']) ?></div>
                                        <div><span>Kelompok:</span> <?= e((string) $ar['group_name']) ?></div>
                                        <div><span>Filtered Delta:</span> <?= number_format((float) $ar['filtered_delta'], 2) ?> (Raw: <?= number_format((float) $ar['raw_delta'], 2) ?>)</div>
                                        <?php if ($descText !== ''): ?>
                                            <div><span>Keterangan:</span> <?= e($descText) ?></div>
                                        <?php endif; ?>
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
        <nav class="contrib-pagination" aria-label="Navigasi halaman audit aktivitas">
            <a class="btn secondary small<?= $page <= 1 ? ' is-disabled' : '' ?>"
               href="<?= e($buildAuditUrl(['page' => max(1, $page - 1)])) ?>"
               <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>← Sebelumnya</a>
            <span class="contrib-page-info">Halaman <b><?= $page ?></b> dari <b><?= $totalPages ?></b></span>
            <a class="btn secondary small<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
               href="<?= e($buildAuditUrl(['page' => min($totalPages, $page + 1)])) ?>"
               <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Berikutnya →</a>
        </nav>
    <?php endif; ?>
</section>

<!-- D. INFORMASI VALIDASI KONTRIBUSI -->
<section class="panel audit-validation-info">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Informasi Validasi Kontribusi (WEI V1)</div>
            <div class="panel-sub">Status validasi memeriksa apakah aktivitas kolaborasi memenuhi kriteria perhitungan kontribusi resmi WEI V1.</div>
        </div>
        <span class="status-pill success">WEI V1 — Dasar Resmi</span>
    </div>
    <div class="audit-legend-grid">
        <div class="audit-legend-item"><span class="status-badge good">Memenuhi kriteria</span><small>Aktivitas terverifikasi dan dihitung dalam skor resmi WEI V1.</small></div>
        <div class="audit-legend-item"><span class="status-badge waiting">Menunggu evaluasi</span><small>Aktivitas sedang menunggu proses sinkronisasi atau kalibrasi.</small></div>
        <div class="audit-legend-item"><span class="status-badge danger">Tidak memenuhi kriteria</span><small>Tidak dihitung karena duplikat, di luar dokumen tugas, atau tidak teridentifikasi.</small></div>
        <div class="audit-legend-item"><span class="status-badge">Belum dievaluasi</span><small>Aktivitas tercatat sebelum pemeriksaan validasi berjalan.</small></div>
    </div>
</section>

<?php if ($isAdmin): ?>
    <?php $uiLogs = read_data('activity.json', []); ?>
    <section class="panel audit-admin-diag">
        <details>
            <summary class="audit-diag-summary">Diagnostik Sistem &amp; Log Antarmuka (Khusus Admin — <?= count($uiLogs) ?> entri lokal)</summary>
            <div class="audit-timeline" style="margin-top:14px;">
                <?php if (!$uiLogs): ?>
                    <p class="muted">Belum ada catatan antarmuka lokal.</p>
                <?php else: ?>
                    <?php foreach (array_slice($uiLogs, 0, 25) as $l): ?>
                        <div class="audit-entry">
                            <span class="audit-icon <?= e($l['type'] ?? 'info') ?>"><?= ($l['type'] ?? '') === 'success' ? '✓' : '↗' ?></span>
                            <div class="audit-copy">
                                <b><?= e($l['title'] ?? 'Aktivitas') ?></b>
                                <p><?= e($l['detail'] ?? '') ?></p>
                                <small><?= e($l['user'] ?? 'Sistem') ?> · <?= e($l['time'] ?? '') ?></small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </details>
    </section>
<?php endif; ?>

<?php layout_end(); ?>
