<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/smart_assignment.php';
require_once FS_ROOT . '/includes/v2_event_monitor_ui.php';
require_once FS_ROOT . '/integrations/google/google_service.php';

$user = require_login();
$taskId = trim((string) ($_GET['id'] ?? $_POST['task_id'] ?? ''));
$task = sa_task_by_id($taskId);

if (!$task || !sa_can_access_task($task, $user)) {
    http_response_code(404);
    layout_start('Tugas tidak ditemukan', 'tasks');
    page_heading('WORKSPACE / TUGAS', 'Tugas tidak ditemukan', 'Tugas tidak tersedia atau kamu tidak memiliki akses.', '<a class="btn secondary" href="tasks.php">Kembali ke tugas</a>');
    echo '<section class="panel"><div class="empty-state"><b>Akses tidak tersedia</b><p>Periksa kembali kelas dan kelompok yang terkait dengan tugas ini.</p></div></section>';
    layout_end();
    exit;
}

$error = '';
$canManageResource = sa_can_manage_task_resource($task, $user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (!$canManageResource) {
            http_response_code(403);
            throw new RuntimeException('Hanya dosen pengampu atau Project Manager kelompok yang dapat mengelola atau menghapus tugas.');
        }

        if ($action === 'delete_task') {
            $pdo = require_db();
            $pdo->beginTransaction();

            $delTelemetry = $pdo->prepare("DELETE FROM public.telemetry_logs WHERE task_id = CAST(:id AS uuid)");
            $delTelemetry->execute(['id' => $taskId]);

            $delStmt = $pdo->prepare("DELETE FROM public.tasks WHERE id = CAST(:id AS uuid)");
            $delStmt->execute(['id' => $taskId]);

            $pdo->commit();

            log_activity('Tugas dihapus', (string) $task['title'], 'warning');
            flash('Tugas <b>' . e($task['title']) . '</b> berhasil dihapus.');
            redirect('tasks.php');
        }

        if ($action === 'save_resource') {
            $resourceUrl = trim((string) ($_POST['resource_url'] ?? ''));
            if ($resourceUrl === '' || mb_strlen($resourceUrl) > 2000) {
                throw new InvalidArgumentException('Masukkan URL resource yang valid.');
            }

            if ($task['task_type'] === 'gdocs') {
                $fileId = fs_google_parse_document_id($resourceUrl);
                if (!$fileId) {
                    throw new InvalidArgumentException('URL harus berupa link Google Docs yang valid (contoh: https://docs.google.com/document/d/.../edit).');
                }
                
                $accessToken = fs_google_access_token((string) $user['id']);
                $file = fs_google_verify_document($accessToken, $fileId);
                $verifiedUrl = (string) ($file['webViewLink'] ?? $resourceUrl);
                $stmt = require_db()->prepare("UPDATE public.tasks SET resource_url = :resource_url, external_resource_id = :external_id, resource_title = :resource_title, sync_status = 'connected', sync_error = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
                $stmt->execute([
                    'resource_url' => $verifiedUrl,
                    'external_id' => $fileId,
                    'resource_title' => (string) ($file['name'] ?? 'Google Docs'),
                    'task_id' => $taskId,
                ]);
                flash('Google Docs berhasil diverifikasi dan dihubungkan ke tugas ini. Setiap anggota kelompok perlu menghubungkan akun Google masing-masing agar kontribusinya dapat dihitung.');
                redirect('task_detail.php?id=' . urlencode($taskId));
            }

            if ($task['task_type'] === 'github') {
                $repository = sa_parse_github_repo($resourceUrl);
                if (!$repository) {
                    throw new InvalidArgumentException('URL harus berupa repository GitHub yang valid (contoh: https://github.com/owner/repository).');
                }
                $pdo = require_db();
                require_once FS_ROOT . '/integrations/github/github_service.php';
                $ghSchemaReady = fs_github_app_schema_available($pdo) && fs_github_app_configured();
                $syncStatus = 'not_connected';
                if ($ghSchemaReady) {
                    $verifiedRepo = fs_github_verify_task_repository_access($pdo, $taskId, $repository);
                    $repository = $verifiedRepo['full_name'];
                    $syncStatus = 'connected';
                }
                $stmt = $pdo->prepare("UPDATE public.tasks SET resource_url = :resource_url, external_resource_id = :external_id, resource_title = :resource_title, sync_status = :sync_status, sync_error = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
                $stmt->execute([
                    'resource_url' => 'https://github.com/' . $repository,
                    'external_id' => $repository,
                    'resource_title' => $repository,
                    'sync_status' => $syncStatus,
                    'task_id' => $taskId,
                ]);
                flash($ghSchemaReady
                    ? 'Repository GitHub berhasil diverifikasi dan dihubungkan ke tugas ini.'
                    : 'Repository GitHub berhasil disimpan untuk tugas ini.');
                redirect('task_detail.php?id=' . urlencode($taskId));
            }

            throw new RuntimeException('Tugas manual tidak membutuhkan resource eksternal.');
        }

        if ($action === 'clear_resource') {
            $stmt = require_db()->prepare("UPDATE public.tasks SET resource_url = NULL, external_resource_id = NULL, resource_title = NULL, sync_status = CASE WHEN task_type = 'manual' THEN 'not_required' ELSE 'not_connected' END, sync_error = NULL, sync_state = '{}'::jsonb, last_synced_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
            $stmt->execute(['task_id' => $taskId]);
            flash('Resource tugas berhasil dilepas.');
            redirect('task_detail.php?id=' . urlencode($taskId));
        }

        throw new InvalidArgumentException('Aksi tidak dikenal.');
    } catch (Throwable $e) {
        error_log('FairShare task detail: ' . $e->getMessage());
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Operasi gagal diproses: ' . $e->getMessage();
    }
}

// Refresh data setelah update
$task = sa_task_by_id($taskId);
if (!$task || !sa_can_access_task($task, $user)) {
    http_response_code(404);
    exit('Tugas tidak ditemukan.');
}
$canManageResource = sa_can_manage_task_resource($task, $user);
$activities = sa_task_activities($taskId, 100);
$v2MonitorData = fs_v2_monitor_fetch_task_events_with_meta(require_db(), $task, $user, 1000);
$v2MonitorEvents = $v2MonitorData['events'];
$integration = fs_google_integration((string) $user['id']);
$taskWei = fs_calculate_task_wei($taskId);

// Ambil ringkasan aktivitas tugas resmi dari view v_task_activity_summary
$taskSummary = fs_get_task_activity_summary(null, $taskId);
if ($taskSummary) {
    $totalEvents = (int) ($taskSummary['total_events'] ?? 0);
    $gdocsEvents = (int) ($taskSummary['gdocs_events'] ?? 0);
    $githubEvents = (int) ($taskSummary['github_events'] ?? 0);
    $validEventsCount = (int) ($taskSummary['valid_events'] ?? 0);
    $pendingEventsCount = (int) ($taskSummary['pending_events'] ?? 0);
    $rejectedEventsCount = (int) ($taskSummary['rejected_events'] ?? 0);
    $sumRawDelta = (float) ($taskSummary['total_raw_delta'] ?? 0.0);
    $sumFilteredDelta = (float) ($taskSummary['total_filtered_delta'] ?? 0.0);
    $identifiedMembers = (int) ($taskSummary['identified_members'] ?? 0);
    $lastActivityAt = $taskSummary['last_activity_at'] ?? null;
    $dueAt = $taskSummary['due_at'] ?? ($task['due_at'] ?? null);
} else {
    $validEventsCount = 0;
    $pendingEventsCount = 0;
    $rejectedEventsCount = 0;
    $sumRawDelta = 0.0;
    $sumFilteredDelta = 0.0;
    $totalEvents = count($activities);
    $gdocsEvents = 0;
    $githubEvents = 0;
    $identifiedMembers = 0;
    $lastActivityAt = null;
    $dueAt = $task['due_at'] ?? null;

    foreach ($activities as $actItem) {
        $m = $actItem['metadata'] ?? [];
        $vStat = strtolower(trim((string) ($m['validation_status'] ?? '')));
        $rawVal = (float) ($actItem['raw_delta'] ?? 1.0);
        $filtVal = (float) ($actItem['filtered_delta'] ?? 0.0);
        $sumRawDelta += $rawVal;
        $sumFilteredDelta += $filtVal;

        if (($actItem['source'] ?? '') === 'gdocs') {
            $gdocsEvents++;
        } elseif (($actItem['source'] ?? '') === 'github') {
            $githubEvents++;
        }

        if ($vStat === 'valid' || $vStat === 'terverifikasi') {
            $validEventsCount++;
        } elseif ($vStat === 'pending' || $vStat === 'menunggu kalibrasi bobot') {
            $pendingEventsCount++;
        } else {
            $rejectedEventsCount++;
        }
    }
}

$formatUtcToLocal = static function (?string $value, string $format = 'd M Y H:i:s'): string {
    return fs_format_utc_to_jakarta($value, $format, 'Belum pernah');
};

$syncLabels = [
    'not_required' => 'Tidak membutuhkan sinkronisasi',
    'not_connected' => 'Resource belum terhubung / sinkronisasi belum aktif',
    'connected' => 'Resource terhubung',
    'synced' => 'Tersinkronisasi',
    'partial' => 'Sinkronisasi sebagian',
    'error' => 'Sinkronisasi gagal',
];

$taskType = (string) ($task['task_type'] ?? 'manual');
$taskStatus = (string) ($task['status'] ?? 'todo');
$taskStatusDb = db_task_status($taskStatus);

$taskIcon = static function (string $name, int $size = 18): string {
    $attrs = 'viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'clipboard-list' => '<svg ' . $attrs . '><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/></svg>',
        'activity' => '<svg ' . $attrs . '><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
        'users' => '<svg ' . $attrs . '><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'clock' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        'shield-check' => '<svg ' . $attrs . '><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
        'flask-conical' => '<svg ' . $attrs . '><path d="M10 2v7.527a2 2 0 0 1-.211.896L4.72 20.55a1 1 0 0 0 .9 1.45h12.76a1 1 0 0 0 .9-1.45l-5.069-10.127A2 2 0 0 1 14 9.527V2"/><path d="M8.5 2h7"/><path d="M7 16h10"/></svg>',
        'check-circle' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
        'x-circle' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
        'clock-3' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16.5 12"/></svg>',
        'github' => '<svg ' . $attrs . '><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.403 5.403 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/></svg>',
        'file-text' => '<svg ' . $attrs . '><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        'chart-no-axes-combined' => '<svg ' . $attrs . '><path d="M12 16v5"/><path d="M16 14v7"/><path d="M20 10v11"/><path d="m22 3-8.646 8.646a.5.5 0 0 1-.708 0L9.354 8.354a.5.5 0 0 0-.707 0L2 15"/><path d="M4 18v3"/><path d="M8 14v7"/></svg>',
        'info' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        'filter' => '<svg ' . $attrs . '><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>',
        'eye' => '<svg ' . $attrs . '><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>',
        'arrow-left' => '<svg ' . $attrs . '><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>',
        'trash-2' => '<svg ' . $attrs . '><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/></svg>',
        'refresh-cw' => '<svg ' . $attrs . '><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>',
        'external-link' => '<svg ' . $attrs . '><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>',
        'link' => '<svg ' . $attrs . '><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
        'pencil' => '<svg ' . $attrs . '><path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg>',
        'chevron-down' => '<svg ' . $attrs . '><path d="m6 9 6 6 6-6"/></svg>',
        'chevron-left' => '<svg ' . $attrs . '><path d="m15 18-6-6 6-6"/></svg>',
        'chevron-right' => '<svg ' . $attrs . '><path d="m9 18 6-6-6-6"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
};

layout_start('Detail Tugas: ' . $task['title'], 'tasks');

$headerActions = '<div class="task-header-actions">'
    . '<a class="btn secondary task-btn-icon" href="tasks.php">'
    . $taskIcon('arrow-left', 15) . '<span>Kembali ke Tugas</span></a>';

if ($canManageResource) {
    $headerActions .= '<form method="post" class="task-inline-form" onsubmit="return confirm(\'Apakah kamu yakin ingin menghapus tugas ini? Data telemetry terkait juga akan dibersihkan.\');">'
        . '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'
        . '<input type="hidden" name="task_id" value="' . e($taskId) . '">'
        . '<input type="hidden" name="action" value="delete_task">'
        . '<button class="btn danger task-btn-icon" type="submit">'
        . $taskIcon('trash-2', 15) . '<span>Hapus Tugas</span></button>'
        . '</form>';
}

$headerActions .= '</div>';

page_heading(
    'WORKSPACE / DETAIL TUGAS',
    (string) $task['title'],
    'Kelas ' . (string) $task['class_name'] . ' · Kelompok ' . (string) $task['group_name'],
    $headerActions
);

if ($error !== '') {
    echo '<div class="flash error">' . e($error) . '</div>';
}
?>

<div class="task-detail-container">
    <!-- PANEL 1: INFORMASI UTAMA TUGAS -->
    <section class="panel">
        <div class="task-header-tags">
            <?php if ($taskType === 'gdocs'): ?>
                <span class="task-type-badge gdocs"><?= $taskIcon('file-text', 14) ?> <span>Google Docs</span></span>
            <?php elseif ($taskType === 'github'): ?>
                <span class="task-type-badge github"><?= $taskIcon('github', 14) ?> <span>GitHub</span></span>
            <?php else: ?>
                <span class="task-type-badge manual"><?= $taskIcon('clipboard-list', 14) ?> <span>Tugas Manual</span></span>
            <?php endif; ?>

            <span class="task-status-badge <?= e($taskStatusDb) ?>">
                <span class="task-status-dot" aria-hidden="true"></span>
                <span><?= e(ui_task_status($taskStatus)) ?></span>
            </span>

            <span class="pill task-meta-pill">
                Target Minggu Ke-<?= (int) ($task['target_week'] ?? 1) ?>
            </span>

            <span class="pill task-meta-pill">
                Bobot <?= (int) ($task['weight'] ?? 1) ?>×
            </span>
        </div>

        <h2 class="task-detail-title"><?= e($task['title']) ?></h2>

        <?php if (!empty($task['description'])): ?>
            <div class="task-desc-box">
                <?= nl2br(e((string) $task['description'])) ?>
            </div>
        <?php else: ?>
            <p class="task-desc-empty">
                Tidak ada catatan atau instruksi khusus untuk tugas ini.
            </p>
        <?php endif; ?>

        <div class="task-meta-grid">
            <div class="task-meta-item">
                <div class="task-meta-label">Kelas Terdaftar</div>
                <div class="task-meta-val"><?= e($task['class_name']) ?></div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Kelompok Mahasiswa</div>
                <div class="task-meta-val"><?= e($task['group_name']) ?></div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Bobot Kesulitan</div>
                <div class="task-meta-val"><?= (int) $task['weight'] ?> / 5 (<?= match((int)$task['weight']){ 1=>'Sangat Ringan', 2=>'Ringan', 3=>'Sedang', 4=>'Berat', 5=>'Sangat Kompleks', default=>'Sedang' } ?>)</div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Target Minggu</div>
                <div class="task-meta-val">Minggu Ke-<?= (int) $task['target_week'] ?></div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Tenggat Waktu</div>
                <div class="task-meta-val"><?= !empty($dueAt) ? e($formatUtcToLocal((string)$dueAt, 'd M Y H:i')) . ' WIB' : 'Tidak ditentukan' ?></div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Anggota Teridentifikasi</div>
                <div class="task-meta-val"><?= (int) $identifiedMembers ?> mahasiswa</div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Aktivitas Terakhir</div>
                <div class="task-meta-val"><?= !empty($lastActivityAt) ? e($formatUtcToLocal((string)$lastActivityAt, 'd M Y H:i')) . ' WIB' : 'Belum ada aktivitas' ?></div>
            </div>

            <div class="task-meta-item">
                <div class="task-meta-label">Status Saat Ini</div>
                <div class="task-meta-val"><?= e(ui_task_status($taskStatus)) ?></div>
            </div>
        </div>
    </section>

    <!-- PANEL 2: RESOURCE PENGERJAAN & INTEGRASI (HANYA GDOCS & GITHUB) -->
    <?php if ($taskType === 'gdocs' || $taskType === 'github'): ?>
        <section class="panel">
            <div class="panel-heading">
                <div>
                    <div class="panel-title">Resource Pengerjaan &amp; Audit Aktivitas</div>
                    <div class="panel-sub">Satu resource dihubungkan khusus untuk tugas ini agar kontribusi anggota tercatat akurat dan tidak tercampur.</div>
                </div>
                <div>
                    <?php if (!empty($task['resource_url'])): ?>
                        <span class="status-pill success">Terhubung</span>
                    <?php else: ?>
                        <span class="status-pill warning">Belum Terhubung</span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($task['resource_url'])): ?>
                <div class="resource-highlight-box">
                    <div class="resource-highlight-left">
                        <div class="resource-icon-wrap">
                            <?= $taskType === 'gdocs' ? $taskIcon('file-text', 20) : $taskIcon('github', 20) ?>
                        </div>
                        <div class="resource-text-wrap">
                            <b><?= e($task['resource_title'] ?: ($taskType === 'gdocs' ? 'Dokumen Google Docs' : 'Repository GitHub')) ?></b>
                            <small title="<?= e($task['resource_url']) ?>"><?= e($task['resource_url']) ?></small>
                        </div>
                    </div>
                    <a class="btn secondary task-btn-icon" href="<?= e($task['resource_url']) ?>" target="_blank" rel="noopener noreferrer">
                        <span>Buka Resource</span>
                        <?= $taskIcon('external-link', 14) ?>
                    </a>
                </div>
            <?php endif; ?>

            <div class="sync-status-grid">
                <div class="sync-status-card">
                    <div class="task-meta-label">Status Sinkronisasi</div>
                    <div class="task-meta-val task-meta-val-sm">
                        <?= e($syncLabels[$task['sync_status']] ?? 'Belum terhubung') ?>
                    </div>
                </div>
                <div class="sync-status-card">
                    <div class="task-meta-label">Sinkronisasi Terakhir</div>
                    <div class="task-meta-val task-meta-val-sm">
                        <?= e(!empty($task['last_synced_at']) ? $formatUtcToLocal((string) $task['last_synced_at'], 'd M Y H:i') . ' WIB' : 'Belum pernah') ?>
                    </div>
                </div>
            </div>

            <?php if ($taskType === 'gdocs'): ?>
                <?php if (!$integration): ?>
                    <div class="flash">
                        Akun Google kamu belum terhubung. <a href="integrations.php" class="task-inline-link">Hubungkan akun Google di sini</a>. Setiap anggota kelompok harus menghubungkan akun Google masing-masing agar aktivitas pengerjaan dapat diatribusikan ke profilnya.
                    </div>
                <?php endif; ?>

                <?php if (!empty($task['external_resource_id'])): ?>
                    <div class="task-action-row">
                        <form method="post" action="integrations/google/sync.php" class="task-inline-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <button class="btn secondary task-btn-icon" type="submit">
                                <?= $taskIcon('refresh-cw', 15) ?>
                                <span>Sinkronkan Aktivitas Google Docs</span>
                            </button>
                        </form>

                        <?php if ($canManageResource): ?>
                            <form method="post" class="task-inline-form" onsubmit="return confirm('Apakah kamu yakin ingin melepas dokumen ini dari tugas?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <input type="hidden" name="action" value="clear_resource">
                                <button class="btn danger-outline task-btn-icon" type="submit">
                                    <?= $taskIcon('trash-2', 14) ?>
                                    <span>Lepas Dokumen</span>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($canManageResource): ?>
                    <details class="task-resource-details">
                        <summary class="task-resource-summary">
                            <span class="task-summary-left">
                                <?= empty($task['resource_url']) ? $taskIcon('link', 14) . ' <span>Hubungkan Dokumen Google Docs</span>' : $taskIcon('pencil', 14) . ' <span>Ganti URL Dokumen Google Docs</span>' ?>
                            </span>
                            <span class="task-summary-chevron"><?= $taskIcon('chevron-down', 15) ?></span>
                        </summary>
                        <form method="post" class="form-grid task-resource-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <input type="hidden" name="action" value="save_resource">

                            <div class="field-wide">
                                <label>URL Google Docs <span class="text-danger">*</span></label>
                                <input type="url" name="resource_url" maxlength="2000" required value="<?= e($task['resource_url'] ?? '') ?>" placeholder="https://docs.google.com/document/d/.../edit">
                                <small class="muted" style="display:block; margin-top:4px;">Pastikan dokumen Google Docs sudah dibagikan (share) dengan izin edit kepada anggota kelompok.</small>
                            </div>

                            <div class="field-actions">
                                <button class="btn primary" type="submit">Verifikasi &amp; Simpan Dokumen</button>
                            </div>
                        </form>
                    </details>
                <?php endif; ?>

                <div class="task-info-note">
                    <?= $taskIcon('info', 15) ?>
                    <span><b>Catatan Google Drive Activity API:</b> Aktivitas yang direkam meliputi pembuatan, pengeditan, komentar, dan pembaruan dokumen. Anggota kelompok harus menggunakan akun Google yang telah dihubungkan di FairShare.</span>
                </div>
            <?php else: ?>
                <!-- GitHub resource -->
                <?php
                $githubRepoMeta = null;
                $githubRepoMetaError = null;
                $backfillState = null;
                $backfillPreview = null;
                $hasBackfillCol = false;
                if (!empty($task['external_resource_id'])) {
                    try {
                        require_once FS_ROOT . '/integrations/github/github_service.php';
                        $ghPdo = require_db();
                        $hasBackfillCol = fs_github_backfill_state_available($ghPdo);
                        $bsSelect = $hasBackfillCol ? ", gss.backfill_state::text AS backfill_state" : "";
                        $ghStmt = $ghPdo->prepare("
                            SELECT gr.full_name, gr.status AS repo_status, gai.account_login, gai.status AS installation_status,
                                   gss.sync_status AS gh_sync_status, gss.last_successful_sync_at::text AS last_successful_sync_at, gss.error_code, gss.retry_after::text AS retry_after{$bsSelect}
                            FROM public.github_repositories gr
                            JOIN public.github_app_installations gai ON gai.id = gr.installation_id
                            LEFT JOIN public.github_sync_state gss ON gss.repository_id = gr.id
                            WHERE gr.task_id = CAST(:task_id AS UUID)
                            LIMIT 1
                        ");
                        $ghStmt->execute(['task_id' => $taskId]);
                        $githubRepoMeta = $ghStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        if ($githubRepoMeta && !empty($githubRepoMeta['backfill_state'])) {
                            $decodedBs = json_decode((string) $githubRepoMeta['backfill_state'], true);
                            if (is_array($decodedBs) && $decodedBs !== []) {
                                $backfillState = $decodedBs;
                            }
                        }
                    } catch (Throwable $e) {
                        $githubRepoMetaError = 'Status instalasi GitHub App belum dapat dibaca.';
                    }
                    if ($canManageResource && isset($_SESSION['github_backfill_preview'][$taskId]) && is_array($_SESSION['github_backfill_preview'][$taskId])) {
                        $backfillPreview = $_SESSION['github_backfill_preview'][$taskId];
                        unset($_SESSION['github_backfill_preview'][$taskId]);
                    }
                }
                ?>
                <?php if (!empty($task['sync_error'])): ?>
                    <div class="flash error" style="margin-bottom:12px;">
                        <b>Catatan Sinkronisasi GitHub:</b> <?= e((string) $task['sync_error']) ?>
                    </div>
                <?php elseif ($githubRepoMetaError !== null): ?>
                    <div class="flash warning" style="margin-bottom:12px;"><?= e($githubRepoMetaError) ?></div>
                <?php endif; ?>

                <?php if ($githubRepoMeta): ?>
                    <div class="flash" style="margin-bottom:12px;">
                        Repository terhubung ke instalasi GitHub App <b>@<?= e((string) $githubRepoMeta['account_login']) ?></b>
                        (Status repo: <b><?= e((string) $githubRepoMeta['repo_status']) ?></b>,
                        Instalasi: <b><?= e((string) $githubRepoMeta['installation_status']) ?></b>).
                    </div>
                <?php endif; ?>

                <?php if (!empty($task['external_resource_id'])): ?>
                    <div class="task-action-row">
                        <form method="post" action="integrations/github/sync.php" class="task-inline-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <button class="btn secondary task-btn-icon" type="submit">
                                <?= $taskIcon('refresh-cw', 15) ?>
                                <span>Sinkronkan Aktivitas GitHub</span>
                            </button>
                        </form>

                        <?php if ($canManageResource): ?>
                            <form method="post" class="task-inline-form" onsubmit="return confirm('Apakah kamu yakin ingin melepas repository ini dari tugas?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <input type="hidden" name="action" value="clear_resource">
                                <button class="btn danger-outline task-btn-icon" type="submit">
                                    <?= $taskIcon('trash-2', 14) ?>
                                    <span>Lepas Repository</span>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($canManageResource && !empty($task['external_resource_id']) && $githubRepoMeta && ($githubRepoMeta['repo_status'] ?? '') === 'active' && ($githubRepoMeta['installation_status'] ?? '') === 'active'): ?>
                    <?php if (!$hasBackfillCol): ?>
                        <div class="flash warning task-backfill-flash">
                            <b>Historical Repository Backfill belum aktif:</b> Migration <code>010_github_backfill_cursor.sql</code> belum diterapkan di database.
                        </div>
                    <?php else: ?>
                        <?php
                        $bsStatus = (string) ($backfillState['status'] ?? '');
                        $canResumeBackfill = in_array($bsStatus, ['has_more', 'rate_limited', 'error', 'cancelled'], true);
                        $canCancelBackfill = in_array($bsStatus, ['has_more', 'rate_limited', 'error', 'running'], true);
                        $defaultSince = !empty($backfillPreview['since_iso'])
                            ? substr((string) $backfillPreview['since_iso'], 0, 10)
                            : (!empty($backfillState['since_iso']) ? substr((string) $backfillState['since_iso'], 0, 10) : gmdate('Y-m-d', strtotime('-30 days')));
                        $defaultUntil = !empty($backfillPreview['until_iso'])
                            ? substr((string) $backfillPreview['until_iso'], 0, 10)
                            : (!empty($backfillState['until_iso']) ? substr((string) $backfillState['until_iso'], 0, 10) : '');
                        ?>
                        <div class="task-backfill-box">
                            <div class="task-backfill-head">
                                <div>
                                    <b>Historical Repository Backfill</b>
                                    <div class="task-backfill-sub">Impor histori commit lama (per batch 25 commit, aman terhadap duplikat webhook, WEI V1, &amp; Shadow V2).</div>
                                </div>
                                <?php if ($bsStatus !== ''): ?>
                                    <span class="status-pill <?= $bsStatus === 'completed' ? 'success' : ($bsStatus === 'rate_limited' || $bsStatus === 'error' ? 'danger' : 'warning') ?>">
                                        Status Backfill: <?= e($bsStatus) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <form method="post" action="integrations/github/backfill.php" class="task-backfill-form">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <div class="task-backfill-inputs">
                                    <div class="task-backfill-field">
                                        <label for="bf_since_date">Tanggal Mulai (UTC) <span class="text-danger">*</span></label>
                                        <input id="bf_since_date" type="date" name="since_date" required value="<?= e($defaultSince) ?>">
                                    </div>
                                    <div class="task-backfill-field">
                                        <label for="bf_until_date">Tanggal Akhir (Opsional, UTC)</label>
                                        <input id="bf_until_date" type="date" name="until_date" value="<?= e($defaultUntil) ?>">
                                    </div>
                                </div>
                                <div class="task-backfill-toolbar">
                                    <div class="task-backfill-toolbar-main">
                                        <button class="btn secondary task-btn-icon" type="submit" name="backfill_action" value="preview">
                                            <?= $taskIcon('eye', 14) ?>
                                            <span>Preview</span>
                                        </button>
                                        <button class="btn primary task-btn-icon" type="submit" name="backfill_action" value="start">
                                            <?= $taskIcon('refresh-cw', 14) ?>
                                            <span>Mulai Import</span>
                                        </button>
                                    </div>
                                </div>
                            </form>

                            <?php if ($canResumeBackfill || $canCancelBackfill): ?>
                                <div class="task-backfill-toolbar task-backfill-toolbar-secondary">
                                    <div class="task-backfill-toolbar-main">
                                        <?php if ($canResumeBackfill): ?>
                                            <form method="post" action="integrations/github/backfill.php" class="task-inline-form">
                                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                                <input type="hidden" name="backfill_action" value="resume">
                                                <button class="btn primary task-btn-icon" type="submit">
                                                    <?= $taskIcon('refresh-cw', 14) ?>
                                                    <span>Lanjutkan Import (Halaman <?= (int) ($backfillState['next_page'] ?? 1) ?>)</span>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($canCancelBackfill): ?>
                                        <form method="post" action="integrations/github/backfill.php" class="task-inline-form task-backfill-cancel-form">
                                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                            <input type="hidden" name="backfill_action" value="cancel">
                                            <button class="btn danger-outline task-btn-icon" type="submit">
                                                <?= $taskIcon('x-circle', 14) ?>
                                                <span>Batalkan</span>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($backfillState): ?>
                                <div class="task-backfill-status">
                                    <b>Ringkasan Status Proses:</b>
                                    Rentang <code><?= e((string) ($backfillState['since_iso'] ?? '')) ?></code> s/d <code><?= e((string) ($backfillState['until_iso'] ?? '')) ?></code> ·
                                    Halaman selesai: <b><?= (int) ($backfillState['pages_completed'] ?? 0) ?></b> ·
                                    Masuk: <b><?= (int) ($backfillState['inserted'] ?? 0) ?></b> ·
                                    Duplikat dilewati: <b><?= (int) ($backfillState['skipped_duplicates'] ?? 0) ?></b> ·
                                    Belum teridentifikasi: <b><?= (int) ($backfillState['unattributed'] ?? 0) ?></b> ·
                                    Enriched V2: <b><?= (int) ($backfillState['enriched_v2'] ?? 0) ?></b>
                                    <?php if (!empty($backfillState['retry_after_at'])): ?>
                                        <div class="task-rate-limit-note">
                                            <?= $taskIcon('clock-3', 13) ?>
                                            <span>Rate limit aktif hingga: <code><?= e((string) $backfillState['retry_after_at']) ?></code></span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($backfillState['error_code'])): ?>
                                        <div class="task-backfill-errcode">Kode status: <code><?= e((string) $backfillState['error_code']) ?></code></div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($backfillPreview): ?>
                                <div class="task-backfill-preview">
                                    <b>Preview Kontributor (Read-Only · Halaman <?= (int) $backfillPreview['page'] ?>):</b>
                                    <?php if (!empty($backfillPreview['has_more'])): ?>
                                        <span class="status-pill warning">Partial</span>
                                    <?php endif; ?>
                                    <?= (int) $backfillPreview['commits_in_page'] ?> commit diperiksa
                                    (<?= (int) $backfillPreview['new_commits_count'] ?> baru, <?= (int) $backfillPreview['already_imported_count'] ?> sudah ada<?= !empty($backfillPreview['has_more']) ? ', hasil partial — masih ada halaman berikutnya' : '' ?>).
                                    <ul class="task-backfill-preview-list">
                                        <?php foreach ($backfillPreview['verified_linked'] as $vl): ?>
                                            <li><span class="status-pill success">Terhubung</span> <b><?= e((string) $vl['name']) ?></b> (@<?= e((string) $vl['github_login']) ?> · ID <?= e((string) $vl['github_user_id']) ?>) — <?= (int) $vl['commits'] ?> commit</li>
                                        <?php endforeach; ?>
                                        <?php foreach ($backfillPreview['unlinked_github'] as $ug): ?>
                                            <li><span class="status-pill warning">Belum Terhubung</span> @<?= e((string) $ug['github_login']) ?> (ID <?= e((string) $ug['github_user_id']) ?>) — <?= (int) $ug['commits'] ?> commit · <small class="muted"><?= e((string) $ug['note']) ?></small></li>
                                        <?php endforeach; ?>
                                        <?php foreach ($backfillPreview['bots'] as $bt): ?>
                                            <li><span class="status-pill muted">Bot</span> @<?= e((string) $bt['github_login']) ?> — <?= (int) $bt['commits'] ?> commit (tidak diatribusikan)</li>
                                        <?php endforeach; ?>
                                        <?php if ((int) $backfillPreview['no_verified_author_count'] > 0): ?>
                                            <li><span class="status-pill muted">Tanpa Author Terverifikasi</span> <?= (int) $backfillPreview['no_verified_author_count'] ?> commit (akan masuk sebagai belum teridentifikasi)</li>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($canManageResource): ?>
                    <details class="task-resource-details">
                        <summary class="task-resource-summary">
                            <span class="task-summary-left">
                                <?= empty($task['resource_url']) ? $taskIcon('link', 14) . ' <span>Hubungkan Repository GitHub</span>' : $taskIcon('pencil', 14) . ' <span>Ganti Repository GitHub</span>' ?>
                            </span>
                            <span class="task-summary-chevron"><?= $taskIcon('chevron-down', 15) ?></span>
                        </summary>
                        <form method="post" class="form-grid task-resource-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <input type="hidden" name="action" value="save_resource">

                            <div class="field-wide">
                                <label>URL Repository GitHub <span class="text-danger">*</span></label>
                                <input type="url" name="resource_url" maxlength="2000" required value="<?= e($task['resource_url'] ?? '') ?>" placeholder="https://github.com/owner/repository">
                            </div>

                            <div class="field-actions">
                                <button class="btn primary" type="submit">Simpan Repository</button>
                            </div>
                        </form>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php
    $requestedAuditMode = strtolower(trim((string) ($_GET['audit_mode'] ?? '')));
    $hasV2Query = isset($_GET['v2_view']) || isset($_GET['v2_status']) || isset($_GET['v2_member']) || isset($_GET['v2_source']) || isset($_GET['v2_from']) || isset($_GET['v2_to']) || isset($_GET['v2_page']);
    $auditMode = in_array($requestedAuditMode, ['v1', 'v2'], true)
        ? $requestedAuditMode
        : ($hasV2Query ? 'v2' : 'v1');
    $v2Summary = fs_compute_v2_task_summary($v2MonitorEvents);

    $taskGroup = group_by_id((string) ($task['group_id'] ?? ''));
    $groupMembersRaw = is_array($taskGroup['members'] ?? null) ? $taskGroup['members'] : [];
    $memberPalette = [
        '#6355e8', // Violet
        '#10b981', // Emerald
        '#0ea5e9', // Sky Blue
        '#f59e0b', // Amber
        '#ec4899', // Pink
        '#8b5cf6', // Purple
        '#14b8a6', // Teal
        '#f97316', // Orange
    ];

    $memberDirectory = [];
    foreach ($groupMembersRaw as $mIdx => $gm) {
        $uid = strtolower(trim((string) ($gm['user_id'] ?? '')));
        if ($uid === '') {
            continue;
        }
        $mName = trim((string) ($gm['name'] ?? 'Anggota'));
        if ($mName === '') {
            $mName = 'Anggota';
        }
        $isPm = strtolower(trim((string) ($gm['role_in_group'] ?? ''))) === 'ketua';
        $memberDirectory[$uid] = [
            'user_id' => $uid,
            'name' => $mName,
            'is_pm' => $isPm,
            'role_badge' => $isPm ? 'PM' : 'Anggota',
            'initials' => mb_strtoupper(mb_substr($mName, 0, 2)),
            'color' => $memberPalette[$mIdx % count($memberPalette)],
        ];
    }

    $buildTaskVisualizationData = static function (string $mode) use ($v2MonitorEvents, $memberDirectory): array {
        $memberStats = [];
        foreach ($memberDirectory as $uid => $meta) {
            $memberStats[$uid] = array_merge($meta, [
                'valid_events' => 0,
                'total_points' => 0.0,
                'share_pct' => 0.0,
            ]);
        }

        $dailyMap = [];
        $totalPoints = 0.0;
        $totalValidEvents = 0;

        foreach ($v2MonitorEvents as $ev) {
            if ($mode === 'v1') {
                $status = strtolower(trim((string) ($ev['v1_status'] ?? '')));
                $points = (float) ($ev['v1_filtered_delta'] ?? 0.0);
                $isValid = in_array($status, ['valid', 'terverifikasi'], true) && $points > 0.0;
            } else {
                $status = strtolower(trim((string) ($ev['v2_status'] ?? '')));
                $points = (float) ($ev['v2_weight'] ?? 0.0);
                $isValid = ($status === 'valid') && $points > 0.0;
            }

            if (!$isValid || !empty($ev['is_unattributed'])) {
                continue;
            }

            $uid = strtolower(trim((string) ($ev['user_id'] ?? '')));
            if ($uid === '' || !isset($memberStats[$uid])) {
                continue;
            }

            $memberStats[$uid]['valid_events']++;
            $memberStats[$uid]['total_points'] += $points;
            $totalPoints += $points;
            $totalValidEvents++;

            $dateWib = trim((string) ($ev['activity_date_wib'] ?? ''));
            if ($dateWib === '' && !empty($ev['activity_timestamp'])) {
                $dateWib = fs_format_utc_to_jakarta((string) $ev['activity_timestamp'], 'Y-m-d', '');
            }
            if ($dateWib === '') {
                continue;
            }

            if (!isset($dailyMap[$dateWib])) {
                $dailyMap[$dateWib] = [
                    'date' => $dateWib,
                    'total_points' => 0.0,
                    'total_events' => 0,
                    'by_member' => [],
                ];
            }
            if (!isset($dailyMap[$dateWib]['by_member'][$uid])) {
                $dailyMap[$dateWib]['by_member'][$uid] = [
                    'points' => 0.0,
                    'events' => 0,
                ];
            }
            $dailyMap[$dateWib]['total_points'] += $points;
            $dailyMap[$dateWib]['total_events']++;
            $dailyMap[$dateWib]['by_member'][$uid]['points'] += $points;
            $dailyMap[$dateWib]['by_member'][$uid]['events']++;
        }

        foreach ($memberStats as &$ms) {
            $ms['share_pct'] = $totalPoints > 0.0
                ? round(($ms['total_points'] / $totalPoints) * 100.0, 1)
                : 0.0;
        }
        unset($ms);

        uasort($memberStats, static function (array $a, array $b): int {
            $cmpPts = $b['total_points'] <=> $a['total_points'];
            if ($cmpPts !== 0) {
                return $cmpPts;
            }
            $cmpPm = ($b['is_pm'] ? 1 : 0) <=> ($a['is_pm'] ? 1 : 0);
            if ($cmpPm !== 0) {
                return $cmpPm;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        ksort($dailyMap);
        $maxDailyPoints = 0.0;
        foreach ($dailyMap as $dayRow) {
            if ($dayRow['total_points'] > $maxDailyPoints) {
                $maxDailyPoints = (float) $dayRow['total_points'];
            }
        }

        return [
            'mode' => $mode,
            'members' => $memberStats,
            'daily' => array_values($dailyMap),
            'total_points' => $totalPoints,
            'total_valid_events' => $totalValidEvents,
            'max_daily_points' => $maxDailyPoints,
        ];
    };

    $renderContributionProgressCard = static function (array $vizData, int $taskWeight) use ($taskIcon): string {
        $mode = $vizData['mode'];
        $isV2 = $mode === 'v2';
        $members = $vizData['members'];
        $totalPoints = (float) $vizData['total_points'];
        $activeContributors = count(array_filter($members, static fn(array $m): bool => $m['total_points'] > 0.0));
        $totalMembers = count($members);
        $metricLabel = $isV2 ? 'Bobot V2' : 'Filtered Delta';

        ob_start();
        ?>
        <div class="fs-viz-card fs-contrib-card <?= $isV2 ? 'is-v2' : 'is-v1' ?>">
            <div class="fs-viz-header">
                <div class="fs-viz-title-wrap">
                    <div class="fs-viz-title">
                        <?= $taskIcon('chart-no-axes-combined', 18) ?>
                        <span>Progress Kontribusi Anggota (Tugas Ini)</span>
                    </div>
                    <p class="fs-viz-sub">
                        Proporsi kontribusi seluruh anggota kelompok pada tugas ini (<?= $isV2 ? 'Evaluasi Shadow V2' : 'Resmi WEI V1 · Bobot ' . $taskWeight . '×' ?>).
                    </p>
                </div>
                <span class="audit-dist-badge <?= $isV2 ? 'is-v2' : 'is-v1' ?>">
                    <?= $isV2 ? 'Shadow V2 · Eksperimental' : 'WEI V1 · Resmi' ?>
                </span>
            </div>

            <?php if ($activeContributors === 1 && $totalMembers > 1): ?>
                <div class="audit-dist-notice">
                    <?= $taskIcon('info', 15) ?>
                    <span>
                        Saat ini baru <b>1 anggota</b> yang memiliki kontribusi valid tercatat pada tugas ini dari <?= $totalMembers ?> anggota tim. Persentase 100% mencerminkan aktivitas yang sudah masuk, bukan pemerataan akhir tim.
                    </span>
                </div>
            <?php endif; ?>

            <div class="fs-stacked-dist-wrap">
                <div class="fs-stacked-dist-meta">
                    <span>Distribusi Proporsi Tim</span>
                    <span>Total <?= e($metricLabel) ?>: <b><?= number_format($totalPoints, 2) ?></b></span>
                </div>
                <div class="fs-stacked-bar" role="img" aria-label="Stacked distribution bar kontribusi anggota">
                    <?php if ($totalPoints <= 0.0): ?>
                        <div class="fs-stacked-empty">Belum ada kontribusi valid tercatat</div>
                    <?php else: ?>
                        <?php foreach ($members as $m): ?>
                            <?php if ($m['total_points'] <= 0.0) continue; ?>
                            <?php $segWidth = max(0.0, min(100.0, ($m['total_points'] / $totalPoints) * 100.0)); ?>
                            <div class="fs-stacked-seg"
                                 style="width: <?= number_format($segWidth, 4, '.', '') ?>%; background-color: <?= e($m['color']) ?>;"
                                 title="<?= e($m['name'] . ' (' . $m['role_badge'] . '): ' . number_format($m['share_pct'], 1) . '% · ' . number_format($m['total_points'], 2) . ' ' . $metricLabel) ?>">
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <?php if ($totalPoints > 0.0): ?>
                    <div class="fs-stacked-legend">
                        <?php foreach ($members as $m): ?>
                            <?php if ($m['total_points'] <= 0.0) continue; ?>
                            <span class="fs-stacked-legend-item">
                                <span class="fs-color-dot" style="background-color: <?= e($m['color']) ?>;"></span>
                                <span><?= e($m['name']) ?></span>
                                <b><?= number_format((float) $m['share_pct'], 1) ?>%</b>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (empty($members)): ?>
                <div class="empty-state">
                    <b>Belum Ada Anggota Kelompok</b>
                    <p>Daftar anggota kelompok belum tersedia untuk tugas ini.</p>
                </div>
            <?php else: ?>
                <div class="fs-member-progress-list">
                    <?php foreach ($members as $m): ?>
                        <?php $pct = max(0.0, min(100.0, (float) $m['share_pct'])); ?>
                        <div class="fs-member-progress-row">
                            <div class="fs-member-progress-top">
                                <div class="fs-member-identity">
                                    <span class="fs-member-avatar" style="background-color: <?= e($m['color']) ?>;"><?= e($m['initials']) ?></span>
                                    <span class="fs-member-name"><?= e($m['name']) ?></span>
                                    <span class="fs-role-badge <?= $m['is_pm'] ? 'is-pm' : 'is-member' ?>"><?= e($m['role_badge']) ?></span>
                                </div>
                                <span class="fs-member-pct"><?= number_format($pct, 1) ?>%</span>
                            </div>
                            <div class="fs-member-bar-track" role="progressbar" aria-valuenow="<?= number_format($pct, 1, '.', '') ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Kontribusi <?= e($m['name']) ?>">
                                <div class="fs-member-bar-fill" style="width: <?= number_format($pct, 2, '.', '') ?>%; background-color: <?= e($m['color']) ?>;"></div>
                            </div>
                            <div class="fs-member-progress-foot">
                                <span><?= (int) $m['valid_events'] ?> aktivitas valid</span>
                                <span><?= e($metricLabel) ?>: <b><?= number_format((float) $m['total_points'], 2) ?></b></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    };

    $renderDailyTrendChartCard = static function (array $vizData) use ($taskIcon): string {
        $mode = $vizData['mode'];
        $isV2 = $mode === 'v2';
        $members = $vizData['members'];
        $daily = $vizData['daily'];
        $maxDaily = (float) $vizData['max_daily_points'];
        $metricLabel = $isV2 ? 'Bobot V2' : 'Filtered Delta';

        $formatShortDate = static function (string $ymd): string {
            $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ymd);
            if (!$dt) {
                return $ymd;
            }
            $months = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
            return $dt->format('j') . ' ' . ($months[(int) $dt->format('n')] ?? $dt->format('M'));
        };

        $formatFullDate = static function (string $ymd): string {
            $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ymd);
            if (!$dt) {
                return $ymd;
            }
            $months = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
            return $dt->format('j') . ' ' . ($months[(int) $dt->format('n')] ?? $dt->format('M')) . ' ' . $dt->format('Y');
        };

        $niceMax = 1.0;
        if ($maxDaily > 0.0) {
            $magnitude = pow(10, floor(log10($maxDaily)));
            $normalized = $maxDaily / $magnitude;
            if ($normalized <= 1.2) {
                $niceMax = 1.2 * $magnitude;
            } elseif ($normalized <= 2.0) {
                $niceMax = 2.0 * $magnitude;
            } elseif ($normalized <= 5.0) {
                $niceMax = 5.0 * $magnitude;
            } else {
                $niceMax = 10.0 * $magnitude;
            }
            if ($niceMax < $maxDaily) {
                $niceMax = $maxDaily * 1.15;
            }
        }

        ob_start();
        ?>
        <div class="fs-viz-card fs-trend-card <?= $isV2 ? 'is-v2' : 'is-v1' ?>" data-trend-chart>
            <div class="fs-viz-header">
                <div class="fs-viz-title-wrap">
                    <div class="fs-viz-title">
                        <?= $taskIcon('activity', 18) ?>
                        <span>Tren Aktivitas Harian per Anggota</span>
                    </div>
                    <p class="fs-viz-sub">
                        Agregasi harian <?= e($metricLabel) ?> dan jumlah aktivitas valid berdasarkan tanggal WIB (Asia/Jakarta).
                    </p>
                </div>
                <span class="audit-dist-badge <?= $isV2 ? 'is-v2' : 'is-v1' ?>">
                    <?= count($daily) ?> hari aktif
                </span>
            </div>

            <?php if (empty($daily)): ?>
                <div class="empty-state">
                    <b>Belum Ada Aktivitas Valid Harian</b>
                    <p>Grafik tren harian akan muncul otomatis setelah terdapat aktivitas valid pada mode <?= $isV2 ? 'Shadow V2' : 'WEI V1' ?>.</p>
                </div>
            <?php else: ?>
                <?php
                $dayCount = count($daily);
                $padLeft = 46;
                $padRight = 16;
                $padTop = 16;
                $padBottom = 34;
                $colSlot = max(44, min(76, (int) floor(640 / max(1, $dayCount))));
                $chartInnerW = max(240, $dayCount * $colSlot);
                $svgW = $padLeft + $chartInnerW + $padRight;
                $svgH = 224;
                $plotH = $svgH - $padTop - $padBottom;
                $barW = min(34, max(18, (int) floor($colSlot * 0.56)));
                $minScrollW = max(280, $dayCount * 46 + $padLeft + $padRight);
                ?>
                <div class="fs-trend-chart-wrap">
                    <div class="fs-trend-chart-scroll">
                        <svg class="fs-trend-svg"
                             viewBox="0 0 <?= $svgW ?> <?= $svgH ?>"
                             style="min-width: <?= $minScrollW ?>px;"
                             role="img"
                             aria-label="Stacked column chart tren aktivitas harian per anggota">
                            <?php for ($g = 0; $g <= 4; $g++): ?>
                                <?php
                                $ratio = $g / 4;
                                $yPos = $padTop + $plotH - ($ratio * $plotH);
                                $yVal = $niceMax * $ratio;
                                $yLabel = $yVal >= 10 ? number_format($yVal, 0) : number_format($yVal, 1);
                                ?>
                                <line class="fs-trend-grid <?= $g === 0 ? 'is-baseline' : '' ?>"
                                      x1="<?= $padLeft ?>" y1="<?= number_format($yPos, 2, '.', '') ?>"
                                      x2="<?= $svgW - $padRight ?>" y2="<?= number_format($yPos, 2, '.', '') ?>" />
                                <text class="fs-trend-axis-label is-y"
                                      x="<?= $padLeft - 8 ?>"
                                      y="<?= number_format($yPos + 4, 2, '.', '') ?>"
                                      text-anchor="end"><?= e($yLabel) ?></text>
                            <?php endfor; ?>

                            <?php foreach ($daily as $dIdx => $day): ?>
                                <?php
                                $slotX = $padLeft + ($dIdx * $colSlot);
                                $xCenter = $slotX + ($colSlot / 2);
                                $barX = $xCenter - ($barW / 2);
                                $currentBottomY = $padTop + $plotH;
                                $breakdown = [];

                                foreach ($members as $uid => $m) {
                                    $mb = $day['by_member'][$uid] ?? null;
                                    if (!$mb || (float) $mb['points'] <= 0.0) {
                                        continue;
                                    }
                                    $pts = (float) $mb['points'];
                                    $evCnt = (int) $mb['events'];
                                    $segH = ($pts / $niceMax) * $plotH;
                                    if ($segH > 0.0 && $segH < 2.0) {
                                        $segH = 2.0;
                                    }
                                    $segY = max($padTop, $currentBottomY - $segH);
                                    $actualH = max(0.0, $currentBottomY - $segY);
                                    $currentBottomY = $segY;

                                    $breakdown[] = [
                                        'name' => $m['name'],
                                        'role' => $m['role_badge'],
                                        'color' => $m['color'],
                                        'points' => number_format($pts, 2),
                                        'events' => $evCnt,
                                    ];
                                    ?>
                                    <rect class="fs-trend-seg"
                                          x="<?= number_format($barX, 2, '.', '') ?>"
                                          y="<?= number_format($segY, 2, '.', '') ?>"
                                          width="<?= $barW ?>"
                                          height="<?= number_format($actualH, 2, '.', '') ?>"
                                          rx="2"
                                          fill="<?= e($m['color']) ?>" />
                                    <?php
                                }
                                $fullDateLabel = $formatFullDate((string) $day['date']) . ' (WIB)';
                                $shortDateLabel = $formatShortDate((string) $day['date']);
                                ?>
                                <text class="fs-trend-axis-label is-x"
                                      x="<?= number_format($xCenter, 2, '.', '') ?>"
                                      y="<?= $svgH - 12 ?>"
                                      text-anchor="middle"><?= e($shortDateLabel) ?></text>
                                <rect class="fs-trend-hit"
                                      x="<?= number_format($slotX, 2, '.', '') ?>"
                                      y="<?= $padTop ?>"
                                      width="<?= $colSlot ?>"
                                      height="<?= $plotH ?>"
                                      rx="4"
                                      tabindex="0"
                                      role="button"
                                      aria-label="<?= e($fullDateLabel . ': ' . number_format((float) $day['total_points'], 2) . ' ' . $metricLabel . ', ' . (int) $day['total_events'] . ' aktivitas valid') ?>"
                                      data-trend-col
                                      data-date-label="<?= e($fullDateLabel) ?>"
                                      data-total-points="<?= number_format((float) $day['total_points'], 2) ?>"
                                      data-total-events="<?= (int) $day['total_events'] ?>"
                                      data-metric-label="<?= e($metricLabel) ?>"
                                      data-breakdown="<?= e((string) json_encode($breakdown, JSON_UNESCAPED_UNICODE)) ?>" />
                            <?php endforeach; ?>
                        </svg>
                    </div>
                    <div class="fs-trend-tooltip" data-trend-tooltip hidden></div>
                </div>

                <div class="fs-trend-hint">
                    Arahkan kursor atau klik/ketuk batang tanggal untuk melihat rincian poin dan aktivitas per anggota.
                </div>

                <?php if (!empty($members)): ?>
                    <div class="fs-trend-legend">
                        <?php foreach ($members as $m): ?>
                            <span class="fs-trend-legend-item">
                                <span class="fs-color-dot" style="background-color: <?= e($m['color']) ?>;"></span>
                                <span><?= e($m['name']) ?></span>
                                <?php if ($m['is_pm']): ?>
                                    <span class="fs-role-badge is-pm">PM</span>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    };

    $v1VizData = $buildTaskVisualizationData('v1');
    $v2VizData = $buildTaskVisualizationData('v2');
    ?>

    <!-- PANEL 3: AUDIT MODE SWITCHER (WEI V1 vs SHADOW V2) -->
    <section id="audit-mode-switcher" class="panel audit-mode-panel">
        <div class="audit-mode-header">
            <div>
                <div class="panel-title">Audit Aktivitas &amp; Kontribusi Tugas</div>
                <div class="panel-sub">Pilih mode evaluasi untuk memeriksa ringkasan metrik, distribusi kontribusi, dan riwayat aktivitas.</div>
            </div>
            <div class="audit-mode-tabs" role="tablist" aria-label="Pilih mode audit">
                <a class="audit-mode-tab <?= $auditMode === 'v1' ? 'active' : '' ?>"
                   role="tab"
                   aria-selected="<?= $auditMode === 'v1' ? 'true' : 'false' ?>"
                   href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v1#audit-mode-switcher') ?>">
                    <span class="audit-tab-head"><?= $taskIcon('shield-check', 16) ?> <strong>WEI V1 — Perhitungan Resmi</strong></span>
                    <span>Dasar nilai kontribusi resmi tim</span>
                </a>
                <a class="audit-mode-tab <?= $auditMode === 'v2' ? 'active is-v2' : '' ?>"
                   role="tab"
                   aria-selected="<?= $auditMode === 'v2' ? 'true' : 'false' ?>"
                   href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v2#audit-mode-switcher') ?>">
                    <span class="audit-tab-head"><?= $taskIcon('flask-conical', 16) ?> <strong>Shadow V2 — Evaluasi Eksperimental</strong></span>
                    <span>Evaluasi sesi &amp; bobot eksperimental</span>
                </a>
            </div>
        </div>

        <div id="audit-v1-panel" class="audit-mode-pane" <?= $auditMode !== 'v1' ? 'hidden' : '' ?>>
            <div class="audit-mode-banner is-v1">
                <span class="audit-banner-icon"><?= $taskIcon('shield-check', 17) ?></span>
                <div>
                    <strong>Mode Aktif: WEI V1 — Perhitungan Resmi.</strong>
                    Seluruh angka ringkasan, grafik distribusi, dan status validasi pada tampilan ini menggunakan data resmi WEI V1.
                </div>
            </div>

            <!-- STATISTIK RINGKAS TUGAS (WEI V1) -->
            <div class="audit-kpi-grid">
                <article class="audit-kpi-card" title="Jumlah seluruh event telemetri yang tercatat pada tugas ini (Google Docs &amp; GitHub).">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Total Aktivitas (V1)</span>
                        <span class="audit-kpi-icon is-purple"><?= $taskIcon('activity', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-purple"><?= (int) $totalEvents ?></div>
                    <div class="audit-kpi-desc">Docs: <?= (int) $gdocsEvents ?> · GitHub: <?= (int) $githubEvents ?></div>
                </article>
                <article class="audit-kpi-card" title="Total nilai kontribusi bersih setelah lolos validasi struktural WEI V1.">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Total Filtered Delta (V1)</span>
                        <span class="audit-kpi-icon is-mint"><?= $taskIcon('chart-no-axes-combined', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-mint"><?= number_format($sumFilteredDelta, 2) ?></div>
                    <div class="audit-kpi-desc">Bobot kontribusi sah WEI V1</div>
                </article>
                <article class="audit-kpi-card" title="Total nilai mentah sebelum penyaringan validasi V1.">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Total Raw Delta</span>
                        <span class="audit-kpi-icon is-blue"><?= $taskIcon('clock', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-blue"><?= number_format($sumRawDelta, 2) ?></div>
                    <div class="audit-kpi-desc">Aktivitas mentah tercatat</div>
                </article>
                <article class="audit-kpi-card" title="Event yang lolos pemeriksaan validasi V1.">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Evaluasi Valid (V1)</span>
                        <span class="audit-kpi-icon is-mint"><?= $taskIcon('check-circle', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-mint"><?= $validEventsCount ?></div>
                    <div class="audit-kpi-desc">Dihitung ke skor WEI resmi</div>
                </article>
                <article class="audit-kpi-card" title="Event yang masih menunggu kalibrasi atau verifikasi V1.">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Pending (V1)</span>
                        <span class="audit-kpi-icon is-amber"><?= $taskIcon('clock-3', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-amber"><?= $pendingEventsCount ?></div>
                    <div class="audit-kpi-desc">Menunggu proses validasi</div>
                </article>
                <article class="audit-kpi-card" title="Event yang ditolak atau tidak memenuhi kriteria validasi V1.">
                    <div class="audit-kpi-top">
                        <span class="audit-kpi-title">Evaluasi Ditolak (V1)</span>
                        <span class="audit-kpi-icon is-red"><?= $taskIcon('x-circle', 16) ?></span>
                    </div>
                    <div class="audit-kpi-value is-red"><?= $rejectedEventsCount ?></div>
                    <div class="audit-kpi-desc">Tidak dihitung ke WEI V1</div>
                </article>
            </div>

            <!-- PROGRESS KONTRIBUSI & TREN HARIAN (WEI V1) -->
            <?= $renderContributionProgressCard($v1VizData, (int) ($task['weight'] ?? 1)) ?>
            <?= $renderDailyTrendChartCard($v1VizData) ?>

            <!-- TABEL KONTRIBUSI ANGGOTA (WEI V1) -->
            <div class="v1-activity-section">
                <div class="v1-activity-head">
                    <div>
                        <h3 class="v1-activity-title">Riwayat Aktivitas &amp; Validasi (WEI V1)</h3>
                        <p class="v1-activity-sub">Raw Delta adalah nilai aktivitas mentah sebelum validasi; Filtered Delta (V1) adalah nilai sah yang dihitung ke skor WEI resmi.</p>
                    </div>
                </div>

                <?php if (!$activities): ?>
                    <div class="empty-state">
                        <b>Belum Ada Aktivitas Tercatat (WEI V1)</b>
                        <p>Hubungkan resource dokumen, pastikan anggota kelompok beraktivitas menggunakan akun terhubung, lalu jalankan sinkronisasi.</p>
                    </div>
                <?php else: ?>
                    <?php
                    $v1Members = [];
                    $v1Sources = [];
                    foreach ($activities as $actItem) {
                        $uName = trim((string) ($actItem['user_name'] ?? ''));
                        if ($uName !== '') {
                            $v1Members[$uName] = $uName;
                        }
                        $srcVal = strtolower(trim((string) ($actItem['source'] ?? '')));
                        if ($srcVal !== '') {
                            $v1Sources[$srcVal] = strtoupper($srcVal);
                        }
                    }
                    asort($v1Members);
                    ?>
                    <div class="v1-filter-bar" data-v1-filter-bar>
                        <div class="v1-filter-field">
                            <label for="v1FilterMember"><?= $taskIcon('users', 13) ?> Anggota</label>
                            <select id="v1FilterMember" data-v1-filter="member">
                                <option value="all">Semua Anggota</option>
                                <?php foreach ($v1Members as $mName): ?>
                                    <option value="<?= e(mb_strtolower($mName)) ?>"><?= e($mName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="v1-filter-field">
                            <label for="v1FilterSource"><?= $taskIcon('filter', 13) ?> Sumber</label>
                            <select id="v1FilterSource" data-v1-filter="source">
                                <option value="all">Semua Sumber</option>
                                <?php foreach ($v1Sources as $sKey => $sLabel): ?>
                                    <option value="<?= e($sKey) ?>"><?= e($sLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="v1-filter-field">
                            <label for="v1FilterStatus"><?= $taskIcon('shield-check', 13) ?> Status V1</label>
                            <select id="v1FilterStatus" data-v1-filter="status">
                                <option value="all">Semua Status</option>
                                <option value="good">Valid</option>
                                <option value="waiting">Pending</option>
                                <option value="danger">Ditolak</option>
                            </select>
                        </div>
                        <div class="v1-filter-meta">
                            <span data-v1-filter-count><?= count($activities) ?> aktivitas ditampilkan</span>
                            <button type="button" class="btn secondary small" data-v1-filter-reset>Reset Filter</button>
                        </div>
                    </div>

                    <?php
                    $resolveActivityDisplay = static function (array $act): array {
                        $meta = is_array($act['metadata'] ?? null) ? $act['metadata'] : [];
                        $source = strtolower(trim((string) ($act['source'] ?? '')));
                        $rawEventType = trim((string) ($meta['event_type'] ?? $meta['action'] ?? ''));
                        $rawCommitMsg = trim((string) ($meta['commit_message'] ?? $meta['message'] ?? $meta['description'] ?? $meta['title'] ?? $meta['summary'] ?? ''));
                        $explicitCommitTitle = trim((string) ($meta['commit_title'] ?? ''));
                        $rawSha = trim((string) ($meta['commit_sha'] ?? $meta['sha'] ?? ''));
                        if ($rawSha === '' && $source === 'github') {
                            $extId = trim((string) ($act['external_id'] ?? ''));
                            if (str_starts_with($extId, 'github:commit:')) {
                                $rawSha = substr($extId, strlen('github:commit:'));
                            }
                        }
                        $shortSha = trim((string) ($meta['commit_short_sha'] ?? ''));
                        if ($shortSha === '' && $rawSha !== '') {
                            $shortSha = substr($rawSha, 0, 7);
                        }

                        if ($source === 'github') {
                            $title = $explicitCommitTitle;
                            if ($title === '' && $rawCommitMsg !== '') {
                                $firstLine = strtok($rawCommitMsg, "\r\n");
                                $title = $firstLine !== false ? trim((string) $firstLine) : '';
                            }
                            if ($title === '') {
                                $title = 'Commit GitHub';
                            }
                            return [
                                'title' => $title,
                                'subline' => '',
                                'full_detail' => $rawCommitMsg !== '' ? $rawCommitMsg : $title,
                                'short_sha' => $shortSha,
                                'full_sha' => $rawSha,
                            ];
                        }

                        $description = trim((string) ($meta['description'] ?? $meta['document_title'] ?? ''));
                        if ($rawEventType === '' || in_array(strtolower($rawEventType), ['aktivitas', 'activity'], true)) {
                            $title = $source === 'gdocs' ? 'Edit Google Docs' : 'Aktivitas Tugas';
                        } else {
                            $title = ucwords(str_replace(['_', '-'], ' ', $rawEventType));
                        }
                        return [
                            'title' => $title,
                            'subline' => $description,
                            'full_detail' => $description,
                            'short_sha' => '',
                            'full_sha' => '',
                        ];
                    };
                    ?>
                    <div class="table-wrap v1-desktop-table-wrap">
                        <table class="data-table v1-contrib-table">
                            <thead>
                                <tr>
                                    <th style="width:17%;">Anggota</th>
                                    <th style="width:9%;">Sumber</th>
                                    <th style="width:27%;">Aktivitas</th>
                                    <th style="width:15%;">Waktu (WIB)</th>
                                    <th class="is-num" style="width:9%;">Raw</th>
                                    <th class="is-num" style="width:10%;">Filtered V1</th>
                                    <th style="width:13%;">Status V1</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activities as $actIdx => $act): ?>
                                    <?php
                                    $meta = $act['metadata'];
                                    $v1Source = strtolower((string) ($act['source'] ?? ''));
                                    $actDisplay = $resolveActivityDisplay($act);
                                    $eventTitle = $actDisplay['title'];
                                    $subline = $actDisplay['subline'];
                                    $fullDetail = $actDisplay['full_detail'];
                                    $shortSha = $actDisplay['short_sha'];
                                    $fullSha = $actDisplay['full_sha'];
                                    $valStatus = strtolower(trim((string) ($meta['validation_status'] ?? '')));
                                    $valReason = $meta['validation_reason'] ?? null;
                                    $reasonDescription = trim((string) ($meta['reason_description'] ?? ''));
                                    $isValid = in_array($valStatus, ['valid', 'terverifikasi'], true) && (float) $act['filtered_delta'] > 0;
                                    $auditReasonText = '';
                                    if ($isValid) {
                                        $auditReasonText = $reasonDescription !== ''
                                            ? $reasonDescription
                                            : (trim((string) $valReason) !== ''
                                                ? trim((string) $valReason)
                                                : 'Aktivitas lolos pemeriksaan struktural FairShare.');
                                    } elseif ($reasonDescription !== '') {
                                        $auditReasonText = $reasonDescription;
                                    } elseif (!empty($valReason)) {
                                        $auditReasonText = fs_validation_reason_text((string) $valReason);
                                    } else {
                                        $auditReasonText = 'Aktivitas tidak memenuhi kriteria validasi V1.';
                                    }

                                    $badgeClass = 'waiting';
                                    $statusLabel = 'Pending';
                                    if ($isValid) {
                                        $badgeClass = 'good';
                                        $statusLabel = 'Valid';
                                    } elseif (in_array($valStatus, ['rejected', 'duplicate'], true)) {
                                        $badgeClass = 'danger';
                                        $statusLabel = 'Ditolak';
                                    } elseif ($valStatus !== '') {
                                        $statusLabel = ucfirst($valStatus);
                                    }

                                    $v1MemberName = (string) ($act['user_name'] ?? 'Belum teridentifikasi');
                                    $v1Source = strtolower((string) ($act['source'] ?? ''));
                                    $v1DetailId = 'v1-act-detail-' . $actIdx;
                                    ?>
                                    <tr class="v1-row-main"
                                        data-v1-row
                                        data-member="<?= e(mb_strtolower($v1MemberName)) ?>"
                                        data-source="<?= e($v1Source) ?>"
                                        data-status="<?= e($badgeClass) ?>"
                                        data-detail-id="<?= e($v1DetailId) ?>">
                                        <td>
                                            <div class="v1-member-name"><?= e($v1MemberName) ?></div>
                                        </td>
                                        <td>
                                            <span class="v1-source-badge is-<?= e($v1Source) ?>">
                                                <?= $v1Source === 'github' ? $taskIcon('github', 12) : ($v1Source === 'gdocs' ? $taskIcon('file-text', 12) : $taskIcon('activity', 12)) ?>
                                                <span><?= e(strtoupper($v1Source)) ?></span>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="v1-act-head">
                                                <span class="v1-act-title" title="<?= e($eventTitle) ?>"><?= e($eventTitle) ?></span>
                                                <?php if ($shortSha !== ''): ?>
                                                    <code class="v1-commit-sha" title="<?= e($fullSha !== '' ? $fullSha : $shortSha) ?>"><?= e($shortSha) ?></code>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($subline !== ''): ?>
                                                <div class="v1-act-desc" title="<?= e($subline) ?>"><?= e($subline) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="v1-cell-time"><?= e($formatUtcToLocal((string) $act['activity_timestamp'], 'd M Y H:i')) ?></td>
                                        <td class="is-num v1-num"><?= number_format((float) ($act['raw_delta'] ?? 1.0), 2) ?></td>
                                        <td class="is-num v1-num"><b><?= number_format((float) ($act['filtered_delta'] ?? 0.0), 2) ?></b></td>
                                        <td>
                                            <div class="v1-status-cell">
                                                <span class="status-badge <?= $badgeClass ?>" title="<?= e($auditReasonText) ?>">
                                                    <?= e($statusLabel) ?>
                                                </span>
                                                <button type="button"
                                                        class="v1-detail-btn"
                                                        onclick="fsToggleV1Detail('<?= e($v1DetailId) ?>', this)"
                                                        aria-expanded="false"
                                                        title="Lihat detail validasi">
                                                    <?= $taskIcon('eye', 14) ?>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr id="<?= e($v1DetailId) ?>" class="v1-detail-row" data-v1-detail-for="<?= e($v1DetailId) ?>" hidden>
                                        <td colspan="7">
                                            <div class="v1-detail-box">
                                                <div>
                                                    <div class="v1-detail-label">Keterangan Validasi V1</div>
                                                    <div class="v1-detail-text <?= $isValid ? 'is-valid' : 'is-invalid' ?>">
                                                        <?= $isValid ? $taskIcon('check-circle', 14) : $taskIcon('x-circle', 14) ?>
                                                        <span><?= e($auditReasonText) ?></span>
                                                    </div>
                                                </div>
                                                <div>
                                                    <div class="v1-detail-label">Indikator Perhitungan</div>
                                                    <div class="v1-detail-meta">
                                                        <?= $isValid ? 'Dihitung ke skor WEI resmi' : 'Diabaikan dari skor WEI resmi' ?> · Waktu lengkap: <?= e($formatUtcToLocal((string) $act['activity_timestamp'], 'd M Y H:i:s')) ?> WIB
                                                    </div>
                                                </div>
                                                <?php if ($fullDetail !== '' || $fullSha !== ''): ?>
                                                    <div class="v1-detail-full-desc">
                                                        <div class="v1-detail-label"><?= $v1Source === 'github' ? 'Detail Commit GitHub' : 'Deskripsi Aktivitas' ?></div>
                                                        <?php if ($fullDetail !== ''): ?>
                                                            <div><?= nl2br(e($fullDetail)) ?></div>
                                                        <?php endif; ?>
                                                        <?php if ($fullSha !== ''): ?>
                                                            <div class="v1-detail-sha-row">SHA: <code class="v1-commit-sha"><?= e($fullSha) ?></code></div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Mobile & Tablet Card List (<= 768px) -->
                    <div class="v1-mobile-list">
                        <?php foreach ($activities as $actIdx => $act): ?>
                            <?php
                            $meta = $act['metadata'];
                            $v1Source = strtolower((string) ($act['source'] ?? ''));
                            $actDisplay = $resolveActivityDisplay($act);
                            $eventTitle = $actDisplay['title'];
                            $subline = $actDisplay['subline'];
                            $fullDetail = $actDisplay['full_detail'];
                            $shortSha = $actDisplay['short_sha'];
                            $fullSha = $actDisplay['full_sha'];
                            $valStatus = strtolower(trim((string) ($meta['validation_status'] ?? '')));
                            $valReason = $meta['validation_reason'] ?? null;
                            $reasonDescription = trim((string) ($meta['reason_description'] ?? ''));
                            $isValid = in_array($valStatus, ['valid', 'terverifikasi'], true) && (float) $act['filtered_delta'] > 0;
                            $auditReasonText = $isValid
                                ? ($reasonDescription !== '' ? $reasonDescription : (trim((string) $valReason) !== '' ? trim((string) $valReason) : 'Aktivitas lolos pemeriksaan struktural FairShare.'))
                                : ($reasonDescription !== '' ? $reasonDescription : (!empty($valReason) ? fs_validation_reason_text((string) $valReason) : 'Aktivitas tidak memenuhi kriteria validasi V1.'));
                            $badgeClass = $isValid ? 'good' : (in_array($valStatus, ['rejected', 'duplicate'], true) ? 'danger' : 'waiting');
                            $statusLabel = $isValid ? 'Valid' : (in_array($valStatus, ['rejected', 'duplicate'], true) ? 'Ditolak' : ($valStatus !== '' ? ucfirst($valStatus) : 'Pending'));
                            $v1MemberName = (string) ($act['user_name'] ?? 'Belum teridentifikasi');
                            $v1Source = strtolower((string) ($act['source'] ?? ''));
                            $v1MobDetailId = 'v1-mob-detail-' . $actIdx;
                            ?>
                            <article class="v1-mobile-card"
                                     data-v1-card
                                     data-member="<?= e(mb_strtolower($v1MemberName)) ?>"
                                     data-source="<?= e($v1Source) ?>"
                                     data-status="<?= e($badgeClass) ?>">
                                <div class="v1-mobile-head">
                                    <b><?= e($v1MemberName) ?></b>
                                    <div class="v1-mobile-badges">
                                        <span class="v1-source-badge is-<?= e($v1Source) ?>"><?= e(strtoupper($v1Source)) ?></span>
                                        <span class="status-badge <?= $badgeClass ?>"><?= e($statusLabel) ?></span>
                                    </div>
                                </div>
                                <div class="v1-mobile-activity">
                                    <div class="v1-act-head">
                                        <b><?= e($eventTitle) ?></b>
                                        <?php if ($shortSha !== ''): ?>
                                            <code class="v1-commit-sha" title="<?= e($fullSha !== '' ? $fullSha : $shortSha) ?>"><?= e($shortSha) ?></code>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($subline !== ''): ?>
                                        <p><?= e($subline) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div class="v1-mobile-metrics">
                                    <div><span>Waktu</span><b><?= e($formatUtcToLocal((string) $act['activity_timestamp'], 'd M Y H:i')) ?> WIB</b></div>
                                    <div><span>Raw / Filtered V1</span><b><?= number_format((float) ($act['raw_delta'] ?? 1.0), 2) ?> / <?= number_format((float) ($act['filtered_delta'] ?? 0.0), 2) ?></b></div>
                                </div>
                                <button type="button" class="v1-mobile-toggle" onclick="fsToggleV1Detail('<?= e($v1MobDetailId) ?>', this)" aria-expanded="false">
                                    <?= $taskIcon('eye', 14) ?>
                                    <span>Detail Validasi</span>
                                    <?= $taskIcon('chevron-down', 14) ?>
                                </button>
                                <div id="<?= e($v1MobDetailId) ?>" class="v1-mobile-detail" hidden>
                                    <div class="v1-detail-text <?= $isValid ? 'is-valid' : 'is-invalid' ?>">
                                        <?= $isValid ? $taskIcon('check-circle', 14) : $taskIcon('x-circle', 14) ?>
                                        <span><?= e($auditReasonText) ?></span>
                                    </div>
                                    <div class="v1-detail-meta" style="margin-top:6px;">
                                        <?= $isValid ? 'Dihitung ke skor WEI resmi' : 'Diabaikan dari skor WEI resmi' ?>
                                    </div>
                                    <?php if ($fullDetail !== '' && $fullDetail !== $eventTitle): ?>
                                        <div class="v1-detail-full-desc" style="margin-top:6px;">
                                            <div class="v1-detail-label"><?= $v1Source === 'github' ? 'Pesan Commit Lengkap' : 'Deskripsi' ?></div>
                                            <div><?= nl2br(e($fullDetail)) ?></div>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($fullSha !== ''): ?>
                                        <div class="v1-detail-sha-row">SHA: <code class="v1-commit-sha"><?= e($fullSha) ?></code></div>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <div class="v1-pagination" data-v1-pagination>
                        <div class="v1-pagination-left">
                            <span class="v1-pagination-info" data-v1-page-info>
                                Menampilkan 1–<?= min(10, count($activities)) ?> dari <?= count($activities) ?> aktivitas
                            </span>
                            <label class="v1-page-size-label">
                                <span>Tampilkan</span>
                                <select data-v1-page-size aria-label="Jumlah aktivitas per halaman">
                                    <option value="10" selected>10</option>
                                    <option value="25">25</option>
                                    <option value="all">Semua</option>
                                </select>
                            </label>
                        </div>
                        <div class="v1-pagination-controls">
                            <button type="button" class="btn secondary small v1-page-btn" data-v1-page-prev disabled>
                                <?= $taskIcon('chevron-left', 14) ?>
                                <span>Sebelumnya</span>
                            </button>
                            <span class="v1-page-indicator" data-v1-page-indicator>Hal 1 / <?= max(1, (int) ceil(count($activities) / 10)) ?></span>
                            <button type="button" class="btn secondary small v1-page-btn" data-v1-page-next <?= count($activities) <= 10 ? 'disabled' : '' ?>>
                                <span>Berikutnya</span>
                                <?= $taskIcon('chevron-right', 14) ?>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div id="audit-v2-panel" class="audit-mode-pane" <?= $auditMode !== 'v2' ? 'hidden' : '' ?>>
            <div class="audit-mode-banner is-v2">
                <span class="audit-banner-icon"><?= $taskIcon('info', 17) ?></span>
                <div>
                    <strong>Mode Aktif: Shadow V2 — Evaluasi Eksperimental.</strong>
                    Shadow V2 merupakan evaluasi eksperimental dan tidak memengaruhi nilai WEI resmi.
                </div>
            </div>

            <!-- PROGRESS KONTRIBUSI & TREN HARIAN (SHADOW V2) -->
            <?= $renderContributionProgressCard($v2VizData, (int) ($task['weight'] ?? 1)) ?>
            <?= $renderDailyTrendChartCard($v2VizData) ?>

            <!-- PANEL 3B: V2 EVENT ACTIVITY MONITOR (SHADOW MODE) -->
            <?= fs_render_v2_event_monitor_panel($v2MonitorEvents, $_GET, $taskId, ['is_truncated' => $v2MonitorData['is_truncated'], 'limit' => $v2MonitorData['limit']]) ?>
        </div>
    </section>

    <?php if ($canManageResource): ?>
        <!-- PANEL 4: ZONA BAHAYA (HAPUS TUGAS) -->
        <section class="danger-zone-panel">
            <div class="danger-zone-content">
                <div>
                    <b class="danger-zone-title">Hapus Tugas Ini</b>
                    <span class="danger-zone-desc">
                        Tindakan ini akan menghapus tugas ini secara permanen dari WBS kelompok. Data telemetry terkait juga akan dibersihkan.
                    </span>
                </div>
                <form method="post" onsubmit="return confirm('Apakah kamu yakin ingin menghapus tugas ini secara permanen? Data telemetry terkait juga akan dibersihkan.');">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                    <input type="hidden" name="action" value="delete_task">
                    <button class="btn danger task-btn-icon" type="submit">
                        <?= $taskIcon('trash-2', 15) ?>
                        <span>Hapus Tugas Secara Permanen</span>
                    </button>
                </form>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php layout_end(); ?>
