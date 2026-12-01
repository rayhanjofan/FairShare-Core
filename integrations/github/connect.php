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
    $config = fs_github_config();
    $flow = fs_github_start_link($_SESSION, (string) $user['id'], time(), $config['client_id'], $config['redirect_uri']);
    redirect($flow['authorization_url']);
} catch (Throwable $e) {
    error_log('FairShare GitHub connect failed: ' . $e->getMessage());
    flash('GitHub App belum siap dikonfigurasi. Hubungi administrator.', 'error');
    redirect('../../integrations.php');
}
