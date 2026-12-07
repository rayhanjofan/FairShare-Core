<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';

$user = require_login();
$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    unset($_SESSION['github_install_state']);
    flash('GitHub App belum diaktifkan. Aktivasi memerlukan migration 005.', 'error');
    redirect('../../integrations.php');
}

try {
    $userToken = fs_github_get_session_user_token($_SESSION, (string) $user['id'], time());
    $result = fs_github_verify_installation_setup(
        $pdo,
        $_GET,
        $_SESSION,
        (string) $user['id'],
        $userToken,
        time()
    );
    unset($userToken);

    log_activity(
        'Instalasi GitHub App diverifikasi',
        'Account ' . $result['account_login'] . ' (' . $result['repository_selection'] . ')',
        $result['has_full_access'] ? 'success' : 'warning'
    );

    if ($result['has_full_access']) {
        flash('GitHub App berhasil dipasang untuk @' . e($result['account_login']) . ' dengan akses All repositories (' . (int) $result['accessible_repo_count'] . ' repository terdeteksi). Integrasi GitHub lengkap!');
    } else {
        flash('GitHub App terpasang untuk @' . e($result['account_login']) . ', namun akses masih terbatas pada Only select repositories (' . (int) $result['accessible_repo_count'] . ' repository). Buka konfigurasi GitHub App dan pilih All repositories agar seluruh repository tugas dapat disinkronkan.', 'warning');
    }
} catch (Throwable $e) {
    unset($userToken);
    error_log(sprintf(
        'FAIRSHARE_GITHUB_SETUP_DIAGNOSTIC class=%s code=%s file=%s line=%d',
        get_class($e),
        (string) $e->getCode(),
        basename($e->getFile()),
        $e->getLine()
    ));
    flash($e instanceof RuntimeException ? $e->getMessage() : 'Verifikasi instalasi GitHub App gagal. Silakan ulangi dari halaman Koneksi.', 'error');
}

redirect('../../integrations.php');
