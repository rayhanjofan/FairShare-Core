<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/integrations/github/github_service.php';
require_once dirname(__DIR__) . '/includes/telemetry_validator.php';
require_once dirname(__DIR__) . '/includes/contribution_engine.php';

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
};

// 1. JWT generation (RS256 with ephemeral test key)
$opensslConfigArgs = [];
foreach ([
    'C:/xampp/php/extras/openssl/openssl.cnf',
    'C:/xampp/apache/conf/openssl.cnf',
    '/etc/ssl/openssl.cnf',
] as $candidateCnf) {
    if ($candidateCnf !== '' && is_file($candidateCnf)) {
        $opensslConfigArgs['config'] = $candidateCnf;
        break;
    }
}
$keyRes = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
] + $opensslConfigArgs);
$privatePem = '';
$jwtOk = false;
if ($keyRes !== false && openssl_pkey_export($keyRes, $privatePem, null, $opensslConfigArgs)) {
    $details = openssl_pkey_get_details($keyRes);
    $publicPem = is_array($details) ? (string) ($details['key'] ?? '') : '';
    $jwt = fs_github_app_jwt('123456', $privatePem, 1700000000);
    $parts = explode('.', $jwt);
    if (count($parts) === 3 && $publicPem !== '') {
        $sig = base64_decode(strtr($parts[2], '-_', '+/'), true);
        $verified = is_string($sig) && openssl_verify($parts[0] . '.' . $parts[1], $sig, $publicPem, OPENSSL_ALGO_SHA256) === 1;
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $jwtOk = $verified
            && ($payload['iss'] ?? '') === '123456'
            && ($payload['iat'] ?? 0) === 1699999940
            && ($payload['exp'] ?? 0) === 1700000540;
    }
}
$check('1. JWT generation produces verifiable RS256 token', $jwtOk);

// 2. Installation access token flow with HTTP mock + expiry helper
$tokenMockCalled = false;
$tokenRes = fs_github_create_installation_token(
    998877,
    ['app_id' => '123456', 'private_key' => $privatePem],
    static function (string $method, string $url, array $payload, array $headers) use (&$tokenMockCalled): array {
        $tokenMockCalled = ($method === 'POST' && str_ends_with($url, '/app/installations/998877/access_tokens'));
        return [
            'status' => 201,
            'body' => ['token' => 'ghs_mock_installation_token', 'expires_at' => '2026-12-03T10:00:00Z'],
        ];
    },
    1700000000
);
$check(
    '2. Installation access token flow with HTTP mock and expiry check',
    $tokenMockCalled
    && $tokenRes['token'] === 'ghs_mock_installation_token'
    && fs_github_token_expired('2026-12-03T10:00:00Z', strtotime('2026-12-03T09:59:30Z'))
    && !fs_github_token_expired('2026-12-03T10:00:00Z', strtotime('2026-12-03T09:00:00Z'))
);

// 3. Webhook signature valid
$sampleBody = '{"action":"created","installation":{"id":101}}';
$sampleSecret = 'test-webhook-secret-value';
$validSig = 'sha256=' . hash_hmac('sha256', $sampleBody, $sampleSecret);
$check('3. Webhook signature valid accepted via hash_equals', fs_github_verify_webhook_signature($sampleBody, $validSig, $sampleSecret));

// 4. Webhook signature invalid
$check(
    '4. Webhook signature invalid or malformed rejected',
    !fs_github_verify_webhook_signature($sampleBody, 'sha256=deadbeef', $sampleSecret)
    && !fs_github_verify_webhook_signature($sampleBody, 'invalid-format', $sampleSecret)
);

// 5. Missing webhook secret
$webhookSrc = (string) file_get_contents(dirname(__DIR__) . '/integrations/github/webhook.php');
$check(
    '5. Missing webhook secret fails closed',
    !fs_github_verify_webhook_signature($sampleBody, $validSig, '')
    && str_contains($webhookSrc, 'fs_github_webhook_secret()')
    && str_contains($webhookSrc, 'http_response_code(403)')
);

// Lightweight in-memory PDO/Statement double for webhook & sync unit tests
final class FsTestMockStmt
{
    private array $rows;
    private int $affected;
    public function __construct(array $rows = [], int $affected = 1)
    {
        $this->rows = $rows;
        $this->affected = $affected;
    }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT): mixed { return $this->rows[0] ?? false; }
    public function fetchColumn(int $column = 0): mixed
    {
        if (!isset($this->rows[0])) {
            return false;
        }
        $vals = array_values($this->rows[0]);
        return $vals[$column] ?? false;
    }
    public function rowCount(): int { return $this->affected; }
}

