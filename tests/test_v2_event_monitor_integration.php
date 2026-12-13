<?php
declare(strict_types=1);

/**
 * Stage G Integration Test Suite: V2 Event Activity Monitor on task_detail.php
 * Tests against isolated local PostgreSQL 15 via real HTTP requests to router.php.
 * Never touches production DB.
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/includes/smart_assignment.php';
require_once FS_ROOT . '/includes/v2_event_monitor_ui.php';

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

// Setup isolated test data
$pdo->exec('TRUNCATE public.telemetry_logs, public.github_sync_state, public.github_repositories, public.github_app_installations, public.github_user_accounts, public.tasks, public.group_members, public.groups, public.users CASCADE');

$dosenId  = '11111111-1111-4111-8111-111111111111';
$pmId     = '22222222-2222-4222-8222-222222222222';
$mhsId    = '33333333-3333-4333-8333-333333333333';
$otherId  = '44444444-4444-4444-8444-444444444444';
$classAId = 'aaaa1111-1111-4111-8111-111111111111';
$teamAId  = 'aaaa2222-2222-4222-8222-222222222222';
$classBId = 'bbbb1111-1111-4111-8111-111111111111';
$teamBId  = 'bbbb2222-2222-4222-8222-222222222222';
$taskAId  = 'aaaa3333-3333-4333-8333-333333333333';
$taskBId  = 'bbbb3333-3333-4333-8333-333333333333';

$pwHash = password_hash('password123', PASSWORD_DEFAULT);
$insUser = $pdo->prepare('INSERT INTO public.users (id, name, email, password_hash, role, nim_nip) VALUES (CAST(:id AS UUID), :name, :email, :hash, :role, :nim)');
$insUser->execute(['id' => $dosenId, 'name' => 'Dosen Uji V2', 'email' => 'dosen_v2@test.local', 'hash' => $pwHash, 'role' => 'dosen', 'nim' => 'NIP001']);
$insUser->execute(['id' => $pmId, 'name' => 'PM Uji V2', 'email' => 'pm_v2@test.local', 'hash' => $pwHash, 'role' => 'mahasiswa', 'nim' => 'NIM001']);
$insUser->execute(['id' => $mhsId, 'name' => 'Anggota Uji V2', 'email' => 'mhs_v2@test.local', 'hash' => $pwHash, 'role' => 'mahasiswa', 'nim' => 'NIM002']);
$insUser->execute(['id' => $otherId, 'name' => 'Outsider Uji V2', 'email' => 'other_v2@test.local', 'hash' => $pwHash, 'role' => 'mahasiswa', 'nim' => 'NIM099']);

$pdo->prepare("INSERT INTO public.groups (id, name, invite_code, group_type, created_by) VALUES (CAST(:id AS UUID), :name, 'INV-CLS-A', 'class', CAST(:cb AS UUID))")
    ->execute(['id' => $classAId, 'name' => 'Kelas V2 A', 'cb' => $dosenId]);
$pdo->prepare("INSERT INTO public.groups (id, name, invite_code, group_type, parent_group_id, created_by) VALUES (CAST(:id AS UUID), :name, 'INV-TIM-A', 'team', CAST(:pg AS UUID), CAST(:cb AS UUID))")
    ->execute(['id' => $teamAId, 'name' => 'Tim V2 A', 'pg' => $classAId, 'cb' => $dosenId]);

$pdo->prepare("INSERT INTO public.groups (id, name, invite_code, group_type, created_by) VALUES (CAST(:id AS UUID), :name, 'INV-CLS-B', 'class', CAST(:cb AS UUID))")
    ->execute(['id' => $classBId, 'name' => 'Kelas V2 B', 'cb' => $dosenId]);
$pdo->prepare("INSERT INTO public.groups (id, name, invite_code, group_type, parent_group_id, created_by) VALUES (CAST(:id AS UUID), :name, 'INV-TIM-B', 'team', CAST(:pg AS UUID), CAST(:cb AS UUID))")
    ->execute(['id' => $teamBId, 'name' => 'Tim V2 B', 'pg' => $classBId, 'cb' => $dosenId]);

$insGm = $pdo->prepare('INSERT INTO public.group_members (group_id, user_id, role_in_group) VALUES (CAST(:gid AS UUID), CAST(:uid AS UUID), :role)');
$insGm->execute(['gid' => $classAId, 'uid' => $pmId, 'role' => 'anggota']);
$insGm->execute(['gid' => $classAId, 'uid' => $mhsId, 'role' => 'anggota']);
$insGm->execute(['gid' => $classBId, 'uid' => $otherId, 'role' => 'anggota']);
$insGm->execute(['gid' => $teamAId, 'uid' => $pmId, 'role' => 'ketua']);
$insGm->execute(['gid' => $teamAId, 'uid' => $mhsId, 'role' => 'anggota']);
$insGm->execute(['gid' => $teamBId, 'uid' => $otherId, 'role' => 'anggota']);

$insTask = $pdo->prepare("INSERT INTO public.tasks (id, group_id, title, weight, status, task_type, external_resource_id, resource_url, sync_status) VALUES (CAST(:id AS UUID), CAST(:gid AS UUID), :title, 3, 'in_progress', 'github', 'acme/v2-demo', 'https://github.com/acme/v2-demo', 'connected')");
$insTask->execute(['id' => $taskAId, 'gid' => $teamAId, 'title' => 'Integrasi V2 Monitor']);
$insTask->execute(['id' => $taskBId, 'gid' => $teamBId, 'title' => 'Tugas Kelompok Lain']);

// Ensure production-compatible schema check: telemetry_logs.event_type must NOT exist
$colCheckStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'telemetry_logs' AND column_name = 'event_type'");
$hasEventTypeCol = ((int) $colCheckStmt->fetchColumn()) > 0;
$check('0. Production-compatible fixture: public.telemetry_logs does NOT have event_type column', !$hasEventTypeCol);

$insTel = $pdo->prepare("INSERT INTO public.telemetry_logs (id, group_id, task_id, user_id, source, external_id, activity_timestamp, raw_delta, filtered_delta, metadata) VALUES (CAST(:id AS UUID), CAST(:gid AS UUID), CAST(:tid AS UUID), CAST(:uid AS UUID), :src, :ext, CAST(:ts AS TIMESTAMP), :raw, :filt, CAST(:meta AS JSONB))");

$eventsSeed = [
    ['10000000-0000-4000-8000-000000000001', $teamAId, $taskAId, $pmId, 'github', 'ext_v2_1', '2026-12-12 03:15:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'event_type' => 'commit',
        'commit_message' => 'feat: implement v2 monitor query',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'valid',
            'shadow_filtered_delta' => 1.0, 'shadow_weight' => 0.8240,
            'reason' => null, 'scoring_reason' => 'github_weighted_substantive_commit',
            'session_id' => 'ghsplit_demo1', 'session_window_minutes' => 10,
            'evaluation_confidence' => 'high', 'behavioral_flags' => [],
        ],
    ]],
    ['10000000-0000-4000-8000-000000000002', $teamAId, $taskAId, $mhsId, 'gdocs', 'ext_v2_2', '2026-12-12 03:05:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'action' => 'edit',
        'document_title' => 'Bab 3 Metodologi',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'consolidated',
            'shadow_filtered_delta' => 0.0, 'shadow_weight' => 0.0,
            'reason' => 'session_consolidated', 'scoring_reason' => 'gdocs_session_consolidated',
            'session_id' => 'sess_demo1', 'session_window_minutes' => 20,
            'evaluation_confidence' => 'session_only', 'behavioral_flags' => ['repeated_micro_edit'],
        ],
    ]],
    ['10000000-0000-4000-8000-000000000003', $teamAId, $taskAId, $mhsId, 'gdocs', 'ext_v2_3', '2026-12-12 02:55:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'event_type' => 'edit',
        'document_title' => 'Bab 3 Metodologi',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'valid',
            'shadow_filtered_delta' => 1.0, 'shadow_weight' => 0.5470,
            'reason' => null, 'scoring_reason' => 'gdocs_weighted_content_diff',
            'session_id' => 'sess_demo1', 'session_window_minutes' => 20,
            'evaluation_confidence' => 'high', 'behavioral_flags' => ['repeated_micro_edit'],
        ],
    ]],
    ['10000000-0000-4000-8000-000000000004', $teamAId, $taskAId, null, 'github', 'ext_v2_4', '2026-12-12 02:30:00', 1.0, 0.0, [
        'validation_status' => 'unattributed',
        'event_type' => 'commit',
        'commit_message' => 'chore: unattributed commit',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'rejected',
            'shadow_filtered_delta' => 0.0, 'shadow_weight' => 0.0,
            'reason' => 'whitespace_only', 'scoring_reason' => 'whitespace_only',
            'session_id' => null, 'session_window_minutes' => 10,
            'evaluation_confidence' => 'high', 'behavioral_flags' => [],
        ],
    ]],
    ['10000000-0000-4000-8000-000000000005', $teamAId, $taskAId, $pmId, 'github', 'ext_v2_5', '2026-12-12 02:10:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'commit_message' => 'fix: pending detail',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'pending',
            'shadow_filtered_delta' => null, 'shadow_weight' => null,
            'reason' => 'detail_unavailable', 'scoring_reason' => 'github_detail_unavailable',
            'session_id' => null, 'session_window_minutes' => 10,
            'evaluation_confidence' => 'low', 'behavioral_flags' => ['missing_commit_detail'],
        ],
    ]],
    ['10000000-0000-4000-8000-000000000006', $teamAId, $taskAId, $mhsId, 'gdocs', 'ext_v2_6', '2026-12-11 10:00:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'document_title' => 'Bab 1 Pendahuluan',
    ]],
    ['10000000-0000-4000-8000-000000000007', $teamBId, $taskBId, $otherId, 'github', 'ext_other_1', '2026-12-12 04:00:00', 1.0, 1.0, [
        'validation_status' => 'valid',
        'event_type' => 'commit',
        'commit_message' => 'secret other team commit',
        '_fairshare_validation_v2' => [
            'version' => 2, 'mode' => 'shadow', 'shadow_status' => 'valid',
            'shadow_filtered_delta' => 1.0, 'shadow_weight' => 0.9000,
        ],
    ]],
];

foreach ($eventsSeed as [$id, $gid, $tid, $uid, $src, $ext, $ts, $raw, $filt, $meta]) {
    $insTel->execute([
        'id' => $id, 'gid' => $gid, 'tid' => $tid, 'uid' => $uid,
        'src' => $src, 'ext' => $ext, 'ts' => $ts,
        'raw' => $raw, 'filt' => $filt, 'meta' => json_encode($meta),
    ]);
}

// Start PHP built-in server cleanly (inherit parent environment so PATH/SystemRoot & DB_* are preserved)
$port = random_int(18600, 19400);
$cmd = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(FS_ROOT . '/router.php');
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, FS_ROOT);
$ready = false;
for ($i = 0; $i < 30; $i++) {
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
    $cookies = [];
    foreach ($respHeaders as $h) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $h, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($h, 'Set-Cookie:') === 0) {
            $cookies[] = explode(';', trim(substr($h, 11)), 2)[0];
        }
    }
    return ['status' => $status, 'body' => $respBody, 'cookies' => $cookies];
};

$login = static function (string $email, string $role) use ($http): string {
    $g = $http('GET', '/login.php');
    $c = implode('; ', $g['cookies']);
    preg_match('/name="csrf"\s+value="([^"]+)"/', $g['body'], $m);
    $p = $http('POST', '/login.php', ['csrf' => $m[1] ?? '', 'role' => $role, 'email' => $email, 'password' => 'password123'], $c);
    $cookieMap = [];
    foreach (array_merge($g['cookies'], $p['cookies']) as $ck) {
        [$cn, $cv] = explode('=', $ck, 2);
        $cookieMap[$cn] = $cv;
    }
    $pairs = [];
    foreach ($cookieMap as $cn => $cv) {
        $pairs[] = $cn . '=' . $cv;
    }
    return implode('; ', $pairs);
};

if ($ready) {
    // 1. Dosen pemilik kelas
    $dosenCookie = $login('dosen_v2@test.local', 'dosen');
    $rDosen = $http('GET', '/task_detail.php?id=' . $taskAId, [], $dosenCookie);
    $check(
        '1. Dosen pemilik kelas sees V2 Event Activity Monitor with Bobot Evaluasi V2 & human reasons',
        $rDosen['status'] === 200
        && str_contains($rDosen['body'], 'V2 Event Activity Monitor')
        && str_contains($rDosen['body'], 'Bobot Evaluasi V2: 82.4%')
        && str_contains($rDosen['body'], 'Tidak ada alasan tambahan dari evaluator')
        && str_contains($rDosen['body'], 'Commit substantif GitHub berbobot')
        && str_contains($rDosen['body'], 'Digabung ke sesi')
        && str_contains($rDosen['body'], 'Tidak diakui V2')
        && str_contains($rDosen['body'], 'Menunggu evaluasi')
        && str_contains($rDosen['body'], 'Belum dievaluasi V2')
        && str_contains($rDosen['body'], '<b>activity</b>'),
        'status=' . $rDosen['status'] . ' len=' . strlen($rDosen['body'])
    );

    // 2. PM kelompok
    $pmCookie = $login('pm_v2@test.local', 'mahasiswa');
    $rPm = $http('GET', '/task_detail.php?id=' . $taskAId, [], $pmCookie);
    $check('2. PM sees V2 Event Activity Monitor on task_detail.php', $rPm['status'] === 200 && str_contains($rPm['body'], 'V2 Event Activity Monitor'));

    // 3. Anggota kelompok
    $mhsCookie = $login('mhs_v2@test.local', 'mahasiswa');
    $rMhs = $http('GET', '/task_detail.php?id=' . $taskAId, [], $mhsCookie);
    $check('3. Regular member sees V2 Event Activity Monitor on task_detail.php', $rMhs['status'] === 200 && str_contains($rMhs['body'], 'V2 Event Activity Monitor'));

    // 4. Akses kelompok lain (IDOR)
    $otherCookie = $login('other_v2@test.local', 'mahasiswa');
    $rOther = $http('GET', '/task_detail.php?id=' . $taskAId, [], $otherCookie);
    $check(
        '4. Outsider cannot access taskAId (HTTP 404 and no V2 monitor leak)',
        $rOther['status'] === 404 && !str_contains($rOther['body'], 'feat: implement v2 monitor query')
    );

    // 5. Filter & Unattributed separation
    $rUnattr = $http('GET', '/task_detail.php?id=' . $taskAId . '&v2_member=unattributed', [], $dosenCookie);
    $v2PanelPos = strpos($rUnattr['body'], 'id="v2-event-monitor"');
    $v2PanelHtml = $v2PanelPos !== false ? substr($rUnattr['body'], $v2PanelPos) : '';
    $check(
        '5. Filter v2_member=unattributed isolates unattributed event with separated attribution & V2 status',
        $rUnattr['status'] === 200
        && str_contains($v2PanelHtml, 'Unattributed')
        && str_contains($v2PanelHtml, 'Identitas belum terverifikasi')
        && str_contains($v2PanelHtml, 'chore: unattributed commit')
        && !str_contains($v2PanelHtml, 'feat: implement v2 monitor query')
    );

    // 6. Session View aggregation
    $rSess = $http('GET', '/task_detail.php?id=' . $taskAId . '&v2_view=sessions', [], $dosenCookie);
    $check(
        '6. Session view groups sess_demo1 (2 events) with aggregate V2 weight 0.5470',
        $rSess['status'] === 200
        && str_contains($rSess['body'], 'sess_demo1')
        && str_contains($rSess['body'], '2</b> event')
        && str_contains($rSess['body'], '0.5470')
    );

    // 7. Pagination & 1000-event cap check
    $taskRow = sa_task_by_id($taskAId);
    $dosenUser = ['id' => $dosenId, 'role' => 'dosen'];
    $capMeta = fs_v2_monitor_fetch_task_events_with_meta($pdo, $taskRow, $dosenUser, 4);
    $check(
        '7. Query limit cap detects truncation without loading unbounded rows',
        count($capMeta['events']) === 4 && $capMeta['is_truncated'] === true && $capMeta['limit'] === 4
    );

    // Save live rendered HTML for browser responsive screenshot verification
    file_put_contents(
        'C:/Users/jopan/.gemini/antigravity/brain/1ef3b994-2722-4bc6-b12a-be4b8f5f04a5/scratch/live_task_detail.html',
        $rDosen['body']
    );
} else {
    $check('PHP built-in server started', false, 'timeout');
}

if (is_resource($proc)) {
    proc_terminate($proc);
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            fclose($p);
        }
    }
    proc_close($proc);
}

echo "\nINTEGRATION SUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
