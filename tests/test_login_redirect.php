<?php
declare(strict_types=1);

/**
 * Test Suite: Absolute Login Redirect & Open-Redirect Protection
 *
 * Covers:
 * 1. Google connect endpoint without session -> /login.php
 * 2. GitHub connect endpoint without session -> /login.php
 * 3. Google & GitHub callback endpoints without session -> /login.php
 * 4. Redirect target never resolves inside /integrations/google/ or /integrations/github/
 * 5. Open-redirect rejection and subpath compatibility
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/includes/bootstrap.php';

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
};

// 1. Unit tests for fs_app_base_path, fs_app_url, fs_require_login_redirect_info
$googleConnectServer = [
    'SCRIPT_FILENAME' => FS_ROOT . '/integrations/google/connect.php',
    'SCRIPT_NAME' => '/integrations/google/connect.php',
    'REQUEST_URI' => '/integrations/google/connect.php',
];
$infoGoogleConnect = fs_require_login_redirect_info($googleConnectServer);
$check(
    '1. Google connect without session resolves login_url to /login.php',
    $infoGoogleConnect['login_url'] === '/login.php'
    && $infoGoogleConnect['post_login_redirect'] === '/integrations/google/connect.php'
    && $infoGoogleConnect['is_oauth_callback'] === false,
    var_export($infoGoogleConnect, true)
);

$githubConnectServer = [
    'SCRIPT_FILENAME' => FS_ROOT . '/integrations/github/connect.php',
    'SCRIPT_NAME' => '/integrations/github/connect.php',
    'REQUEST_URI' => '/integrations/github/connect.php',
];
$infoGithubConnect = fs_require_login_redirect_info($githubConnectServer);
$check(
    '2. GitHub connect without session resolves login_url to /login.php',
    $infoGithubConnect['login_url'] === '/login.php'
    && $infoGithubConnect['post_login_redirect'] === '/integrations/github/connect.php'
    && $infoGithubConnect['is_oauth_callback'] === false,
    var_export($infoGithubConnect, true)
);

$googleCallbackServer = [
    'SCRIPT_FILENAME' => FS_ROOT . '/integrations/google/callback.php',
    'SCRIPT_NAME' => '/integrations/google/callback.php',
    'REQUEST_URI' => '/integrations/google/callback.php?code=test&state=abc',
];
$infoGoogleCallback = fs_require_login_redirect_info($googleCallbackServer);
$check(
    '3. Google callback without session redirects to /login.php and sets post-login to /integrations.php',
    $infoGoogleCallback['login_url'] === '/login.php'
    && $infoGoogleCallback['post_login_redirect'] === '/integrations.php'
    && $infoGoogleCallback['is_oauth_callback'] === true,
    var_export($infoGoogleCallback, true)
);

$githubCallbackServer = [
    'SCRIPT_FILENAME' => FS_ROOT . '/integrations/github/callback.php',
    'SCRIPT_NAME' => '/integrations/github/callback.php',
    'REQUEST_URI' => '/integrations/github/callback.php?code=test&state=abc',
];
$infoGithubCallback = fs_require_login_redirect_info($githubCallbackServer);
$check(
    '4. GitHub callback without session redirects to /login.php and sets post-login to /integrations.php',
    $infoGithubCallback['login_url'] === '/login.php'
    && $infoGithubCallback['post_login_redirect'] === '/integrations.php'
    && $infoGithubCallback['is_oauth_callback'] === true,
    var_export($infoGithubCallback, true)
);

$subpathServer = [
    'SCRIPT_FILENAME' => FS_ROOT . '/integrations/google/connect.php',
    'SCRIPT_NAME' => '/fairshare/integrations/google/connect.php',
    'REQUEST_URI' => '/fairshare/integrations/google/connect.php',
];
$infoSubpath = fs_require_login_redirect_info($subpathServer);
$check(
    '5. Subpath deployment resolves login_url to /fairshare/login.php (never /integrations/google/login.php)',
    $infoSubpath['login_url'] === '/fairshare/login.php'
    && !str_contains($infoSubpath['login_url'], '/integrations/'),
    var_export($infoSubpath, true)
);

// 6. Open redirect protection
$unsafeTargets = [
    'https://evil.example/login.php',
    'http://evil.example',
    '//evil.example/phish',
    '/\evil.example/phish',
    'javascript:alert(1)',
    "\/evil.example",
    "/dashboard.php\r\nSet-Cookie: evil=1",
    '/login.php',
    '/logout.php',
    '/integrations/google/callback.php?code=123',
    '/integrations/github/callback.php?code=123',
    'relative-path.php',
    '',
];
$allRejected = true;
foreach ($unsafeTargets as $unsafe) {
    if (fs_safe_local_redirect_path($unsafe) !== null) {
        $allRejected = false;
        break;
    }
}
$check('6. Open redirect and unsafe post-login targets are rejected', $allRejected);
$check(
    '7. Safe local path with query string is preserved',
    fs_safe_local_redirect_path('/task_detail.php?id=123') === '/task_detail.php?id=123'
);

// 8. Real HTTP end-to-end check via PHP built-in server + router.php
$port = random_int(18000, 19999);
$phpBin = PHP_BINARY;
$cmd = escapeshellarg($phpBin) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(FS_ROOT . '/router.php');
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$proc = proc_open($cmd, $descriptors, $pipes, FS_ROOT);
$serverReady = false;
if (is_resource($proc)) {
    for ($i = 0; $i < 20; $i++) {
        usleep(100000);
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            $serverReady = true;
            break;
        }
    }
}

$fetchRedirect = static function (string $path, string $method = 'GET') use ($port): array {
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'timeout' => 5,
        ],
    ]);
    @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
    $headers = $http_response_header ?? [];
    $status = 0;
    $location = '';
    foreach ($headers as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        }
    }
    return ['status' => $status, 'location' => $location];
};

if ($serverReady) {
    $r1 = $fetchRedirect('/integrations/google/connect.php');
    $check(
        '8. HTTP GET /integrations/google/connect.php without session redirects to /login.php',
        $r1['status'] === 302 && $r1['location'] === '/login.php' && !str_contains($r1['location'], '/integrations/'),
        var_export($r1, true)
    );

    $r2 = $fetchRedirect('/integrations/google/callback.php?code=dummy&state=dummy');
    $check(
        '9. HTTP GET /integrations/google/callback.php without session redirects to /login.php',
        $r2['status'] === 302 && $r2['location'] === '/login.php' && !str_contains($r2['location'], '/integrations/'),
        var_export($r2, true)
    );

    $r3 = $fetchRedirect('/integrations/github/connect.php');
    $check(
        '10. HTTP GET /integrations/github/connect.php without session redirects to /login.php',
        $r3['status'] === 302 && $r3['location'] === '/login.php' && !str_contains($r3['location'], '/integrations/'),
        var_export($r3, true)
    );

    $r4 = $fetchRedirect('/integrations/github/callback.php?code=dummy&state=dummy');
    $check(
        '11. HTTP GET /integrations/github/callback.php without session redirects to /login.php',
        $r4['status'] === 302 && $r4['location'] === '/login.php' && !str_contains($r4['location'], '/integrations/'),
        var_export($r4, true)
    );
} else {
    $check('8-11. PHP built-in server started for HTTP redirect verification', false, 'Server failed to bind port ' . $port);
}

if (is_resource($proc)) {
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            fclose($p);
        }
    }
    proc_terminate($proc);
    proc_close($proc);
}

echo "\nSUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