final class FsTestMockPdo extends PDO
{
    public array $queries = [];
    /** @var callable */
    private $handler;
    public function __construct(callable $handler) { $this->handler = $handler; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        $res = ($this->handler)($query);
        // Wrap in anonymous PDOStatement-compatible proxy via eval-free object? Use PDOStatement subclass or Closure?
        // PDO::prepare requires PDOStatement|false return type; use FsTestMockPdoStatement below.
        return $res;
    }
}

final class FsTestMockPdoStatement extends PDOStatement
{
    private array $rows;
    private int $affected;
    /** @var ?callable */
    private $onExecute;
    public function __construct(array $rows = [], int $affected = 1, ?callable $onExecute = null)
    {
        $this->rows = $rows;
        $this->affected = $affected;
        $this->onExecute = $onExecute;
    }
    public function execute(?array $params = null): bool
    {
        if ($this->onExecute !== null) {
            ($this->onExecute)($params ?? []);
        }
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[0] ?? false;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        if (!isset($this->rows[0])) {
            return false;
        }
        $vals = array_values($this->rows[0]);
        return $vals[$column] ?? false;
    }
    public function rowCount(): int { return $this->affected; }
}

$instUuid = '11111111-1111-4111-8111-111111111111';
$taskUuid = '22222222-2222-4222-8222-222222222222';
$groupUuid = '33333333-3333-4333-8333-333333333333';
$classUuid = '44444444-4444-4444-8444-444444444444';
$userUuid = '55555555-5555-4555-8555-555555555555';
$repoUuid = '66666666-6666-4666-8666-666666666666';

// 6. Installation created/deleted
$instEventsLog = [];
$instPdo = new FsTestMockPdo(static function (string $sql) use (&$instEventsLog, $instUuid): PDOStatement {
    if (str_contains($sql, 'INSERT INTO public.github_app_installations')) {
        return new FsTestMockPdoStatement([['id' => $instUuid]], 1, static function (array $p) use (&$instEventsLog): void {
            $instEventsLog[] = ['op' => 'upsert_inst', 'status' => $p['status'] ?? ''];
        });
    }
    if (str_contains($sql, 'UPDATE public.github_repositories SET status = \'access_lost\'')) {
        return new FsTestMockPdoStatement([], 1, static function () use (&$instEventsLog): void {
            $instEventsLog[] = ['op' => 'access_lost'];
        });
    }
    return new FsTestMockPdoStatement([], 0);
});
$instPayload = [
    'id' => 777,
    'account' => ['type' => 'Organization', 'id' => 888, 'login' => 'fairshare-org'],
    'permissions' => ['contents' => 'read'],
];
$resCreated = fs_github_handle_webhook_event($instPdo, 'installation', ['action' => 'created', 'installation' => $instPayload]);
$resDeleted = fs_github_handle_webhook_event($instPdo, 'installation', ['action' => 'deleted', 'installation' => $instPayload]);
$check(
    '6. Installation created and deleted update status without deleting telemetry',
    ($resCreated['status'] ?? '') === 'active'
    && ($resDeleted['status'] ?? '') === 'uninstalled'
    && count(array_filter($instEventsLog, static fn($e) => $e['op'] === 'access_lost')) === 1
    && count(array_filter($instPdo->queries, static fn($q) => stripos($q, 'DELETE FROM public.telemetry_logs') !== false)) === 0
);

// 7. Repository added/removed
$repoOps = [];
$repoPdo = new FsTestMockPdo(static function (string $sql) use (&$repoOps, $instUuid, $taskUuid, $repoUuid): PDOStatement {
    if (str_contains($sql, 'INSERT INTO public.github_app_installations')) {
        return new FsTestMockPdoStatement([['id' => $instUuid]], 1);
    }
    if (str_contains($sql, 'FROM public.tasks')) {
        return new FsTestMockPdoStatement([['id' => $taskUuid]], 1);
    }
    if (str_contains($sql, 'INSERT INTO public.github_repositories')) {
        return new FsTestMockPdoStatement([['id' => $repoUuid]], 1, static function (array $p) use (&$repoOps): void {
            $repoOps[] = ['op' => 'add', 'status' => $p['status'] ?? ''];
        });
    }
    if (str_contains($sql, 'UPDATE public.github_repositories SET status = \'access_lost\'')) {
        return new FsTestMockPdoStatement([], 1, static function (array $p) use (&$repoOps): void {
            $repoOps[] = ['op' => 'remove', 'repo_id' => $p['repo_id'] ?? ''];
        });
    }
    return new FsTestMockPdoStatement([], 1);
});
$repoEventRes = fs_github_handle_webhook_event($repoPdo, 'installation_repositories', [
    'action' => 'added',
    'installation' => $instPayload,
    'repositories_added' => [['id' => 99901, 'full_name' => 'fairshare-org/app', 'private' => false, 'owner' => ['id' => 888]]],
    'repositories_removed' => [['id' => 99902, 'full_name' => 'fairshare-org/old']],
]);
$check(
    '7. Repository added and removed update github_repositories status',
    ($repoEventRes['added'] ?? 0) === 1
    && ($repoEventRes['removed'] ?? 0) === 1
    && $repoOps[0]['op'] === 'add'
    && $repoOps[1]['op'] === 'remove'
);

