<?php
declare(strict_types=1);

/**
 * Stage 3 Test Suite: GitHub Historical Backfill UI, Endpoint AuthZ, & Read-Only Contributor Preview
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/integrations/github/github_service.php';
require_once FS_ROOT . '/includes/smart_assignment.php';

$opensslConfigArgs = [];
foreach ([
    'C:/xampp/php/extras/openssl/openssl.cnf',
    'C:/xampp/apache/conf/openssl.cnf',
    '/etc/ssl/openssl.cnf',
] as $cand) {
    if (is_file($cand)) {
        $opensslConfigArgs['config'] = $cand;
        break;
    }
}
$keyRes = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $opensslConfigArgs);
$privatePem = '';
if ($keyRes === false || !openssl_pkey_export($keyRes, $privatePem, null, $opensslConfigArgs)) {
    fwrite(STDERR, "Failed to generate ephemeral RSA key.\n");
    exit(1);
}
putenv('GITHUB_APP_ID=999001');
putenv('GITHUB_APP_CLIENT_ID=Iv1.testclientid');
putenv('GITHUB_APP_CLIENT_SECRET=test-client-secret');
putenv('GITHUB_APP_PRIVATE_KEY=' . $privatePem);
putenv('GITHUB_WEBHOOK_SECRET=test-webhook-secret');
putenv('GITHUB_APP_REDIRECT_URI=http://127.0.0.1:8000/integrations/github/callback.php');

$pdo = require_db();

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

$pdo->exec('TRUNCATE public.telemetry_logs, public.github_sync_state, public.github_repositories, public.github_app_installations, public.github_user_accounts, public.tasks, public.group_members, public.groups, public.users CASCADE');

$dosenId = '11111111-1111-4111-8111-111111111111';
$pmId    = '22222222-2222-4222-8222-222222222222';
$mhsId   = '33333333-3333-4333-8333-333333333333';
$classId = 'aaaa1111-1111-4111-8111-111111111111';
$teamId  = 'aaaa2222-2222-4222-8222-222222222222';
$taskId  = 'aaaa3333-3333-4333-8333-333333333333';

$pw = password_hash('password123', PASSWORD_BCRYPT);
$uStmt = $pdo->prepare("INSERT INTO public.users (id, nim_nip, name, email, password_hash, role) VALUES (CAST(:id AS UUID), :nim, :name, :email, :pw, :role)");
$uStmt->execute(['id' => $dosenId, 'nim' => 'D1', 'name' => 'Dosen S3', 'email' => 'dosen_s3@test.local', 'pw' => $pw, 'role' => 'dosen']);
$uStmt->execute(['id' => $pmId,    'nim' => 'M1', 'name' => 'PM S3',    'email' => 'pm_s3@test.local',    'pw' => $pw, 'role' => 'mahasiswa']);
$uStmt->execute(['id' => $mhsId,   'nim' => 'M2', 'name' => 'Mhs S3',   'email' => 'mhs_s3@test.local',   'pw' => $pw, 'role' => 'mahasiswa']);

$pdo->prepare("INSERT INTO public.groups (id, name, description, group_type, invite_code, created_by) VALUES (CAST(:id AS UUID), 'Class S3', 'D', 'class', 'CLS3', CAST(:cb AS UUID))")
    ->execute(['id' => $classId, 'cb' => $dosenId]);
$pdo->prepare("INSERT INTO public.groups (id, name, description, group_type, invite_code, parent_group_id, created_by) VALUES (CAST(:id AS UUID), 'Team S3', 'D', 'team', 'TIM3', CAST(:pid AS UUID), CAST(:cb AS UUID))")
    ->execute(['id' => $teamId, 'pid' => $classId, 'cb' => $dosenId]);

$gmStmt = $pdo->prepare("INSERT INTO public.group_members (group_id, user_id, role_in_group) VALUES (CAST(:g AS UUID), CAST(:u AS UUID), :r)");
foreach ([[$classId, $pmId, 'anggota'], [$classId, $mhsId, 'anggota'], [$teamId, $pmId, 'ketua'], [$teamId, $mhsId, 'anggota']] as $gm) {
    $gmStmt->execute(['g' => $gm[0], 'u' => $gm[1], 'r' => $gm[2]]);
}

$pdo->prepare("INSERT INTO public.tasks (id, group_id, title, task_type, external_resource_id, resource_url, resource_title, weight, status) VALUES (CAST(:id AS UUID), CAST(:g AS UUID), 'GitHub S3 Task', 'github', 'acme/s3-repo', 'https://github.com/acme/s3-repo', 'acme/s3-repo', 2, 'in_progress')")
    ->execute(['id' => $taskId, 'g' => $teamId]);

fs_github_link_identity($pdo, $pmId, ['github_user_id' => '1001', 'github_login' => 'pm-dev']);
$instUuid = fs_github_upsert_installation($pdo, ['id' => 777003, 'account' => ['type' => 'Organization', 'id' => 888003, 'login' => 'acme'], 'repository_selection' => 'all'], 'active', $pmId);
fs_github_upsert_repository($pdo, $taskId, $instUuid, ['id' => 555003, 'full_name' => 'acme/s3-repo', 'private' => false, 'owner' => ['id' => 888003, 'login' => 'acme']], 'active');

// 1. Read-only contributor preview test
$preview = fs_github_preview_backfill(
    $taskId,
    '2026-12-01T00:00:00Z',
    '2026-12-05T00:00:00Z',
    1,
    25,
    $pdo,
    static function (string $method, string $url): array {
        if ($method === 'POST' && str_contains($url, '/access_tokens')) {
            return ['status' => 201, 'headers' => [], 'body' => ['token' => 'ghs_mock', 'expires_at' => '2099-01-01T00:00:00Z']];
        }
        return [
            'status' => 200,
            'headers' => [],
            'body' => [
                ['sha' => str_repeat('a', 40), 'author' => ['id' => 1001, 'login' => 'pm-dev', 'type' => 'User'], 'commit' => ['author' => ['date' => '2026-12-01T10:00:00Z']]],
                ['sha' => str_repeat('b', 40), 'author' => ['id' => 2002, 'login' => 'unlinked-student', 'type' => 'User'], 'commit' => ['author' => ['date' => '2026-12-01T11:00:00Z']]],
                ['sha' => str_repeat('c', 40), 'author' => ['id' => 3003, 'login' => 'dependabot[bot]', 'type' => 'Bot'], 'commit' => ['author' => ['date' => '2026-12-01T12:00:00Z']]],
                ['sha' => str_repeat('d', 40), 'author' => null, 'commit' => ['author' => ['date' => '2026-12-01T13:00:00Z']]],
            ],
        ];
    }
);
$telCountAfterPreview = (int) $pdo->query("SELECT COUNT(*) FROM public.telemetry_logs")->fetchColumn();
$bsAfterPreview = fs_github_get_backfill_state($pdo, $taskId);
$check(
    '1. Read-only preview categorizes verified, unlinked, bot, and unverified commits without writing DB',
    count($preview['verified_linked']) === 1
    && count($preview['unlinked_github']) === 1
    && count($preview['bots']) === 1
    && (int) $preview['no_verified_author_count'] === 1
    && $telCountAfterPreview === 0
    && $bsAfterPreview === null
);

// 2. HTTP UI & Endpoint Authorization tests via PHP built-in server
$port = random_int(18500, 19500);
$env = array_merge($_ENV, $_SERVER, [
    'DB_HOST' => (string) getenv('DB_HOST'),
    'DB_PORT' => (string) getenv('DB_PORT'),
    'DB_DATABASE' => (string) getenv('DB_DATABASE'),
    'DB_USER' => (string) getenv('DB_USER'),
    'DB_PASSWORD' => (string) getenv('DB_PASSWORD'),
    'DB_SSLMODE' => (string) getenv('DB_SSLMODE'),
]);
$cmd = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(FS_ROOT . '/router.php');
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, FS_ROOT, $env);
$ready = false;
for ($i = 0; $i < 25; $i++) {
    usleep(100000);
    $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
}

$http = static function (string $method, string $path, array $post = [], string $cookie = '') use ($port): array {
    $headers = [];
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    $body = null;
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $body = http_build_query($post);
    }
    $ctx = stream_context_create([
        'http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 8],
    ]);
    $respBody = (string) @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
    $respHeaders = $http_response_header ?? [];
    $status = 0;
    $location = '';
    $cookies = [];
    foreach ($respHeaders as $h) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $h, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($h, 'Location:') === 0) {
            $location = trim(substr($h, 9));
        }
        if (stripos($h, 'Set-Cookie:') === 0) {
            $cookies[] = explode(';', trim(substr($h, 11)), 2)[0];
        }
    }
    return ['status' => $status, 'location' => $location, 'body' => $respBody, 'cookies' => $cookies];
};

$login = static function (string $email, string $role) use ($http): string {
    $g = $http('GET', '/login.php');
    $c = implode('; ', $g['cookies']);
    preg_match('/name="csrf"\s+value="([^"]+)"/', $g['body'], $m);
    $p = $http('POST', '/login.php', ['csrf' => $m[1] ?? '', 'role' => $role, 'email' => $email, 'password' => 'password123'], $c);
    return $p['cookies'] !== [] ? implode('; ', $p['cookies']) : $c;
};

if ($ready) {
    $unauth = $http('POST', '/integrations/github/backfill.php', ['task_id' => $taskId]);
    $check('2. Unauthenticated POST /integrations/github/backfill.php redirects to /login.php', $unauth['status'] === 302 && $unauth['location'] === '/login.php');

    $mhsCookie = $login('mhs_s3@test.local', 'mahasiswa');
    $mhsTd = $http('GET', '/task_detail.php?id=' . $taskId, [], $mhsCookie);
    $check(
        '3. Regular member does NOT see Historical Repository Backfill UI on task_detail.php',
        $mhsTd['status'] === 200 && !str_contains($mhsTd['body'], 'Historical Repository Backfill') && !str_contains($mhsTd['body'], 'integrations/github/backfill.php')
    );
    preg_match('/name="csrf"\s+value="([^"]+)"/', $mhsTd['body'], $mCsrf);
    $mhsPost = $http('POST', '/integrations/github/backfill.php', ['csrf' => $mCsrf[1] ?? '', 'task_id' => $taskId, 'backfill_action' => 'start', 'since_date' => '2026-12-01'], $mhsCookie);
    $check('4. Regular member POST /integrations/github/backfill.php with valid CSRF is rejected with HTTP 403', $mhsPost['status'] === 403, 'status=' . $mhsPost['status']);

    $pmCookie = $login('pm_s3@test.local', 'mahasiswa');
    $pmTd = $http('GET', '/task_detail.php?id=' . $taskId, [], $pmCookie);
    $check(
        '5. PM sees Historical Repository Backfill UI with Preview & Mulai Import controls',
        $pmTd['status'] === 200
        && str_contains($pmTd['body'], 'Historical Repository Backfill')
        && str_contains($pmTd['body'], 'integrations/github/backfill.php')
        && str_contains($pmTd['body'], 'Mulai Import')
    );

    $dosenCookie = $login('dosen_s3@test.local', 'dosen');
    $dosenTd = $http('GET', '/task_detail.php?id=' . $taskId, [], $dosenCookie);
    $check(
        '6. Dosen sees Historical Repository Backfill UI on task_detail.php',
        $dosenTd['status'] === 200 && str_contains($dosenTd['body'], 'Historical Repository Backfill')
    );

    $badCsrf = $http('POST', '/integrations/github/backfill.php', ['csrf' => 'invalid-csrf', 'task_id' => $taskId], $dosenCookie);
    $check('7. Invalid CSRF on backfill endpoint returns HTTP 419', $badCsrf['status'] === 419, 'status=' . $badCsrf['status']);

    $backfillSrc = (string) file_get_contents(FS_ROOT . '/integrations/github/backfill.php');
    $tdSrc = (string) file_get_contents(FS_ROOT . '/pages/tasks/task_detail.php');
    $check(
        '8. Migration 010 gate and Partial preview label are enforced in endpoint and UI',
        str_contains($backfillSrc, 'fs_github_backfill_state_available')
        && str_contains($tdSrc, 'Partial')
        && str_contains($tdSrc, '010_github_backfill_cursor.sql')
    );
} else {
    $check('2-7. Built-in PHP server ready', false);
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

echo "\nSTAGE 3 SUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
