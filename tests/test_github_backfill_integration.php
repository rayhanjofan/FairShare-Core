<?php
declare(strict_types=1);

/**
 * Stage 2 Integration Test Suite: GitHub Historical Backfill Service
 *
 * Tests against an isolated local PostgreSQL database and mocked GitHub HTTP transport.
 * Never touches production DB or GitHub API.
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/integrations/github/github_service.php';
require_once FS_ROOT . '/includes/smart_assignment.php';

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, 'UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
});

// Generate ephemeral RSA key for GitHub App JWT signing in tests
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
    fwrite(STDERR, "Failed to generate ephemeral RSA key for test.\n");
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

// Setup clean isolated test data
$pdo->exec('TRUNCATE public.telemetry_logs, public.github_sync_state, public.github_repositories, public.github_app_installations, public.github_user_accounts, public.tasks, public.group_members, public.groups, public.users CASCADE');

$dosenId  = '11111111-1111-4111-8111-111111111111';
$mhs1Id   = '22222222-2222-4222-8222-222222222222';
$mhs2Id   = '33333333-3333-4333-8333-333333333333';
$otherId  = '44444444-4444-4444-8444-444444444444';
$classId  = 'aaaa1111-1111-4111-8111-111111111111';
$teamId   = 'aaaa2222-2222-4222-8222-222222222222';
$otherTeam = 'bbbb2222-2222-4222-8222-222222222222';
$taskId   = 'aaaa3333-3333-4333-8333-333333333333';
$otherTask = 'bbbb3333-3333-4333-8333-333333333333';

$pw = password_hash('testpass123', PASSWORD_BCRYPT);
$uStmt = $pdo->prepare("INSERT INTO public.users (id, nim_nip, name, email, password_hash, role) VALUES (CAST(:id AS UUID), :nim, :name, :email, :pw, :role)");
$uStmt->execute(['id' => $dosenId, 'nim' => 'D1', 'name' => 'Dosen', 'email' => 'd@test.local', 'pw' => $pw, 'role' => 'dosen']);
$uStmt->execute(['id' => $mhs1Id,  'nim' => 'M1', 'name' => 'Mhs 1', 'email' => 'm1@test.local', 'pw' => $pw, 'role' => 'mahasiswa']);
$uStmt->execute(['id' => $mhs2Id,  'nim' => 'M2', 'name' => 'Mhs 2', 'email' => 'm2@test.local', 'pw' => $pw, 'role' => 'mahasiswa']);
$uStmt->execute(['id' => $otherId, 'nim' => 'M3', 'name' => 'Other', 'email' => 'o@test.local', 'pw' => $pw, 'role' => 'mahasiswa']);

$pdo->prepare("INSERT INTO public.groups (id, name, description, group_type, invite_code, created_by) VALUES (CAST(:id AS UUID), 'Class', 'D', 'class', 'CLS1', CAST(:cb AS UUID))")
    ->execute(['id' => $classId, 'cb' => $dosenId]);
$pdo->prepare("INSERT INTO public.groups (id, name, description, group_type, invite_code, parent_group_id, created_by) VALUES (CAST(:id AS UUID), 'Team 1', 'D', 'team', 'TIM1', CAST(:pid AS UUID), CAST(:cb AS UUID))")
    ->execute(['id' => $teamId, 'pid' => $classId, 'cb' => $dosenId]);
$pdo->prepare("INSERT INTO public.groups (id, name, description, group_type, invite_code, parent_group_id, created_by) VALUES (CAST(:id AS UUID), 'Team 2', 'D', 'team', 'TIM2', CAST(:pid AS UUID), CAST(:cb AS UUID))")
    ->execute(['id' => $otherTeam, 'pid' => $classId, 'cb' => $dosenId]);

$gmStmt = $pdo->prepare("INSERT INTO public.group_members (group_id, user_id, role_in_group) VALUES (CAST(:g AS UUID), CAST(:u AS UUID), :r)");
foreach ([
    [$classId, $mhs1Id, 'anggota'],
    [$classId, $mhs2Id, 'anggota'],
    [$classId, $otherId, 'anggota'],
    [$teamId,  $mhs1Id, 'ketua'],
    [$teamId,  $mhs2Id, 'anggota'],
    [$otherTeam, $otherId, 'ketua'],
] as $gm) {
    $gmStmt->execute(['g' => $gm[0], 'u' => $gm[1], 'r' => $gm[2]]);
}

$pdo->prepare("INSERT INTO public.tasks (id, group_id, title, task_type, external_resource_id, sync_state, weight, status) VALUES (CAST(:id AS UUID), CAST(:g AS UUID), 'GitHub Task', 'github', 'acme/fairshare-app', CAST('{\"google_marker\":\"untouched\"}' AS JSONB), 2, 'in_progress')")
    ->execute(['id' => $taskId, 'g' => $teamId]);
$pdo->prepare("INSERT INTO public.tasks (id, group_id, title, task_type, external_resource_id, weight, status) VALUES (CAST(:id AS UUID), CAST(:g AS UUID), 'Other Task', 'github', 'acme/other-repo', 1, 'in_progress')")
    ->execute(['id' => $otherTask, 'g' => $otherTeam]);

// Link Mhs 1 GitHub numeric ID 1001; leave Mhs 2 unlinked
fs_github_link_identity($pdo, $mhs1Id, ['github_user_id' => '1001', 'github_login' => 'mhs1-dev']);

// Create installation & repository mapping
$instUuid = fs_github_upsert_installation($pdo, [
    'id' => 777001,
    'account' => ['type' => 'Organization', 'id' => 888001, 'login' => 'acme'],
    'repository_selection' => 'all',
], 'active', $mhs1Id);

$repoUuid = fs_github_upsert_repository($pdo, $taskId, $instUuid, [
    'id' => 555001,
    'full_name' => 'acme/fairshare-app',
    'private' => false,
    'owner' => ['id' => 888001, 'login' => 'acme'],
], 'active');

// Pre-set last_successful_sync_at to verify backfill does not alter it
$initialLastSync = '2026-12-10 00:00:00+00';
$pdo->prepare("UPDATE public.github_sync_state SET last_successful_sync_at = CAST(:ts AS TIMESTAMPTZ) WHERE repository_id = CAST(:rid AS UUID)")
    ->execute(['ts' => $initialLastSync, 'rid' => $repoUuid]);
$savedLastSyncBefore = (string) $pdo->query("SELECT last_successful_sync_at::text FROM public.github_sync_state WHERE repository_id = '{$repoUuid}'")->fetchColumn();

$mkCommit = static fn(string $sha, string $date, ?int $authorId, string $msg = 'feat: work'): array => [
    'sha' => $sha,
    'commit' => [
        'author' => ['date' => $date],
        'committer' => ['date' => $date],
        'message' => $msg,
    ],
    'author' => $authorId !== null ? ['id' => $authorId] : null,
];

$mkTransport = static function (callable $commitsHandler, array $detailsMap = []): callable {
    return static function (string $method, string $url, array $payload, array $headers) use ($commitsHandler, $detailsMap): array {
        if ($method === 'POST' && str_contains($url, '/access_tokens')) {
            return ['status' => 201, 'headers' => [], 'body' => ['token' => 'ghs_mock_token', 'expires_at' => '2099-01-01T00:00:00Z']];
        }
        if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+/commits\?#', $url)) {
            return $commitsHandler($url);
        }
        if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+/commits/([0-9a-f]+)$#i', $url, $m)) {
            $sha = strtolower($m[1]);
            if (isset($detailsMap[$sha])) {
                return ['status' => 200, 'headers' => [], 'body' => $detailsMap[$sha]];
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => [
                    'files' => [
                        ['filename' => 'src/core.php', 'additions' => 15, 'deletions' => 2, 'patch' => "@@ -1,2 +1,15 @@\n+return true;\n"],
                    ],
                ],
            ];
        }
        return ['status' => 404, 'headers' => [], 'body' => ['message' => 'Not found']];
    };
};

$sha1 = str_repeat('1', 40);
$sha2 = str_repeat('2', 40);
$sha3 = str_repeat('3', 40);

// =========================================================================
// A. PERSISTENCE, RESUME FROM DB, LOCKING, AND SCHEMA CHECK (MIGRATION 010)
// =========================================================================
$hasBackfillCol = fs_github_backfill_state_available($pdo);
$check('A0. Migration 010: public.github_sync_state.backfill_state column exists', $hasBackfillCol);

// Page 1 succeeds -> cursor persisted in PostgreSQL
$p1 = fs_github_backfill_task(
    $taskId,
    '2026-12-01T00:00:00Z',
    '2026-12-05T00:00:00Z',
    1,
    25,
    $pdo,
    $mkTransport(static fn(): array => [
        'status' => 200,
        'headers' => ['Link: <https://api.github.com/repos/acme/fairshare-app/commits?page=2>; rel="next"'],
        'body' => [$mkCommit($sha1, '2026-12-01T10:00:00Z', 1001)],
    ]),
    'start'
);
$persisted1 = fs_github_get_backfill_state($pdo, $taskId);
$check(
    'A1. Page 1 backfill persists cursor in PostgreSQL (status=has_more, next_page=2, run_id set, no secrets)',
    $p1['status'] === 'has_more'
    && is_array($persisted1)
    && ($persisted1['status'] ?? '') === 'has_more'
    && (int) ($persisted1['next_page'] ?? 0) === 2
    && ($persisted1['run_id'] ?? '') === ($p1['run_id'] ?? '')
    && !isset($persisted1['token'])
);

// Page 2 fails (HTTP 500) -> lock released, cursor next_page stays 2 (does NOT advance!)
$p2Failed = false;
try {
    fs_github_backfill_task(
        $taskId,
        null,
        null,
        99, // ignored in resume mode
        25,
        $pdo,
        $mkTransport(static fn(): array => ['status' => 500, 'headers' => [], 'body' => ['message' => 'Internal Error']]),
        'resume'
    );
} catch (RuntimeException) {
    $p2Failed = true;
}
$syncRowAfterFail = $pdo->query("SELECT sync_status, sync_lock_token, error_code, last_successful_sync_at::text AS last_sync, backfill_state::text AS bs FROM public.github_sync_state WHERE repository_id = '{$repoUuid}'")->fetch(PDO::FETCH_ASSOC);
$bsAfterFail = json_decode((string) $syncRowAfterFail['bs'], true);
$check(
    'A2. Page 2 failure releases lock, keeps next_page=2, sets status=error, preserves last_successful_sync_at',
    $p2Failed
    && $syncRowAfterFail['sync_status'] === 'error'
    && $syncRowAfterFail['sync_lock_token'] === null
    && (int) ($bsAfterFail['next_page'] ?? 0) === 2
    && (int) ($bsAfterFail['pages_completed'] ?? -1) === 1
    && $syncRowAfterFail['last_sync'] === $savedLastSyncBefore
);

// Simulate service restart using a brand new PDO connection -> resume from DB cursor!
$freshPdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE'), getenv('DB_SSLMODE')),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
$p2Resume = fs_github_backfill_task(
    $taskId,
    null,
    null,
    999, // ignored in resume mode
    25,
    $freshPdo,
    $mkTransport(static fn(): array => [
        'status' => 200,
        'headers' => [],
        'body' => [$mkCommit($sha2, '2026-12-02T10:00:00Z', 1001)],
    ]),
    'resume',
    (string) $p1['run_id']
);
$cntAfterResume = (int) $freshPdo->query("SELECT COUNT(*) FROM public.telemetry_logs WHERE task_id = '{$taskId}'")->fetchColumn();
$lastSyncAfterBackfill = (string) $freshPdo->query("SELECT last_successful_sync_at::text FROM public.github_sync_state WHERE repository_id = '{$repoUuid}'")->fetchColumn();
$taskSyncStateAfter = (string) $freshPdo->query("SELECT sync_state::text FROM public.tasks WHERE id = '{$taskId}'")->fetchColumn();
$persistedDone = fs_github_get_backfill_state($freshPdo, $taskId);
$check(
    'A3-A5. Resume after simulated restart reads DB cursor, completes (status=completed, next_page=null), preserves last_successful_sync_at & tasks.sync_state',
    $p2Resume['status'] === 'completed'
    && $p2Resume['inserted'] === 1
    && $cntAfterResume === 2
    && ($persistedDone['status'] ?? '') === 'completed'
    && $persistedDone['next_page'] === null
    && $lastSyncAfterBackfill === $savedLastSyncBefore
    && str_contains($taskSyncStateAfter, 'untouched')
);

// Concurrent lock test
$manualLock = '99999999-9999-4999-8999-999999999999';
$acquired = fs_github_acquire_sync_lock($pdo, $repoUuid, $manualLock, 300);
$concurrentBlocked = false;
try {
    fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => ['status' => 200, 'headers' => [], 'body' => []]));
} catch (RuntimeException) {
    $concurrentBlocked = true;
}
fs_github_release_sync_lock($pdo, $repoUuid, $manualLock, 'synced', null, null, false, null);
$check('A6-A7. Concurrent request blocked while sync lock is held and lock can be released', $acquired && $concurrentBlocked);

// Incremental sync after backfill still works
$incRes = fs_github_sync_task($taskId, $pdo, $mkTransport(static fn(): array => [
    'status' => 200,
    'headers' => [],
    'body' => [$mkCommit($sha3, '2026-12-10T12:00:00Z', 1001)],
]));
$check('A9. Incremental sync after backfill works and inserts new commit', $incRes['status'] === 'synced' && $incRes['inserted'] === 1);

// =========================================================================
// B. DUPLICATE & CROSS-SOURCE IDEMPOTENCY (WEBHOOK <-> BACKFILL)
// =========================================================================
$shaWhFirst = str_repeat('a', 40);
$whRes1 = fs_github_handle_webhook_event($pdo, 'push', [
    'installation' => ['id' => 777001],
    'repository' => ['id' => 555001, 'full_name' => 'acme/fairshare-app'],
    'commits' => [
        ['id' => $shaWhFirst, 'timestamp' => '2026-12-03T10:00:00Z', 'message' => 'wh first', 'author' => ['id' => 1001]],
    ],
], 'deliv-1', $mkTransport(static fn(): array => ['status' => 200, 'headers' => [], 'body' => []]));
$v1Before = $pdo->query("SELECT raw_delta, filtered_delta, metadata->>'validation_status' AS st FROM public.telemetry_logs WHERE external_id = 'github:commit:{$shaWhFirst}'")->fetch(PDO::FETCH_ASSOC);

$bfAfterWh = fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => [
    'status' => 200,
    'headers' => [],
    'body' => [$mkCommit($shaWhFirst, '2026-12-03T10:00:00Z', 1001)],
]));
$v1After = $pdo->query("SELECT COUNT(*) AS cnt, MAX(raw_delta) AS rd, MAX(filtered_delta) AS fd, MAX(metadata->>'validation_status') AS st FROM public.telemetry_logs WHERE external_id = 'github:commit:{$shaWhFirst}'")->fetch(PDO::FETCH_ASSOC);
$check(
    'B1. Webhook -> Backfill same SHA produces 1 row, skipped_duplicates=1, V1 unchanged',
    $whRes1['inserted'] === 1 && $bfAfterWh['inserted'] === 0 && $bfAfterWh['skipped_duplicates'] === 1
    && (int) $v1After['cnt'] === 1 && (float) $v1After['rd'] === (float) $v1Before['raw_delta'] && $v1After['st'] === $v1Before['st']
);

// Reverse: Backfill ($sha1 already inserted) -> Webhook same SHA
$whAfterBf = fs_github_handle_webhook_event($pdo, 'push', [
    'installation' => ['id' => 777001],
    'repository' => ['id' => 555001, 'full_name' => 'acme/fairshare-app'],
    'commits' => [
        ['id' => $sha1, 'timestamp' => '2026-12-01T10:00:00Z', 'message' => 'dup from wh', 'author' => ['id' => 1001]],
    ],
], 'deliv-2', $mkTransport(static fn(): array => ['status' => 200, 'headers' => [], 'body' => []]));
$cntSha1 = (int) $pdo->query("SELECT COUNT(*) FROM public.telemetry_logs WHERE external_id = 'github:commit:{$sha1}'")->fetchColumn();
$check('B2. Backfill -> Webhook same SHA produces 0 new inserts, skipped_duplicates=1, 1 row total', $whAfterBf['inserted'] === 0 && $whAfterBf['skipped_duplicates'] === 1 && $cntSha1 === 1);

// =========================================================================
// C. V2 ENRICHMENT SAFETY & V1 INVARIANCE
// =========================================================================
$shaV2Cons  = str_repeat('4', 40);
$shaV2Rej   = str_repeat('5', 40);
$shaV2Pend  = str_repeat('6', 40);
$shaLegacy  = str_repeat('7', 40);

$insDirect = $pdo->prepare("INSERT INTO public.telemetry_logs (task_id, group_id, user_id, source, external_id, activity_timestamp, raw_delta, filtered_delta, metadata) VALUES (CAST(:t AS UUID), CAST(:g AS UUID), CAST(:u AS UUID), 'github', :ext, :ts, 1.0, :fd, CAST(:m AS JSONB))");
$insDirect->execute([
    't' => $taskId, 'g' => $teamId, 'u' => $mhs1Id, 'ext' => 'github:commit:' . $shaV2Cons,
    'ts' => '2026-12-04 10:00:00', 'fd' => 1.0,
    'm' => json_encode(['validation_status' => 'valid', 'validation_reason' => null, '_fairshare_validation_v2' => ['version' => 2, 'shadow_status' => 'consolidated', 'shadow_weight' => 0.0]]),
]);
$insDirect->execute([
    't' => $taskId, 'g' => $teamId, 'u' => $mhs1Id, 'ext' => 'github:commit:' . $shaV2Rej,
    'ts' => '2026-12-04 10:01:00', 'fd' => 1.0,
    'm' => json_encode(['validation_status' => 'valid', 'validation_reason' => null, '_fairshare_validation_v2' => ['version' => 2, 'shadow_status' => 'rejected', 'shadow_weight' => 0.0]]),
]);
$insDirect->execute([
    't' => $taskId, 'g' => $teamId, 'u' => $mhs1Id, 'ext' => 'github:commit:' . $shaV2Pend,
    'ts' => '2026-12-04 10:02:00', 'fd' => 1.0,
    'm' => json_encode(['validation_status' => 'valid', 'validation_reason' => null, '_fairshare_validation_v2' => ['version' => 2, 'shadow_status' => 'pending', 'shadow_weight' => null]]),
]);
$insDirect->execute([
    't' => $taskId, 'g' => $teamId, 'u' => $mhs1Id, 'ext' => 'github:commit:' . $shaLegacy,
    'ts' => '2026-12-04 10:03:00', 'fd' => 1.0,
    'm' => json_encode(['validation_status' => 'valid', 'validation_reason' => null]),
]);

$snapshotBefore = $pdo->query("SELECT external_id, task_id::text, group_id::text, user_id::text, source, activity_timestamp::text, raw_delta, filtered_delta, metadata->>'validation_status' AS vs, metadata->>'validation_reason' AS vr FROM public.telemetry_logs WHERE external_id IN ('github:commit:{$shaV2Cons}','github:commit:{$shaV2Rej}','github:commit:{$shaV2Pend}','github:commit:{$shaLegacy}') ORDER BY external_id")->fetchAll(PDO::FETCH_ASSOC);

$detailCalledShas = [];
$enrichTransport = static function (string $method, string $url, array $payload, array $headers) use (&$detailCalledShas, $mkCommit, $sha1, $shaV2Cons, $shaV2Rej, $shaV2Pend, $shaLegacy): array {
    if ($method === 'POST' && str_contains($url, '/access_tokens')) {
        return ['status' => 201, 'headers' => [], 'body' => ['token' => 'ghs_tok', 'expires_at' => '2099-01-01T00:00:00Z']];
    }
    if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+/commits\?#', $url)) {
        return [
            'status' => 200,
            'headers' => [],
            'body' => [
                $mkCommit($sha1, '2026-12-01T10:00:00Z', 1001),
                $mkCommit($shaV2Cons, '2026-12-04T10:00:00Z', 1001),
                $mkCommit($shaV2Rej, '2026-12-04T10:01:00Z', 1001),
                $mkCommit($shaV2Pend, '2026-12-04T10:02:00Z', 1001),
                $mkCommit($shaLegacy, '2026-12-04T10:03:00Z', 1001),
            ],
        ];
    }
    if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+/commits/([0-9a-f]+)$#i', $url, $m)) {
        $detailCalledShas[] = strtolower($m[1]);
        return [
            'status' => 200,
            'headers' => [],
            'body' => ['files' => [['filename' => 'src/feature.php', 'additions' => 10, 'deletions' => 1, 'patch' => "@@ -1 +1,10 @@\n+code\n"]]],
        ];
    }
    return ['status' => 404, 'headers' => [], 'body' => []];
};

$enrichRes = fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $enrichTransport);
$snapshotAfter = $pdo->query("SELECT external_id, task_id::text, group_id::text, user_id::text, source, activity_timestamp::text, raw_delta, filtered_delta, metadata->>'validation_status' AS vs, metadata->>'validation_reason' AS vr FROM public.telemetry_logs WHERE external_id IN ('github:commit:{$shaV2Cons}','github:commit:{$shaV2Rej}','github:commit:{$shaV2Pend}','github:commit:{$shaLegacy}') ORDER BY external_id")->fetchAll(PDO::FETCH_ASSOC);

$pendAfterV2 = json_decode((string) $pdo->query("SELECT metadata->>'_fairshare_validation_v2' FROM public.telemetry_logs WHERE external_id = 'github:commit:{$shaV2Pend}'")->fetchColumn(), true);
$legacyAfterV2 = json_decode((string) $pdo->query("SELECT metadata->>'_fairshare_validation_v2' FROM public.telemetry_logs WHERE external_id = 'github:commit:{$shaLegacy}'")->fetchColumn(), true);

$check(
    'C1-C2. Complete V2 (valid/consolidated/rejected) skip detail fetch; pending & legacy are enriched',
    !in_array($sha1, $detailCalledShas, true)
    && !in_array($shaV2Cons, $detailCalledShas, true)
    && !in_array($shaV2Rej, $detailCalledShas, true)
    && in_array($shaV2Pend, $detailCalledShas, true)
    && in_array($shaLegacy, $detailCalledShas, true)
    && $enrichRes['enriched_v2'] === 2
    && ($pendAfterV2['shadow_status'] ?? '') === 'valid'
    && ($legacyAfterV2['shadow_status'] ?? '') === 'valid'
);
$check('C3. All 10 WEI V1 fields remain 100% identical before and after enrichment', $snapshotBefore === $snapshotAfter);

// =========================================================================
// D. IDENTITY & SECURITY
// =========================================================================
$shaUnlinked = str_repeat('8', 40);
$shaBot      = str_repeat('9', 40);
$shaNoId     = str_repeat('0', 40);

$idRes = fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => [
    'status' => 200,
    'headers' => [],
    'body' => [
        $mkCommit($shaUnlinked, '2026-12-04T11:00:00Z', 2002),
        $mkCommit($shaBot, '2026-12-04T11:05:00Z', 999999999, 'chore(deps): bot'),
        $mkCommit($shaNoId, '2026-12-04T11:10:00Z', null, 'commit without numeric id'),
    ],
]));
$unattrRows = $pdo->query("SELECT external_id, user_id, filtered_delta, metadata->>'validation_status' AS vs FROM public.telemetry_logs WHERE external_id IN ('github:commit:{$shaUnlinked}','github:commit:{$shaBot}','github:commit:{$shaNoId}')")->fetchAll(PDO::FETCH_ASSOC);
$allUnattributed = count($unattrRows) === 3;
foreach ($unattrRows as $ur) {
    if ($ur['user_id'] !== null || (float) $ur['filtered_delta'] !== 0.0 || $ur['vs'] !== 'unattributed') {
        $allUnattributed = false;
    }
}
$check('D1. Unlinked author, bot, and null numeric ID remain unattributed with filtered_delta=0.0', $idRes['unattributed'] === 3 && $allUnattributed);

// Unauthorized task access & wrong repo mapping
$mhs1User = ['id' => $mhs1Id, 'role' => 'mahasiswa'];
$otherTaskRow = sa_task_by_id($otherTask);
$check('D2. User cannot access task outside their group via sa_can_access_task()', $otherTaskRow !== null && sa_can_access_task($otherTaskRow, $mhs1User) === false);

$wrongRepoWh = fs_github_handle_webhook_event($pdo, 'push', [
    'installation' => ['id' => 777001],
    'repository' => ['id' => 555001, 'full_name' => 'acme/wrong-repo'],
    'commits' => [['id' => str_repeat('c', 40), 'timestamp' => '2026-12-04T12:00:00Z', 'message' => 'x', 'author' => ['id' => 1001]]],
], 'deliv-wrong');
$check('D3. Mismatched repository full_name is ignored', ($wrongRepoWh['ignored'] ?? false) === true);

// Access lost repository rejected
$pdo->exec("UPDATE public.github_repositories SET status = 'access_lost' WHERE id = '{$repoUuid}'");
$accessLostBlocked = false;
try {
    fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => ['status' => 200, 'headers' => [], 'body' => []]));
} catch (RuntimeException) {
    $accessLostBlocked = true;
}
$pdo->exec("UPDATE public.github_repositories SET status = 'active' WHERE id = '{$repoUuid}'");
$check('D4. Repository without active installation/access is rejected', $accessLostBlocked);

// =========================================================================
// E. RATE LIMIT & RECOVERY
// =========================================================================
$lastSyncBefore403 = (string) $pdo->query("SELECT last_successful_sync_at::text FROM public.github_sync_state WHERE repository_id = '{$repoUuid}'")->fetchColumn();
$rl403 = fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => [
    'status' => 403,
    'headers' => ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) (time() + 90)],
    'body' => ['message' => 'API rate limit exceeded'],
]));
$stateAfter403 = $pdo->query("SELECT sync_status, error_code, retry_after, last_successful_sync_at::text AS last_sync FROM public.github_sync_state WHERE repository_id = '{$repoUuid}'")->fetch(PDO::FETCH_ASSOC);
$check(
    'E1. HTTP 403 primary rate limit sets sync_status=error, error_code=RATE_LIMITED, retry_after, and preserves last_successful_sync_at',
    $rl403['status'] === 'rate_limited'
    && $stateAfter403['error_code'] === 'RATE_LIMITED'
    && !empty($stateAfter403['retry_after'])
    && $stateAfter403['last_sync'] === $lastSyncBefore403
);

// HTTP 403 permission denied (not rate limit) throws RuntimeException
$permDeniedThrown = false;
try {
    fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => [
        'status' => 403,
        'headers' => ['X-RateLimit-Remaining' => '4999'],
        'body' => ['message' => 'Resource not accessible by integration'],
    ]));
} catch (RuntimeException $e) {
    $permDeniedThrown = !($e instanceof FsGitHubRateLimitException);
}
$check('E2. HTTP 403 permission denied is NOT misclassified as rate limit', $permDeniedThrown);

// HTTP 429 secondary rate limit + subsequent recovery
$rl429 = fs_github_backfill_task($taskId, '2026-12-01T00:00:00Z', '2026-12-05T00:00:00Z', 1, 25, $pdo, $mkTransport(static fn(): array => [
    'status' => 429,
    'headers' => ['Retry-After' => '30'],
    'body' => ['message' => 'secondary rate limit'],
]));
$earlyResumeBlocked = false;
try {
    fs_github_backfill_task($taskId, null, null, 1, 25, $pdo, $mkTransport(static fn(): array => ['status' => 200, 'headers' => [], 'body' => []]), 'resume');
} catch (FsGitHubRateLimitException) {
    $earlyResumeBlocked = true;
}
// Clear retry_after window in DB to simulate retry window elapsed
$pdo->exec("UPDATE public.github_sync_state SET retry_after = CURRENT_TIMESTAMP - INTERVAL '5 seconds', backfill_state = jsonb_set(backfill_state, '{retry_after_at}', 'null'::jsonb) WHERE repository_id = '{$repoUuid}'");
$shaRecovered = str_repeat('e', 40);
$recovered = fs_github_backfill_task($taskId, null, null, 1, 25, $pdo, $mkTransport(static fn(): array => [
    'status' => 200,
    'headers' => [],
    'body' => [$mkCommit($shaRecovered, '2026-12-04T15:00:00Z', 1001)],
]), 'resume');
$check(
    'E3. HTTP 429 blocks early resume before retry_after_at and recovers cleanly via resume once elapsed',
    $rl429['status'] === 'rate_limited' && $rl429['retry_after_seconds'] === 30
    && $earlyResumeBlocked
    && $recovered['status'] === 'completed' && $recovered['inserted'] === 1
);

echo "\nSTAGE 2 SUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