// 8, 9, 10, 11. Push ingestion, unknown author, duplicate delivery, duplicate commit WEI
$taskContext = [
    'task_id' => $taskUuid,
    'task_type' => 'github',
    'external_resource_id' => 'fairshare-org/app',
    'weight' => 1.0,
    'group_id' => $groupUuid,
    'group_type' => 'team',
    'parent_group_id' => $classUuid,
    'parent_class_type' => 'class',
    'member_ids' => [$userUuid],
];
$telemetryStore = [];
$inserter = static function (array $row) use (&$telemetryStore): int {
    $key = $row['task_id'] . '|github|' . $row['external_id'];
    if (isset($telemetryStore[$key])) {
        return 0; // Simulates ON CONFLICT (task_id, source, external_id) DO NOTHING
    }
    $telemetryStore[$key] = $row;
    return 1;
};
$authorResolver = static fn(string $gid): ?string => $gid === '424242' ? $userUuid : null;
$validator = static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx, null);

$validCommit = [
    'sha' => 'abcdef1234567890abcdef1234567890abcdef12',
    'timestamp' => gmdate('c', time() - 60),
    'author_github_id' => '424242',
];
$unknownCommit = [
    'sha' => '1111111234567890abcdef1234567890abcdef12',
    'timestamp' => gmdate('c', time() - 30),
    'author_github_id' => '999999', // Not linked in github_user_accounts
];
$firstRun = fs_github_ingest_commits([$validCommit, $unknownCommit], $taskContext, $authorResolver, $validator, $inserter, 'fairshare-org/app', 'deliv-1');
$secondRun = fs_github_ingest_commits([$validCommit], $taskContext, $authorResolver, $validator, $inserter, 'fairshare-org/app', 'deliv-2');

$validStored = $telemetryStore[$taskUuid . '|github|github:commit:' . $validCommit['sha']] ?? null;
$unknownStored = $telemetryStore[$taskUuid . '|github|github:commit:' . $unknownCommit['sha']] ?? null;

$check(
    '8. Push event ingestion validates verified GitHub author as valid telemetry',
    $firstRun['inserted'] === 2
    && $firstRun['valid'] === 1
    && $validStored !== null
    && $validStored['filtered_delta'] === 1.0
    && ($validStored['metadata']['validation_status'] ?? '') === 'valid'
);
$check(
    '9. Unknown author never receives valid contribution or pusher credit',
    $firstRun['unattributed'] === 1
    && $unknownStored !== null
    && $unknownStored['user_id'] === null
    && $unknownStored['filtered_delta'] === 0.0
    && ($unknownStored['metadata']['validation_status'] ?? '') === 'unattributed'
);
$check(
    '10. Duplicate delivery does not create duplicate telemetry rows',
    $secondRun['inserted'] === 0
    && $secondRun['skipped_duplicates'] === 1
    && count($telemetryStore) === 2
);

// 11. Duplicate commit does not double WEI
$groupRows = array_map(static fn(array $r): array => [
    'task_id' => $r['task_id'],
    'group_id' => $r['group_id'],
    'user_id' => $r['user_id'],
    'source' => 'github',
    'raw_delta' => $r['raw_delta'],
    'filtered_delta' => $r['filtered_delta'],
    'metadata' => $r['metadata'],
], array_values($telemetryStore));
$weiMembers = [['user_id' => $userUuid, 'name' => 'Mahasiswa Uji']];
$weiTasks = [['id' => $taskUuid, 'title' => 'Repo Task', 'task_type' => 'github', 'weight' => 1.0]];
$weiResult = fs_compute_wei_from_dataset(['id' => $groupUuid, 'name' => 'Tim Uji', 'group_type' => 'team'], $weiMembers, $weiTasks, $groupRows);
$memberWei = $weiResult['members'][strtolower($userUuid)] ?? [];
$check(
    '11. Duplicate commit does not double WEI score',
    $weiResult['has_sufficient_data'] === true
    && ($memberWei['valid_events_count'] ?? 0) === 1
    && abs(($memberWei['wei_percent'] ?? 0.0) - 100.0) < 0.0001
);

