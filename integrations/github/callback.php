<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';
$user = require_login();
$pdo = require_db();
if (!fs_github_app_schema_available($pdo)) {
    unset($_SESSION['github_oauth']);
    flash('GitHub App belum diaktifkan. Aktivasi memerlukan migration 005.', 'error');
    redirect('../../integrations.php');
}

$stage = 'callback_start';
try {
    $identity = fs_github_process_callback(
        $_GET,
        $_SESSION,
        (string) $user['id'],
        time(),
        static fn(): array => fs_github_config(),
        static fn(string $code, string $verifier, array $config): string => fs_github_exchange_code($code, $verifier, $config),
        static fn(string $token): array => fs_github_fetch_identity($token),
        static function (string $userId, array $resolvedIdentity) use ($pdo): void {
            fs_github_link_identity($pdo, $userId, $resolvedIdentity);
        },
        static function (string $nextStage) use (&$stage): void {
            $stage = $nextStage;
        }
    );
    $_SESSION['user']['github_username'] = $identity['github_login'];
    log_activity('Akun GitHub diverifikasi', 'Numeric GitHub identity berhasil ditautkan.', 'success');
    flash('Akun GitHub berhasil diverifikasi dan ditautkan.');
} catch (Throwable $e) {
    unset($token);
    $httpStatus = 'none';
    if (preg_match('/\bHTTP\s+(\d{3})\b/', $e->getMessage(), $httpMatch) === 1) {
        $httpStatus = $httpMatch[1];
    }
    // Diagnostic log only: never log raw messages, credentials, tokens, codes, state, or payloads.
    error_log(sprintf(
        'FAIRSHARE_GITHUB_OAUTH_DIAGNOSTIC stage=%s class=%s code=%s file=%s line=%d http_status=%s',
        $stage,
        get_class($e),
        (string) $e->getCode(),
        basename($e->getFile()),
        $e->getLine(),
        $httpStatus
    ));
    flash($e instanceof RuntimeException ? $e->getMessage() : 'Proses verifikasi GitHub gagal. Coba lagi atau hubungi administrator.', 'error');
}
redirect('../../integrations.php');
