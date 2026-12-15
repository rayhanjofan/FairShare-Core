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
if (($task['task_type'] ?? '') !== 'github' || empty($task['external_resource_id'])) {
    flash('Tugas GitHub belum memiliki repository yang terhubung.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}

$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    flash('GitHub App belum diaktifkan di database.', 'error');
    redirect('../../task_detail.php?id=' . urlencode($taskId));
}

try {
    $result = fs_github_sync_task($taskId, $pdo);
    $reattributedCount = (int) ($result['reattributed'] ?? 0);
    $message = 'Sinkronisasi GitHub selesai. Aktivitas baru: ' . (int) $result['inserted']
        . ' (valid: ' . (int) $result['valid']
        . ', belum terverifikasi: ' . (int) $result['unattributed']
        . ($reattributedCount > 0 ? ', re-atribusi: ' . $reattributedCount : '')
        . ', duplikat dilewati: ' . (int) $result['skipped_duplicates'] . ').';
    flash($message, 'success');
} catch (Throwable $e) {
    error_log('FairShare GitHub sync endpoint task ' . $taskId . ': ' . get_class($e));
    flash($e->getMessage(), 'error');
}
redirect('../../task_detail.php?id=' . urlencode($taskId));