// 12. Task/repository mismatch rejected
$mismatchPdo = new FsTestMockPdo(static function (): PDOStatement {
    return new FsTestMockPdoStatement([[
        'task_id' => '22222222-2222-4222-8222-222222222222',
        'full_name' => 'fairshare-org/different-repo',
        'owner_login' => 'fairshare-org',
        'repository_name' => 'different-repo',
        'repo_status' => 'active',
        'installation_status' => 'active',
    ]], 1);
});
$mismatchRes = fs_github_handle_webhook_event($mismatchPdo, 'push', [
    'installation' => ['id' => 777],
    'repository' => ['id' => 99901, 'full_name' => 'fairshare-org/app'],
    'commits' => [['id' => $validCommit['sha'], 'timestamp' => $validCommit['timestamp']]],
]);
$check(
    '12. Task/repository mismatch is safely ignored without ingesting telemetry',
    ($mismatchRes['ignored'] ?? false) === true && ($mismatchRes['reason'] ?? '') === 'repository_not_linked_or_inactive'
);

// 13 & 14. Concurrent sync lock & failed sync releases lock
$lockState = ['locked' => false, 'released' => false, 'status' => 'pending'];
$syncPdo = new FsTestMockPdo(static function (string $sql) use (&$lockState, $repoUuid, $taskUuid, $groupUuid, $classUuid, $userUuid): PDOStatement {
    if (str_contains($sql, 'FROM public.github_repositories gr')) {
        return new FsTestMockPdoStatement([[
            'repository_uuid' => $repoUuid,
            'owner_login' => 'fairshare-org',
            'repository_name' => 'app',
            'full_name' => 'fairshare-org/app',
            'repo_status' => 'active',
            'sync_from' => '2026-12-01T00:00:00Z',
            'github_installation_id' => 777,
            'installation_status' => 'active',
            'last_successful_sync_at' => null,
            'overlap_window_seconds' => 86400,
        ]], 1);
    }
    if (str_contains($sql, 'FROM public.tasks t')) {
        return new FsTestMockPdoStatement([[
            'task_id' => $taskUuid,
            'task_type' => 'github',
            'external_resource_id' => 'fairshare-org/app',
            'weight' => 1.0,
            'group_id' => $groupUuid,
            'group_type' => 'team',
            'parent_group_id' => $classUuid,
            'parent_class_type' => 'class',
            'member_ids' => '{' . $userUuid . '}',
        ]], 1);
    }
    if (str_contains($sql, 'SET sync_lock_token = CAST(:lock_token AS UUID)')) {
        $acquired = !$lockState['locked'];
        if ($acquired) {
            $lockState['locked'] = true;
        }
        return new FsTestMockPdoStatement([], $acquired ? 1 : 0);
    }
    if (str_contains($sql, 'SET sync_lock_token = NULL')) {
        return new FsTestMockPdoStatement([], 1, static function (array $p) use (&$lockState): void {
            $lockState['locked'] = false;
            $lockState['released'] = true;
            $lockState['status'] = $p['status'] ?? '';
        });
    }
    return new FsTestMockPdoStatement([], 1);
});

$lockState['locked'] = true;
$concurrentBlocked = false;
try {
    fs_github_sync_task($taskUuid, $syncPdo);
} catch (RuntimeException $e) {
    $concurrentBlocked = str_contains($e->getMessage(), 'sedang berjalan');
}
$check('13. Concurrent sync lock blocks overlapping sync', $concurrentBlocked);

$lockState = ['locked' => false, 'released' => false, 'status' => 'pending'];
$failedReleased = false;
try {
    fs_github_sync_task($taskUuid, $syncPdo, static function (): array {
        throw new RuntimeException('Simulated GitHub API failure');
    });
} catch (RuntimeException $e) {
    $failedReleased = $lockState['released'] && !$lockState['locked'] && $lockState['status'] === 'error';
}
$check('14. Failed sync always releases lock and records error status', $failedReleased);

// 15. Google Integration has no regression
$googleInteg = [
    'provider' => 'google',
    'access_token_encrypted' => 'enc-access',
    'refresh_token_encrypted' => 'enc-refresh',
    'token_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
    'scopes' => 'https://www.googleapis.com/auth/drive.activity.readonly',
];
$githubOauthOnly = [
    'provider' => 'github',
    'access_token_encrypted' => 'x',
    'account_linked' => true,
    'app_installed' => false,
];
$check(
    '15. Google Integration active check unaffected while OAuth-only GitHub remains inactive',
    fs_is_integration_active($googleInteg) === true && fs_is_integration_active($githubOauthOnly) === false
);

