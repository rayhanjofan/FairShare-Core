<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';
require_once dirname(__DIR__, 2) . '/includes/smart_assignment.php';

$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
verify_csrf();

$taskId = trim((string) ($_POST['task_id'] ?? ''));
$task = sa_task_by_id($taskId);
if (!$task || !sa_can_access_task($task, $user)) {
    http_response_code(404);
    exit('Tugas tidak ditemukan.');
}
if (!sa_can_manage_task_resource($task, $user)) {
    http_response_code(403);
    exit('Hanya dosen pengampu atau Project Manager kelompok yang dapat menjalankan historical backfill.');
}
if (($task['task_type'] ?? '') !== 'github' || empty($task['external_resource_id'])) {
    flash('Tugas GitHub belum memiliki repository yang terhubung.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}

$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    flash('GitHub App belum diaktifkan di database.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}
if (!fs_github_backfill_state_available($pdo)) {
    flash('Historical Backfill belum aktif karena migration 010 (github_sync_state.backfill_state) belum diterapkan.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}

$action = strtolower(trim((string) ($_POST['backfill_action'] ?? '')));
if (!in_array($action, ['preview', 'start', 'resume', 'cancel'], true)) {
    flash('Aksi historical backfill tidak valid.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}

$parseDateInput = static function (string $raw, bool $endOfDay): ?string {
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
        return $trimmed . ($endOfDay ? 'T23:59:59Z' : 'T00:00:00Z');
    }
    return $trimmed;
};

try {
    if ($action === 'preview') {
        $sinceIso = $parseDateInput((string) ($_POST['since_date'] ?? ''), false) ?? '';
        $untilIso = $parseDateInput((string) ($_POST['until_date'] ?? ''), true);
        $preview = fs_github_preview_backfill($taskId, $sinceIso, $untilIso, 1, 25, $pdo);
        if (!isset($_SESSION['github_backfill_preview']) || !is_array($_SESSION['github_backfill_preview'])) {
            $_SESSION['github_backfill_preview'] = [];
        }
        $_SESSION['github_backfill_preview'][$taskId] = $preview;
        flash('Preview kontributor berhasil dimuat (' . (int) $preview['commits_in_page'] . ' commit pada halaman 1; tidak menulis ke database).', 'success');
    } elseif ($action === 'start') {
        unset($_SESSION['github_backfill_preview'][$taskId]);
        $sinceIso = $parseDateInput((string) ($_POST['since_date'] ?? ''), false) ?? '';
        $untilIso = $parseDateInput((string) ($_POST['until_date'] ?? ''), true);
        $result = fs_github_backfill_task($taskId, $sinceIso, $untilIso, 1, 25, $pdo, null, 'start');
        if ($result['status'] === 'rate_limited') {
            flash('Terkena rate limit GitHub API. Lanjutkan setelah ' . ($result['retry_after_at'] ?? 'beberapa saat') . '.', 'warning');
        } else {
            $reattributedCount = (int) ($result['reattributed'] ?? 0);
            flash(
                'Import batch 1 selesai. Baru: ' . (int) $result['inserted']
                . ', duplikat dilewati: ' . (int) $result['skipped_duplicates']
                . ', unattributed: ' . (int) $result['unattributed']
                . ($reattributedCount > 0 ? ', re-atribusi: ' . $reattributedCount : '')
                . ($result['has_more'] ? '. Masih ada halaman berikutnya — klik Lanjutkan Import.' : '. Seluruh rentang selesai diimpor.'),
                $result['has_more'] ? 'warning' : 'success'
            );
        }
    } elseif ($action === 'resume') {
        unset($_SESSION['github_backfill_preview'][$taskId]);
        $result = fs_github_backfill_task($taskId, null, null, 1, 25, $pdo, null, 'resume');
        if ($result['status'] === 'rate_limited') {
            flash('Rate limit GitHub API masih aktif. Lanjutkan setelah ' . ($result['retry_after_at'] ?? 'beberapa saat') . '.', 'warning');
        } else {
            $reattributedCount = (int) ($result['reattributed'] ?? 0);
            flash(
                'Lanjutan import halaman ' . (int) ($result['page'] ?? 1) . ' selesai. Baru: ' . (int) $result['inserted']
                . ', duplikat dilewati: ' . (int) $result['skipped_duplicates']
                . ', unattributed: ' . (int) $result['unattributed']
                . ($reattributedCount > 0 ? ', re-atribusi: ' . $reattributedCount : '')
                . (!empty($result['has_more']) ? '. Masih ada halaman berikutnya.' : '. Seluruh rentang selesai diimpor.'),
                !empty($result['has_more']) ? 'warning' : 'success'
            );
        }
    } elseif ($action === 'cancel') {
        $cancelled = fs_github_cancel_backfill($taskId, $pdo);
        flash('Proses historical backfill dibatalkan pada halaman ' . (int) ($cancelled['next_page'] ?? 1) . '. Cursor disimpan dan dapat dilanjutkan kapan saja.', 'warning');
    }
} catch (Throwable $e) {
    error_log('FairShare GitHub backfill endpoint task ' . $taskId . ': ' . get_class($e));
    flash($e->getMessage(), 'error');
}

redirect('../../task_detail.php?id=' . urlencode($taskId));
