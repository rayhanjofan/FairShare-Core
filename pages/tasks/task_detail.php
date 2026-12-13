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

layout_start('Detail Tugas: ' . $task['title'], 'tasks');

$headerActions = '<div style="display:flex; align-items:center; gap:8px;">'
    . '<a class="btn secondary" href="tasks.php">← Kembali ke Tugas</a>';

if ($canManageResource) {
    $headerActions .= '<form method="post" style="display:inline;" onsubmit="return confirm(\'Apakah kamu yakin ingin menghapus tugas ini? Data telemetry terkait juga akan dibersihkan.\');">'
        . '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'
        . '<input type="hidden" name="task_id" value="' . e($taskId) . '">'
        . '<input type="hidden" name="action" value="delete_task">'
        . '<button class="btn danger" type="submit" style="display:inline-flex; align-items:center; gap:5px;">'
        . '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>'
        . 'Hapus Tugas</button>'
        . '</form>';
}

$headerActions .= '</div>';

page_heading(
    'SMART ASSIGNMENT / DETAIL TUGAS',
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
                <span class="task-type-badge gdocs">📄 Google Docs</span>
            <?php elseif ($taskType === 'github'): ?>
                <span class="task-type-badge github">🐙 GitHub</span>
            <?php else: ?>
                <span class="task-type-badge manual">📝 Tugas Manual</span>
            <?php endif; ?>

            <span class="task-status-badge <?= e($taskStatusDb) ?>">
                ● <?= e(ui_task_status($taskStatus)) ?>
            </span>

            <span class="pill" style="background:#f1f5f9; color:#475569; font-size:11px; padding:5px 10px;">
                Target Minggu Ke-<?= (int) ($task['target_week'] ?? 1) ?>
            </span>

            <span class="pill" style="background:#f1f5f9; color:#475569; font-size:11px; padding:5px 10px;">
                Bobot <?= (int) ($task['weight'] ?? 1) ?>×
            </span>
        </div>

        <h1 class="task-detail-title"><?= e($task['title']) ?></h1>

        <?php if (!empty($task['description'])): ?>
            <div class="task-desc-box">
                <?= nl2br(e((string) $task['description'])) ?>
            </div>
        <?php else: ?>
            <p style="font-size:12px; color:#94a3b8; font-style:italic; margin-bottom:18px;">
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
                    <div class="panel-title">Resource Pengerjaan & Audit Aktivitas</div>
                    <div class="panel-sub">Satu resource disimpan khusus untuk tugas ini agar kontribusi anggota dapat dilacak dan tidak tercampur.</div>
                </div>
                <div>
                    <?php if (!empty($task['resource_url'])): ?>
                        <span class="pill green-pill" style="font-size:10px; padding:5px 10px;">● Terhubung</span>
                    <?php else: ?>
                        <span class="pill" style="background:#fff3e0; color:#c2410c; font-size:10px; padding:5px 10px;">○ Belum Terhubung</span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($task['resource_url'])): ?>
                <div class="resource-highlight-box">
                    <div class="resource-highlight-left">
                        <div class="resource-icon-wrap">
                            <?= $taskType === 'gdocs' ? '📄' : '🐙' ?>
                        </div>
                        <div class="resource-text-wrap">
                            <b><?= e($task['resource_title'] ?: ($taskType === 'gdocs' ? 'Dokumen Google Docs' : 'Repository GitHub')) ?></b>
                            <small title="<?= e($task['resource_url']) ?>"><?= e($task['resource_url']) ?></small>
                        </div>
                    </div>
                    <a class="btn secondary" href="<?= e($task['resource_url']) ?>" target="_blank" rel="noopener noreferrer">
                        Buka Resource ↗
                    </a>
                </div>
            <?php endif; ?>

            <div class="sync-status-grid">
                <div class="sync-status-card">
                    <div class="task-meta-label">Status Sinkronisasi</div>
                    <div class="task-meta-val" style="font-size:12px;">
                        <?= e($syncLabels[$task['sync_status']] ?? 'Belum terhubung') ?>
                    </div>
                </div>
                <div class="sync-status-card">
                    <div class="task-meta-label">Sinkronisasi Terakhir</div>
                    <div class="task-meta-val" style="font-size:12px;">
                        <?= e(!empty($task['last_synced_at']) ? $formatUtcToLocal((string) $task['last_synced_at'], 'd M Y H:i') . ' WIB' : 'Belum pernah') ?>
                    </div>
                </div>
            </div>

            <?php if ($taskType === 'gdocs'): ?>
                <?php if (!$integration): ?>
                    <div class="flash">
                        Akun Google kamu belum terhubung. <a href="integrations.php" style="font-weight:700; text-decoration:underline;">Hubungkan akun Google di sini</a>. Setiap anggota kelompok harus menghubungkan akun Google masing-masing agar aktivitas pengerjaan dapat diatribusikan ke profilnya.
                    </div>
                <?php endif; ?>

                <?php if (!empty($task['external_resource_id'])): ?>
                    <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px;">
                        <form method="post" action="integrations/google/sync.php">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <button class="btn secondary" type="submit" style="display:inline-flex; align-items:center; gap:6px;">
                                <span>↻</span> Sinkronkan Aktivitas Google Docs Sekarang
                            </button>
                        </form>

                        <?php if ($canManageResource): ?>
                            <form method="post" onsubmit="return confirm('Apakah kamu yakin ingin melepas dokumen ini dari tugas?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <input type="hidden" name="action" value="clear_resource">
                                <button class="btn danger" type="submit">Lepas Dokumen</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($canManageResource): ?>
                    <details style="margin-top:12px; background:#fafafc; border:1px solid #ededf6; border-radius:10px; padding:12px 16px;">
                        <summary style="font-size:11px; font-weight:700; color:#475569; cursor:pointer;">
                            <?= empty($task['resource_url']) ? '＋ Hubungkan Dokumen Google Docs' : '✎ Ganti URL Dokumen Google Docs' ?>
                        </summary>
                        <form method="post" class="form-grid" style="margin-top:12px;">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <input type="hidden" name="action" value="save_resource">

                            <div class="field-wide">
                                <label>URL Google Docs <span class="text-danger">*</span></label>
                                <input type="url" name="resource_url" maxlength="2000" required value="<?= e($task['resource_url'] ?? '') ?>" placeholder="https://docs.google.com/document/d/.../edit">
                                <small class="muted" style="display:block; margin-top:4px;">Pastikan dokumen Google Docs sudah dibagikan (share) dengan izin edit kepada anggota kelompok.</small>
                            </div>

                            <div class="field-actions">
                                <button class="btn primary" type="submit">Verifikasi & Simpan Dokumen →</button>
                            </div>
                        </form>
                    </details>
                <?php endif; ?>

                <p class="muted" style="font-size:11px; margin-top:14px; line-height:1.5;">
                    💡 <b>Catatan Google Drive Activity API:</b> API ini merekam aktivitas seperti pembuatan, pengeditan, komentar, dan pembaruan dokumen. Untuk pencatatan yang akurat, anggota kelompok harus mengedit dokumen menggunakan akun Google yang telah dihubungkan di FairShare.
                </p>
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
                    <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px; flex-wrap:wrap;">
                        <form method="post" action="integrations/github/sync.php">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <button class="btn secondary" type="submit" style="display:inline-flex; align-items:center; gap:6px;">
                                <span>↻</span> Sinkronkan Aktivitas GitHub Sekarang
                            </button>
                        </form>

                        <?php if ($canManageResource): ?>
                            <form method="post" onsubmit="return confirm('Apakah kamu yakin ingin melepas repository ini dari tugas?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <input type="hidden" name="action" value="clear_resource">
                                <button class="btn danger" type="submit">Lepas Repository</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($canManageResource && !empty($task['external_resource_id']) && $githubRepoMeta && ($githubRepoMeta['repo_status'] ?? '') === 'active' && ($githubRepoMeta['installation_status'] ?? '') === 'active'): ?>
                    <?php if (!$hasBackfillCol): ?>
                        <div class="flash warning" style="margin-top:16px;">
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
                        <div style="margin-top:16px; padding:16px; border:1px solid #e2e8f0; border-radius:10px; background:#f8fafc;">
                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                                <div>
                                    <b style="font-size:13px;">Historical Repository Backfill</b>
                                    <div class="muted" style="font-size:11px;">Impor histori commit lama (per batch 25 commit, aman terhadap duplikat webhook, WEI V1, &amp; Shadow V2).</div>
                                </div>
                                <?php if ($bsStatus !== ''): ?>
                                    <span class="status-pill <?= $bsStatus === 'completed' ? 'success' : ($bsStatus === 'rate_limited' || $bsStatus === 'error' ? 'danger' : 'warning') ?>">
                                        Status Backfill: <?= e($bsStatus) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <form method="post" action="integrations/github/backfill.php" class="form-grid" style="margin-bottom:12px;">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                <div>
                                    <label>Tanggal Mulai (UTC) <span class="text-danger">*</span></label>
                                    <input type="date" name="since_date" required value="<?= e($defaultSince) ?>">
                                </div>
                                <div>
                                    <label>Tanggal Akhir (Opsional, UTC)</label>
                                    <input type="date" name="until_date" value="<?= e($defaultUntil) ?>">
                                </div>
                                <div class="field-actions" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                    <button class="btn secondary" type="submit" name="backfill_action" value="preview">Preview</button>
                                    <button class="btn primary" type="submit" name="backfill_action" value="start">Mulai Import</button>
                                </div>
                            </form>

                            <?php if ($canResumeBackfill || $canCancelBackfill): ?>
                                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                                    <?php if ($canResumeBackfill): ?>
                                        <form method="post" action="integrations/github/backfill.php">
                                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                            <input type="hidden" name="backfill_action" value="resume">
                                            <button class="btn primary" type="submit">Lanjutkan Import (Halaman <?= (int) ($backfillState['next_page'] ?? 1) ?>)</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canCancelBackfill): ?>
                                        <form method="post" action="integrations/github/backfill.php">
                                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                                            <input type="hidden" name="backfill_action" value="cancel">
                                            <button class="btn danger" type="submit">Batalkan</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($backfillState): ?>
                                <div style="font-size:12px; padding:10px 12px; background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; margin-bottom:10px;">
                                    <b>Ringkasan Status Proses:</b>
                                    Rentang <code><?= e((string) ($backfillState['since_iso'] ?? '')) ?></code> s/d <code><?= e((string) ($backfillState['until_iso'] ?? '')) ?></code> ·
                                    Halaman selesai: <b><?= (int) ($backfillState['pages_completed'] ?? 0) ?></b> ·
                                    Masuk: <b><?= (int) ($backfillState['inserted'] ?? 0) ?></b> ·
                                    Duplikat dilewati: <b><?= (int) ($backfillState['skipped_duplicates'] ?? 0) ?></b> ·
                                    Unattributed: <b><?= (int) ($backfillState['unattributed'] ?? 0) ?></b> ·
                                    Enriched V2: <b><?= (int) ($backfillState['enriched_v2'] ?? 0) ?></b>
                                    <?php if (!empty($backfillState['retry_after_at'])): ?>
                                        <br><span style="color:#b91c1c;">Rate limit aktif hingga: <code><?= e((string) $backfillState['retry_after_at']) ?></code></span>
                                    <?php endif; ?>
                                    <?php if (!empty($backfillState['error_code'])): ?>
                                        <br><span class="muted">Kode status: <code><?= e((string) $backfillState['error_code']) ?></code></span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($backfillPreview): ?>
                                <div style="font-size:12px; padding:12px; background:#ffffff; border:1px solid #cbd5e1; border-radius:8px;">
                                    <b>Preview Kontributor (Read-Only · Halaman <?= (int) $backfillPreview['page'] ?>):</b>
                                    <?php if (!empty($backfillPreview['has_more'])): ?>
                                        <span class="status-pill warning">Partial</span>
                                    <?php endif; ?>
                                    <?= (int) $backfillPreview['commits_in_page'] ?> commit diperiksa
                                    (<?= (int) $backfillPreview['new_commits_count'] ?> baru, <?= (int) $backfillPreview['already_imported_count'] ?> sudah ada<?= !empty($backfillPreview['has_more']) ? ', hasil partial — masih ada halaman berikutnya' : '' ?>).
                                    <ul style="margin:8px 0 0 18px; padding:0; line-height:1.6;">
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
                                            <li><span class="status-pill muted">Tanpa Author Terverifikasi</span> <?= (int) $backfillPreview['no_verified_author_count'] ?> commit (akan masuk sebagai unattributed)</li>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($canManageResource): ?>
                    <details style="margin-top:12px; background:#fafafc; border:1px solid #ededf6; border-radius:10px; padding:12px 16px;">
                        <summary style="font-size:11px; font-weight:700; color:#475569; cursor:pointer;">
                            <?= empty($task['resource_url']) ? '＋ Hubungkan Repository GitHub' : '✎ Ganti Repository GitHub' ?>
                        </summary>
                        <form method="post" class="form-grid" style="margin-top:12px;">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                            <input type="hidden" name="action" value="save_resource">

                            <div class="field-wide">
                                <label>URL Repository GitHub <span class="text-danger">*</span></label>
                                <input type="url" name="resource_url" maxlength="2000" required value="<?= e($task['resource_url'] ?? '') ?>" placeholder="https://github.com/owner/repository">
                            </div>

                            <div class="field-actions">
                                <button class="btn primary" type="submit">Simpan Repository →</button>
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
    ?>

    <!-- PANEL 3: AUDIT MODE SWITCHER (WEI V1 vs SHADOW V2) -->
    <section id="audit-mode-switcher" class="panel audit-mode-panel">
        <div class="audit-mode-header">
            <div>
                <div class="panel-title">Audit Aktivitas &amp; Kontribusi Tugas</div>
                <div class="panel-sub">Pilih mode evaluasi untuk memeriksa ringkasan metrik, grafik distribusi, dan log aktivitas sesuai dataset masing-masing.</div>
            </div>
            <div class="audit-mode-tabs" role="tablist" aria-label="Pilih mode audit">
                <a class="audit-mode-tab <?= $auditMode === 'v1' ? 'active' : '' ?>"
                   role="tab"
                   aria-selected="<?= $auditMode === 'v1' ? 'true' : 'false' ?>"
                   href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v1#audit-mode-switcher') ?>">
                    <strong>WEI V1 — Perhitungan Resmi</strong>
                    <span>Dasar nilai kontribusi resmi tim</span>
                </a>
                <a class="audit-mode-tab <?= $auditMode === 'v2' ? 'active is-v2' : '' ?>"
                   role="tab"
                   aria-selected="<?= $auditMode === 'v2' ? 'true' : 'false' ?>"
                   href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v2#audit-mode-switcher') ?>">
                    <strong>Shadow V2 — Evaluasi Eksperimental</strong>
                    <span>Evaluasi sesi &amp; bobot eksperimental</span>
                </a>
            </div>
        </div>

        <div id="audit-v1-panel" class="audit-mode-pane" <?= $auditMode !== 'v1' ? 'hidden' : '' ?>>
            <div class="audit-mode-banner is-v1">
                <span>✓</span>
                <div>
                    <strong>Mode Aktif: WEI V1 — Perhitungan Resmi.</strong>
                    Seluruh angka ringkasan, grafik distribusi, dan status validasi pada tampilan ini menggunakan data resmi WEI V1.
                </div>
            </div>

            <!-- STATISTIK RINGKAS TUGAS (WEI V1) -->
            <div class="audit-kpi-grid">
                <article class="audit-kpi-card" title="Jumlah seluruh event telemetri yang tercatat pada tugas ini (Google Docs & GitHub).">
                    <div class="audit-kpi-title">Total Aktivitas (V1)</div>
                    <div class="audit-kpi-value is-purple"><?= (int) $totalEvents ?></div>
                    <div class="audit-kpi-desc">Docs: <?= (int) $gdocsEvents ?> · GitHub: <?= (int) $githubEvents ?></div>
                </article>
                <article class="audit-kpi-card" title="Total nilai kontribusi bersih setelah lolos validasi struktural WEI V1.">
                    <div class="audit-kpi-title">Total Filtered Delta (V1)</div>
                    <div class="audit-kpi-value is-mint"><?= number_format($sumFilteredDelta, 2) ?></div>
                    <div class="audit-kpi-desc">Bobot kontribusi sah WEI V1</div>
                </article>
                <article class="audit-kpi-card" title="Total nilai mentah sebelum penyaringan validasi V1.">
                    <div class="audit-kpi-title">Total Raw Delta</div>
                    <div class="audit-kpi-value is-blue"><?= number_format($sumRawDelta, 2) ?></div>
                    <div class="audit-kpi-desc">Aktivitas mentah tercatat</div>
                </article>
                <article class="audit-kpi-card" title="Event yang lolos pemeriksaan validasi V1.">
                    <div class="audit-kpi-title">Event Valid (V1)</div>
                    <div class="audit-kpi-value is-mint">✓ <?= $validEventsCount ?></div>
                    <div class="audit-kpi-desc">Dihitung ke skor WEI resmi</div>
                </article>
                <article class="audit-kpi-card" title="Event yang masih menunggu kalibrasi atau verifikasi V1.">
                    <div class="audit-kpi-title">Event Pending (V1)</div>
                    <div class="audit-kpi-value is-amber">⏳ <?= $pendingEventsCount ?></div>
                    <div class="audit-kpi-desc">Menunggu proses validasi</div>
                </article>
                <article class="audit-kpi-card" title="Event yang ditolak atau tidak memenuhi kriteria validasi V1.">
                    <div class="audit-kpi-title">Event Ditolak (V1)</div>
                    <div class="audit-kpi-value is-red">✕ <?= $rejectedEventsCount ?></div>
                    <div class="audit-kpi-desc">Tidak dihitung ke WEI V1</div>
                </article>
            </div>

            <!-- DISTRIBUSI KONTRIBUSI WEI V1 -->
            <?php if (!empty($taskWei['members'])): ?>
                <div class="audit-dist-box">
                    <b class="audit-dist-title">
                        📊 Distribusi Kontribusi Relatif Tugas Ini (WEI V1 · Bobot <?= (int) $taskWei['weight'] ?>×)
                    </b>
                    <div class="audit-dist-grid">
                        <?php foreach ($taskWei['members'] as $m): ?>
                            <div class="audit-dist-card">
                                <div class="audit-dist-head">
                                    <b><?= e($m['name']) ?></b>
                                    <span class="audit-dist-pct"><?= number_format((float) $m['wei_percent'], 1) ?>%</span>
                                </div>
                                <div class="mini-progress">
                                    <span style="width:<?= min(100, (float) $m['wei_percent']) ?>%;"></span>
                                </div>
                                <div class="audit-dist-foot">
                                    <span>Filtered Delta V1: <b><?= number_format((float) $m['filtered_delta'], 2) ?></b></span>
                                    <span>Valid V1: <b><?= (int) ($m['valid_events'] ?? 0) ?></b> event</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$activities): ?>
                <div class="empty-state">
                    <b>Belum Ada Aktivitas Tercatat (WEI V1)</b>
                    <p>Hubungkan resource dokumen, pastikan anggota kelompok beraktivitas menggunakan akun terhubung, lalu jalankan sinkronisasi.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Anggota Mahasiswa</th>
                                <th>Sumber</th>
                                <th>Aktivitas</th>
                                <th>Waktu Pengerjaan</th>
                                <th>Raw Delta</th>
                                <th>Filtered Delta (V1)</th>
                                <th>Status Validasi V1</th>
                                <th>Indikator</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activities as $act): ?>
                                <?php
                                $meta = $act['metadata'];
                                $eventTitle = (string) ($meta['event_type'] ?? $meta['action'] ?? 'Aktivitas');
                                $description = (string) ($meta['description'] ?? $meta['commit_message'] ?? $meta['document_title'] ?? '');
                                $valStatus = strtolower(trim((string) ($meta['validation_status'] ?? '')));
                                $valReason = $meta['validation_reason'] ?? null;
                                $reasonDescription = trim((string) ($meta['reason_description'] ?? ''));
                                $isValid = in_array($valStatus, ['valid', 'terverifikasi'], true) && (float) $act['filtered_delta'] > 0;
                                $auditReasonText = '';
                                $auditReasonColor = '#ef4444';
                                if ($isValid) {
                                    $auditReasonText = $reasonDescription !== ''
                                        ? $reasonDescription
                                        : (trim((string) $valReason) !== ''
                                            ? trim((string) $valReason)
                                            : 'Aktivitas lolos pemeriksaan struktural FairShare.');
                                    $auditReasonColor = '#10b981';
                                } elseif ($reasonDescription !== '') {
                                    $auditReasonText = $reasonDescription;
                                } elseif (!empty($valReason)) {
                                    $auditReasonText = fs_validation_reason_text((string) $valReason);
                                }

                                $badgeClass = 'waiting';
                                if ($isValid) {
                                    $badgeClass = 'good';
                                } elseif (in_array($valStatus, ['rejected', 'duplicate'], true)) {
                                    $badgeClass = 'danger';
                                }
                                ?>
                                <tr>
                                    <td><b><?= e($act['user_name'] ?? 'Belum teridentifikasi') ?></b></td>
                                    <td>
                                        <span class="pill blue-pill" style="font-size:10px;">
                                            <?= e(strtoupper((string) $act['source'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <b><?= e($eventTitle) ?></b>
                                        <?php if ($description !== ''): ?>
                                            <div class="muted" style="font-size:11px; margin-top:2px;"><?= e($description) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($formatUtcToLocal((string) $act['activity_timestamp'], 'd M Y H:i:s')) ?></td>
                                    <td><?= number_format((float) ($act['raw_delta'] ?? 1.0), 2) ?></td>
                                    <td><b><?= number_format((float) ($act['filtered_delta'] ?? 0.0), 2) ?></b></td>
                                    <td>
                                        <span class="status-badge <?= $badgeClass ?>" style="font-size:10px;">
                                            <?= e($valStatus !== '' ? ucfirst($valStatus) : 'Tercatat') ?>
                                        </span>
                                        <?php if ($auditReasonText !== ''): ?>
                                            <div style="font-size:10.5px; color:<?= e($auditReasonColor) ?>; margin-top:3px;">
                                                <?= e($auditReasonText) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isValid): ?>
                                            <span style="color:#10b981; font-weight:800; font-size:12px;" title="Lolos validasi FairShare (Dihitung)">✓ Lolos</span>
                                        <?php else: ?>
                                            <span class="muted" style="font-weight:700; font-size:11px;" title="Tidak lolos validasi (Tidak dihitung)">✕ Diabaikan</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div id="audit-v2-panel" class="audit-mode-pane" <?= $auditMode !== 'v2' ? 'hidden' : '' ?>>
            <div class="audit-mode-banner is-v2">
                <span>ℹ️</span>
                <div>
                    <strong>Mode Aktif: Shadow V2 — Evaluasi Eksperimental.</strong>
                    Shadow V2 adalah evaluasi eksperimental dan tidak memengaruhi nilai WEI resmi.
                </div>
            </div>

            <!-- DISTRIBUSI BOBOT EVALUASI V2 (DIHITUNG DARI DATASET V2 SAJA) -->
            <div class="audit-dist-box is-v2">
                <b class="audit-dist-title">
                    📊 Distribusi Bobot Evaluasi V2 per Kontributor (Total Bobot V2: <?= number_format((float) $v2Summary['total_weight'], 2) ?>)
                </b>
                <?php if (empty($v2Summary['members'])): ?>
                    <p class="muted" style="font-size:12px; margin:4px 0 0;">Belum ada event berstatus <b>Valid</b> pada evaluasi Shadow V2 untuk tugas ini.</p>
                <?php else: ?>
                    <div class="audit-dist-grid">
                        <?php foreach ($v2Summary['members'] as $m): ?>
                            <div class="audit-dist-card">
                                <div class="audit-dist-head">
                                    <b><?= e($m['name']) ?></b>
                                    <span class="audit-dist-pct is-mint"><?= number_format((float) $m['share_pct'], 1) ?>%</span>
                                </div>
                                <div class="mini-progress green-progress">
                                    <span style="width:<?= min(100, (float) $m['share_pct']) ?>%;"></span>
                                </div>
                                <div class="audit-dist-foot">
                                    <span>Bobot Evaluasi V2: <b><?= number_format((float) $m['total_weight'], 2) ?></b></span>
                                    <span>Valid V2: <b><?= (int) $m['valid_events'] ?></b> event</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- PANEL 3B: V2 EVENT ACTIVITY MONITOR (SHADOW MODE) -->
            <?= fs_render_v2_event_monitor_panel($v2MonitorEvents, $_GET, $taskId, ['is_truncated' => $v2MonitorData['is_truncated'], 'limit' => $v2MonitorData['limit']]) ?>
        </div>
    </section>

    <!-- PANEL 4: ZONA BAHAYA (HAPUS TUGAS) -->
    <section class="danger-zone-panel">
        <div class="danger-zone-content">
            <div>
                <b style="color:#b91c1c; font-size:13px; display:block;">Hapus Tugas Ini</b>
                <span style="font-size:11px; color:#7f1d1d; display:block; margin-top:2px;">
                    Tindakan ini akan menghapus tugas ini secara permanen dari WBS kelompok. Data telemetry terkait juga akan dibersihkan.
                </span>
            </div>
            <form method="post" onsubmit="return confirm('Apakah kamu yakin ingin menghapus tugas ini secara permanen? Data telemetry terkait juga akan dibersihkan.');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="task_id" value="<?= e($taskId) ?>">
                <input type="hidden" name="action" value="delete_task">
                <button class="btn danger" type="submit" style="background:#dc2626; color:#fff; border-color:#dc2626;">
                    🗑 Hapus Tugas Secara Permanen
                </button>
            </form>
        </div>
    </section>
</div>

<?php layout_end(); ?>