// 16. Migration 007 runtime privilege checks
$mig007 = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/007_github_app_runtime_permissions.sql');
$mig007NoComments = preg_replace('/--[^\r\n]*/', '', $mig007) ?? '';
$check(
    '16. Migration 007 grants minimum SELECT/INSERT/UPDATE to fairshare_app without DELETE or browser access',
    str_contains($mig007NoComments, 'GRANT SELECT, INSERT, UPDATE ON TABLE public.github_app_installations TO fairshare_app;')
    && str_contains($mig007NoComments, 'GRANT SELECT, INSERT, UPDATE ON TABLE public.github_repositories TO fairshare_app;')
    && str_contains($mig007NoComments, 'GRANT SELECT, INSERT, UPDATE ON TABLE public.github_sync_state TO fairshare_app;')
    && preg_match('/\bGRANT\b[^;]*\bDELETE\b[^;]*github_/i', $mig007NoComments) === 0
    && preg_match('/\bGRANT\b[^;]*\b(anon|authenticated)\b/i', $mig007NoComments) === 0
    && str_contains($mig007NoComments, 'relrowsecurity')
    && str_contains($mig007NoComments, 'fairshare_app_backend_full_access')
);

// 17. Onboarding V2: App slug resolution & installation URL state lifecycle
putenv('GITHUB_APP_ID=987654');
putenv('GITHUB_APP_PRIVATE_KEY=' . $privatePem);
putenv('GITHUB_APP_SLUG');

$resolvedSlug = fs_github_resolve_app_slug(static function (string $method, string $url): array {
    if ($url === 'https://api.github.com/app') {
        return ['status' => 200, 'body' => ['slug' => 'fairshare-core-app']];
    }
    return ['status' => 404, 'body' => []];
});
$installSession = [];
$userA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$userB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$installFlow = fs_github_start_install($installSession, $userA, 1700000000, $resolvedSlug);
$check(
    '17. App slug resolved from GitHub API and installation URL uses secure state',
    $resolvedSlug === 'fairshare-core-app'
    && str_starts_with($installFlow['installation_url'], 'https://github.com/apps/fairshare-core-app/installations/new?state=')
    && isset($installSession['github_install_state']['state'])
);

// 18. Installation state validation: wrong, expired, replay, and cross-user rejected
$throwsOnboarding = static function (callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (Throwable) {
        return true;
    }
};
$badStateSess = $installSession;
$wrongStateRejected = $throwsOnboarding(function () use (&$badStateSess, $userA): void {
    fs_github_consume_install_state(['state' => 'wrong'], $badStateSess, $userA, 1700000010, true);
});
$replayAfterWrongRejected = $throwsOnboarding(function () use (&$badStateSess, $installFlow, $userA): void {
    fs_github_consume_install_state(['state' => $installFlow['state']], $badStateSess, $userA, 1700000010, true);
});
$expiredSess = $installSession;
$expiredStateRejected = $throwsOnboarding(function () use (&$expiredSess, $installFlow, $userA): void {
    fs_github_consume_install_state(['state' => $installFlow['state']], $expiredSess, $userA, 1700001000, true);
});
$wrongUserSess = $installSession;
$wrongUserRejected = $throwsOnboarding(function () use (&$wrongUserSess, $installFlow, $userB): void {
    fs_github_consume_install_state(['state' => $installFlow['state']], $wrongUserSess, $userB, 1700000010, true);
});
$check(
    '18. Installation state rejects wrong, replayed, expired, and cross-user attempts',
    $wrongStateRejected && $replayAfterWrongRejected && $expiredStateRejected && $wrongUserRejected
);

