<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';

$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
verify_csrf();

$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    flash('GitHub App belum diaktifkan. Aktivasi memerlukan migration 005.', 'error');
    redirect('../../integrations.php');
}

$accStmt = $pdo->prepare("SELECT 1 FROM public.github_user_accounts WHERE user_id = CAST(:uid AS UUID) AND disconnected_at IS NULL LIMIT 1");
$accStmt->execute(['uid' => (string) $user['id']]);
if (!$accStmt->fetchColumn()) {
    flash('Hubungkan dan verifikasi akun GitHub via OAuth terlebih dahulu sebelum memasang GitHub App.', 'error');
    redirect('../../integrations.php');
}

try {
    $appSlug = fs_github_resolve_app_slug();
    $installFlow = fs_github_start_install($_SESSION, (string) $user['id'], time(), $appSlug);
    redirect($installFlow['installation_url']);
} catch (Throwable $e) {
    error_log('FairShare GitHub App install start failed: ' . get_class($e) . ' [' . $e->getCode() . ']');
    flash('Gagal memulai instalasi GitHub App. Periksa konfigurasi GITHUB_APP_ID dan GITHUB_APP_PRIVATE_KEY.', 'error');
    redirect('../../integrations.php');
}
