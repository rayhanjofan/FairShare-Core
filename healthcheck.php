<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

$status = 'not_configured';
$message = 'Konfigurasi database belum lengkap.';
try {
    $pdo = fairshare_pdo();
    if ($pdo) {
        $pdo->query('SELECT 1 AS ok')->fetch();
        $status = 'connected';
        $message = 'Layanan dan koneksi database berjalan normal.';
    } else {
        http_response_code(503);
    }
} catch (Throwable $e) {
    error_log('FairShare healthcheck: ' . $e->getMessage());
    http_response_code(503);
    $status = 'error';
    $message = 'Koneksi database mengalami gangguan. Silakan periksa log server.';
}
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>FairShare Healthcheck</title><link rel="stylesheet" href="assets/style.css"></head><body class="setup-page"><section class="setup-card"><div class="auth-emblem">F</div><h1>Status Layanan FairShare</h1><p>Status Layanan: <b><?= e($status === 'connected' ? 'NORMAL' : 'GANGGUAN') ?></b></p><p>Status Database: <b><?= e(strtoupper($status)) ?></b></p><p><?= e($message) ?></p><p><a class="btn primary" href="login.php">Ke halaman login →</a></p></section></body></html>