// 19-24. Setup verification, spoofed ID rejection, all vs selected, update, multi-user, and unauthorized repo rejection
final class FsOnboardingMockPdo extends PDO
{
    public array $accounts = [];
    public array $installations = [];
    public array $repositories = [];
    private int $seq = 0;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $db = $this;
        return new class($db, $query) extends PDOStatement {
            private FsOnboardingMockPdo $db;
            private string $sql;
            private array $rows = [];
            private int $pos = 0;
            public function __construct(FsOnboardingMockPdo $db, string $sql)
            {
                $this->db = $db;
                $this->sql = $sql;
            }
            public function execute(?array $params = null): bool
            {
                $p = $params ?? [];
                if (str_contains($this->sql, 'FROM public.github_user_accounts')) {
                    $uid = strtolower((string) ($p['uid'] ?? ''));
                    $acc = $this->db->accounts[$uid] ?? null;
                    $this->rows = $acc ? [$acc] : [];
                } elseif (str_contains($this->sql, 'INSERT INTO public.github_app_installations')) {
                    $gid = (string) $p['github_installation_id'];
                    $existing = $this->db->installations[$gid] ?? null;
                    $uuid = $existing['id'] ?? sprintf('99999999-9999-4999-8999-%012d', count($this->db->installations) + 1);
                    $perms = json_decode((string) $p['permissions'], true) ?: [];
                    if (!isset($perms['_fairshare']) && isset($existing['permissions']['_fairshare'])) {
                        $perms['_fairshare'] = $existing['permissions']['_fairshare'];
                    }
                    $this->db->installations[$gid] = [
                        'id' => $uuid,
                        'github_installation_id' => $gid,
                        'account_type' => $p['account_type'],
                        'account_github_id' => (string) $p['account_github_id'],
                        'account_login' => $p['account_login'],
                        'installed_by_user_id' => $p['installed_by_user_id'] ?? ($existing['installed_by_user_id'] ?? null),
                        'status' => $p['status'],
                        'permissions' => $perms,
                    ];
                    $this->rows = [['id' => $uuid]];
                } elseif (str_contains($this->sql, 'FROM public.github_app_installations') && str_contains($this->sql, 'installed_by_user_id')) {
                    $uid = strtolower((string) ($p['uid'] ?? ''));
                    $gid = (string) ($p['gid'] ?? '');
                    $out = [];
                    foreach ($this->db->installations as $inst) {
                        if ($inst['status'] !== 'active') {
                            continue;
                        }
                        if (strtolower((string) ($inst['installed_by_user_id'] ?? '')) === $uid
                            || ($inst['account_type'] === 'User' && (string) $inst['account_github_id'] === $gid)) {
                            $instCopy = $inst;
                            $instCopy['permissions'] = json_encode($inst['permissions']);
                            $out[] = $instCopy;
                        }
                    }
                    $this->rows = $out;
                } elseif (str_contains($this->sql, 'INSERT INTO public.github_repositories')) {
                    $uuid = '77777777-7777-4777-8777-777777777777';
                    $this->db->repositories[$p['task_id']] = $p;
                    $this->rows = [['id' => $uuid]];
                } else {
                    $this->rows = [];
                }
                $this->pos = 0;
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                return $this->rows[$this->pos++] ?? false;
            }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return $this->rows;
            }
            public function fetchColumn(int $column = 0): mixed
            {
                $row = $this->rows[$this->pos++] ?? null;
                return is_array($row) ? array_values($row)[$column] ?? false : false;
            }
        };
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $db = $this;
        return new class($db) extends PDOStatement {
            private FsOnboardingMockPdo $db;
            public function __construct(FsOnboardingMockPdo $db) { $this->db = $db; }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return array_values(array_filter($this->db->installations, static fn(array $i): bool => $i['status'] === 'active'));
            }
        };
    }
}

$onbPdo = new FsOnboardingMockPdo();
$onbPdo->accounts[$userA] = ['github_user_id' => '10001', 'github_login' => 'student-a'];
$onbPdo->accounts[$userB] = ['github_user_id' => '10002', 'github_login' => 'student-b'];

$mockTransport = static function (string $method, string $url): array {
    if (str_starts_with($url, 'https://api.github.com/user/installations?')) {
        return ['status' => 200, 'body' => ['installations' => [
            [
                'id' => 555001,
                'account' => ['id' => 10001, 'login' => 'student-a', 'type' => 'User'],
                'repository_selection' => 'selected',
                'permissions' => ['contents' => 'read', 'metadata' => 'read'],
            ],
            [
                'id' => 555002,
                'account' => ['id' => 90001, 'login' => 'team-org', 'type' => 'Organization'],
                'repository_selection' => 'all',
                'permissions' => ['contents' => 'read', 'metadata' => 'read'],
            ],
        ]]];
    }
    if (str_contains($url, '/access_tokens')) {
        return ['status' => 201, 'body' => ['token' => 'ghs_inst_token', 'expires_at' => gmdate('c', time() + 3600)]];
    }
    if (str_starts_with($url, 'https://api.github.com/installation/repositories?')) {
        return ['status' => 200, 'body' => ['repositories' => [
            ['id' => 888001, 'full_name' => 'student-a/allowed-repo', 'private' => false, 'owner' => ['id' => 10001, 'login' => 'student-a']],
        ]]];
    }
    return ['status' => 404, 'body' => []];
};

// Spoofed installation_id rejected
$spoofSess = [];
$spoofFlow = fs_github_start_install($spoofSess, $userA, 1700000000, 'fairshare-core-app');
$spoofRejected = $throwsOnboarding(static fn() => fs_github_verify_installation_setup(
    $onbPdo,
    ['installation_id' => '999999', 'setup_action' => 'install', 'state' => $spoofFlow['state']],
    $spoofSess,
    $userA,
    'ghu_user_token_a',
    1700000010,
    $mockTransport
));
$check('19. Spoofed installation_id not returned by /user/installations is rejected', $spoofRejected);

