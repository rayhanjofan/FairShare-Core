<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}
verify_csrf();

$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    flash('GitHub App belum diaktifkan. Aktivasi memerlukan migration 005.', 'error');
    redirect('../../integrations.php');
}

try {
    fs_github_disconnect($pdo, (string) $user['id']);
    $_SESSION['user']['github_username'] = null;
    log_activity('Akun GitHub diputus', 'Mapping identitas dinonaktifkan; telemetri historis dipertahankan.', 'info');
    flash('Akun GitHub berhasil diputus. Telemetri historis tidak dihapus.');
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('FairShare GitHub disconnect failed: ' . get_class($e) . ' [' . $e->getCode() . ']');
    flash('Akun GitHub tidak dapat diputus saat ini.', 'error');
}
redirect('../../integrations.php');