// Selected repositories -> limited status (is_complete = false)
$selSess = [];
$selFlow = fs_github_start_install($selSess, $userA, 1700000000, 'fairshare-core-app');
$selRes = fs_github_verify_installation_setup(
    $onbPdo,
    ['installation_id' => '555001', 'setup_action' => 'install', 'state' => $selFlow['state']],
    $selSess,
    $userA,
    'ghu_user_token_a',
    1700000010,
    $mockTransport
);
$selSummary = fs_github_onboarding_summary($onbPdo, $userA);
$check(
    '20. repository_selection=selected marks access limited and onboarding incomplete',
    $selRes['repository_selection'] === 'selected' && $selRes['has_full_access'] === false && $selSummary['has_active_installation'] === true && $selSummary['is_complete'] === false
);

// Update to all repositories (and Org installation) -> complete
$updSess = [];
$updFlow = fs_github_start_install($updSess, $userA, 1700000000, 'fairshare-core-app');
$updRes = fs_github_verify_installation_setup(
    $onbPdo,
    ['installation_id' => '555002', 'setup_action' => 'update', 'state' => $updFlow['state']],
    $updSess,
    $userA,
    'ghu_user_token_a',
    1700000010,
    $mockTransport
);
$fullSummary = fs_github_onboarding_summary($onbPdo, $userA);
$summaryB = fs_github_onboarding_summary($onbPdo, $userB);
$check(
    '21. Organization installation with repository_selection=all completes onboarding for user A only',
    $updRes['repository_selection'] === 'all' && $updRes['has_full_access'] === true && $fullSummary['is_complete'] === true && $summaryB['has_active_installation'] === false
);

// Authorized vs unauthorized repository verification on task
$taskUuid = '33333333-3333-4333-8333-333333333333';
$allowedRepo = fs_github_verify_task_repository_access($onbPdo, $taskUuid, 'student-a/allowed-repo', $mockTransport);
$unauthorizedRejected = $throwsOnboarding(static fn() => fs_github_verify_task_repository_access($onbPdo, $taskUuid, 'other/secret-repo', $mockTransport));
$check(
    '22. Authorized repository passes numeric ID check while unauthorized repository is rejected',
    $allowedRepo['github_repository_id'] === '888001' && $allowedRepo['owner_github_id'] === '10001' && $unauthorizedRejected
);

// 23. Fail-closed session OAuth token encryption tests
putenv('APP_ENCRYPTION_KEY=' . str_repeat('a1', 32));
$tokSess = [];
$secretTok = 'ghu_super_secret_oauth_token_12345';
fs_github_store_session_user_token($tokSess, $userA, $secretTok, 1700000000);
$storedEntry = $tokSess['github_oauth_user_token'] ?? [];
$sessDump = json_encode($tokSess);
$decryptedTok = fs_github_get_session_user_token($tokSess, $userA, 1700000100);
$check(
    '23. Valid APP_ENCRYPTION_KEY encrypts session token (AES-256-GCM) with no plaintext in session',
    ($storedEntry['encrypted'] ?? false) === true
    && ($storedEntry['alg'] ?? '') === 'aes-256-gcm'
    && !isset($storedEntry['token'])
    && !str_contains((string) $sessDump, $secretTok)
    && $decryptedTok === $secretTok
);

// Tampered ciphertext rejected & cleared
$tamperedSess = $tokSess;
$tamperedSess['github_oauth_user_token']['ciphertext'] = base64_encode('tampered-ciphertext-data');
$tamperRejected = $throwsOnboarding(function () use (&$tamperedSess, $userA): void {
    fs_github_get_session_user_token($tamperedSess, $userA, 1700000100);
});
$check('24. Tampered session token ciphertext fails decryption and is cleared', $tamperRejected && !isset($tamperedSess['github_oauth_user_token']));

// Legacy encrypted=false rejected & cleared
$legacySess = ['github_oauth_user_token' => ['user_id' => $userA, 'token' => $secretTok, 'encrypted' => false, 'expires_at' => 1700001800]];
$legacyRejected = $throwsOnboarding(function () use (&$legacySess, $userA): void {
    fs_github_get_session_user_token($legacySess, $userA, 1700000100);
});
$check('25. Legacy unencrypted session entry (encrypted=false) is rejected and removed', $legacyRejected && !isset($legacySess['github_oauth_user_token']));

// Empty key, short/invalid key, and encryption failure all fail closed
$emptyKeyRejected = $throwsOnboarding(static function (): void {
    fs_github_session_cipher_key('');
});
putenv('APP_ENCRYPTION_KEY=too-short-key');
$shortKeySess = [];
$shortKeyRejected = $throwsOnboarding(function () use (&$shortKeySess, $userA, $secretTok): void {
    fs_github_store_session_user_token($shortKeySess, $userA, $secretTok, 1700000000);
});
putenv('APP_ENCRYPTION_KEY=' . str_repeat('a1', 32));
$encFailSess = [];
$encFailRejected = $throwsOnboarding(function () use (&$encFailSess, $userA, $secretTok): void {
    fs_github_store_session_user_token($encFailSess, $userA, $secretTok, 1700000000, static fn() => false);
});
$check(
    '26. Empty key, invalid key, and encryption failure fail closed without storing plaintext',
    $emptyKeyRejected && $shortKeyRejected && $encFailRejected
    && $shortKeySess === [] && $encFailSess === []
);
putenv('APP_ENCRYPTION_KEY');

// 27. Pagination tests for /user/installations and /installation/repositories
$makeItems = static function (int $startId, int $count, string $prefix = 'item'): array {
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $id = $startId + $i;
        $out[] = ['id' => $id, 'full_name' => 'org/' . $prefix . '-' . $id];
    }
    return $out;
};

// 0 installations, 100 installations (with empty page 2), 150 installations (2 pages), 220 installations (3 pages)
$zeroInst = fs_github_fetch_user_installations('tok', static fn() => ['status' => 200, 'body' => ['installations' => []]]);
$hundredInst = fs_github_fetch_user_installations('tok', static function (string $m, string $url) use ($makeItems): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $page = (int) ($q['page'] ?? 1);
    return ['status' => 200, 'body' => ['installations' => $page === 1 ? $makeItems(1, 100) : []]];
});
$oneFiftyInst = fs_github_fetch_user_installations('tok', static function (string $m, string $url) use ($makeItems): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $page = (int) ($q['page'] ?? 1);
    if ($page === 1) {
        return ['status' => 200, 'body' => ['installations' => $makeItems(1, 100)]];
    }
    // Include 1 duplicate ID (100) to verify deduplication across pages
    return ['status' => 200, 'body' => ['installations' => array_merge([['id' => 100]], $makeItems(101, 50))]];
});
$twoTwentyInst = fs_github_fetch_user_installations('tok', static function (string $m, string $url) use ($makeItems): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $page = (int) ($q['page'] ?? 1);
    if ($page === 1) { return ['status' => 200, 'body' => ['installations' => $makeItems(1, 100)]]; }
    if ($page === 2) { return ['status' => 200, 'body' => ['installations' => $makeItems(101, 100)]]; }
    return ['status' => 200, 'body' => ['installations' => $makeItems(201, 20)]];
});
$oneFiftyRepos = fs_github_fetch_installation_repositories('tok', static function (string $m, string $url) use ($makeItems): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $page = (int) ($q['page'] ?? 1);
    return ['status' => 200, 'body' => ['repositories' => $page === 1 ? $makeItems(1, 100, 'repo') : $makeItems(101, 50, 'repo')]];
});
$check(
    '27. Pagination handles 0, 100 (empty page 2), 150 (deduped), 220 installations, and 150 repositories',
    count($zeroInst) === 0
    && count($hundredInst) === 100
    && count($oneFiftyInst) === 150
    && count($twoTwentyInst) === 220
    && count($oneFiftyRepos) === 150
);

// Pagination failure cases: HTTP error on page 2, invalid page structure, and maxPages exceeded
$page2HttpErr = $throwsOnboarding(static function () use ($makeItems): void {
    fs_github_fetch_user_installations('tok', static function (string $m, string $url) use ($makeItems): array {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return ((int) ($q['page'] ?? 1) === 1)
            ? ['status' => 200, 'body' => ['installations' => $makeItems(1, 100)]]
            : ['status' => 502, 'body' => ['message' => 'Bad Gateway']];
    });
});
$invalidPageBody = $throwsOnboarding(static function (): void {
    fs_github_fetch_installation_repositories('tok', static fn() => ['status' => 200, 'body' => ['repositories' => 'not-a-list']]);
});
$maxPagesHit = $throwsOnboarding(static function () use ($makeItems): void {
    fs_github_fetch_user_installations('tok', static fn() => ['status' => 200, 'body' => ['installations' => $makeItems(1, 100)]], 2);
});
$check(
    '28. Pagination fails explicitly on page 2 HTTP error, invalid page structure, and maxPages limit',
    $page2HttpErr && $invalidPageBody && $maxPagesHit
);

putenv('GITHUB_APP_ID');
putenv('GITHUB_APP_PRIVATE_KEY');
putenv('GITHUB_APP_SLUG');

echo "\nRESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed === 0 ? 0 : 1);
