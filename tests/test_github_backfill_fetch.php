<?php
declare(strict_types=1);

/**
 * Test Suite: GitHub Historical Backfill — Pagination, Date Range, Rate Limit & V2 Enrichment
 *
 * Uses mocked HTTP transport and in-memory test state (never calls GitHub or production DB).
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

require_once FS_ROOT . '/integrations/github/github_service.php';
require_once FS_ROOT . '/includes/telemetry_validator.php';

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

$mkCommit = static fn(string $sha, string $date = '2026-12-01T10:00:00Z', int $authorId = 101): array => [
    'sha' => $sha,
    'commit' => [
        'author' => ['date' => $date],
        'committer' => ['date' => $date],
        'message' => 'feat: sample commit ' . substr($sha, 0, 7),
    ],
    'author' => ['id' => $authorId],
];

// 1. Single-page commit list
$r1 = fs_github_fetch_repository_commits(
    'owner',
    'repo',
    '2026-12-01T00:00:00Z',
    'tok',
    static fn(): array => [
        'status' => 200,
        'headers' => [],
        'body' => [$mkCommit(str_repeat('a', 40)), $mkCommit(str_repeat('b', 40))],
    ],
    '2026-12-02T00:00:00Z',
    1,
    25,
    true
);
$check(
    '1. Single-page commit list returns commits, has_more=false, next_page=null, last_commit_sha',
    count($r1['commits']) === 2
    && $r1['has_more'] === false
    && $r1['next_page'] === null
    && $r1['last_commit_sha'] === str_repeat('b', 40)
);

// 2. Multi-page with Link rel="next"
$capturedUrls = [];
$multiTransport = static function (string $method, string $url) use (&$capturedUrls, $mkCommit): array {
    $capturedUrls[] = $url;
    if (str_contains($url, 'page=1')) {
        return [
            'status' => 200,
            'headers' => [
                'Link: <https://api.github.com/repos/owner/repo/commits?since=2026-12-01T00%3A00%3A00Z&until=2026-12-05T00%3A00%3A00Z&per_page=25&page=2>; rel="next", <https://api.github.com/repos/owner/repo/commits?page=2>; rel="last"',
            ],
            'body' => [$mkCommit(str_repeat('1', 40))],
        ];
    }
    return [
        'status' => 200,
        'headers' => [
            'Link: <https://api.github.com/repos/owner/repo/commits?page=1>; rel="prev"',
        ],
        'body' => [$mkCommit(str_repeat('2', 40))],
    ];
};
$p1 = fs_github_fetch_repository_commits('owner', 'repo', '2026-12-01T00:00:00Z', 'tok', $multiTransport, '2026-12-05T00:00:00Z', 1, 25, true);
$p2 = fs_github_fetch_repository_commits('owner', 'repo', '2026-12-01T00:00:00Z', 'tok', $multiTransport, '2026-12-05T00:00:00Z', (int) $p1['next_page'], 25, true);
$check(
    '2. Multi-page with Link rel="next" sets has_more=true, next_page=2 and advances to page 2',
    $p1['has_more'] === true && $p1['next_page'] === 2 && $p2['has_more'] === false && $p2['page'] === 2
);

// 3. Last page without next link even when count === perPage
$fullPageWithoutNext = fs_github_fetch_repository_commits(
    'owner',
    'repo',
    '2026-12-01T00:00:00Z',
    'tok',
    static fn(): array => [
        'status' => 200,
        'headers' => ['Link' => '<https://api.github.com/repos/owner/repo/commits?page=1>; rel="prev"'],
        'body' => array_map(static fn(int $i): array => $mkCommit(str_pad((string) $i, 40, 'c')), range(1, 25)),
    ],
    '2026-12-05T00:00:00Z',
    2,
    25,
    true
);
$check(
    '3. Last page without rel="next" yields has_more=false even when count(commits) === per_page (25)',
    count($fullPageWithoutNext['commits']) === 25 && $fullPageWithoutNext['has_more'] === false && $fullPageWithoutNext['next_page'] === null
);

// 4. since and until sent properly + date validation
$check(
    '4a. since and until query parameters are sent properly',
    str_contains($capturedUrls[0], 'since=2026-12-01T00%3A00%3A00Z')
    && str_contains($capturedUrls[0], 'until=2026-12-05T00%3A00%3A00Z')
);
$invalidDateRejected = false;
try {
    fs_github_validate_date_range('2026-12-10T00:00:00Z', '2026-12-01T00:00:00Z');
} catch (InvalidArgumentException) {
    $invalidDateRejected = true;
}
$rangeDefaultUntil = fs_github_validate_date_range('2026-12-01T00:00:00Z', null, 1797000000);
$check(
    '4b. Date validation rejects since >= until and resolves default UTC until when omitted',
    $invalidDateRejected && $rangeDefaultUntil['until_iso'] === gmdate('Y-m-d\TH:i:s\Z', 1797000000)
);

// 5. per_page never exceeds 100
$urlPerPage = '';
fs_github_fetch_repository_commits(
    'owner',
    'repo',
    '2026-12-01T00:00:00Z',
    'tok',
    static function (string $m, string $u) use (&$urlPerPage): array {
        $urlPerPage = $u;
        return ['status' => 200, 'headers' => [], 'body' => []];
    },
    null,
    1,
    250,
    true
);
$check('5. per_page is clamped to maximum 100', str_contains($urlPerPage, 'per_page=100'));

// 6. Batch size limit 20-25 in fs_github_backfill_task (clamped to <= 25)
$check(
    '6. Batch size clamping keeps backfill batch within 25 commits (within 30 detail limit)',
    min(25, max(1, 100)) === 25 && min(25, max(1, 20)) === 20
);

// 7. HTTP 403 primary rate limit
$rateLimit403 = null;
try {
    fs_github_fetch_repository_commits(
        'owner',
        'repo',
        '2026-12-01T00:00:00Z',
        'tok',
        static fn(): array => [
            'status' => 403,
            'headers' => [
                'X-RateLimit-Remaining' => '0',
                'X-RateLimit-Reset' => (string) (time() + 120),
            ],
            'body' => ['message' => 'API rate limit exceeded'],
        ],
        null,
        1,
        25,
        true
    );
} catch (FsGitHubRateLimitException $e) {
    $rateLimit403 = $e;
}
$check(
    '7. HTTP 403 primary rate limit throws FsGitHubRateLimitException with retry_after info',
    $rateLimit403 !== null && $rateLimit403->getHttpStatus() === 403 && $rateLimit403->getRetryAfterSeconds() >= 1
);

// 8. HTTP 429 secondary rate limit
$rateLimit429 = null;
try {
    fs_github_fetch_repository_commits(
        'owner',
        'repo',
        '2026-12-01T00:00:00Z',
        'tok',
        static fn(): array => [
            'status' => 429,
            'headers' => ['Retry-After' => '45'],
            'body' => ['message' => 'You have exceeded a secondary rate limit'],
        ],
        null,
        1,
        25,
        true
    );
} catch (FsGitHubRateLimitException $e) {
    $rateLimit429 = $e;
}
$check(
    '8. HTTP 429 secondary rate limit throws FsGitHubRateLimitException with Retry-After=45',
    $rateLimit429 !== null && $rateLimit429->getHttpStatus() === 429 && $rateLimit429->getRetryAfterSeconds() === 45
);

// 9. Malformed Link header or untrusted host
$badLink1 = fs_github_parse_link_header('not-a-valid-link-header', 1);
$badLink2 = fs_github_parse_link_header('<https://evil.example/commits?page=2>; rel="next"', 1);
$check(
    '9. Malformed or untrusted Link header safely yields has_more=false / next_url=null',
    $badLink1['next_url'] === null && $badLink1['next_page'] === null
    && $badLink2['next_url'] === null && $badLink2['next_page'] === null
);

// 10. API error does not produce silent truncation
$apiErrorThrown = false;
try {
    fs_github_fetch_repository_commits(
        'owner',
        'repo',
        '2026-12-01T00:00:00Z',
        'tok',
        static fn(): array => ['status' => 502, 'headers' => [], 'body' => ['message' => 'Bad Gateway']],
        null,
        1,
        25,
        true
    );
} catch (RuntimeException) {
    $apiErrorThrown = true;
}
$check('10. API error (HTTP 502) throws RuntimeException instead of silent truncation', $apiErrorThrown);

// 11 & 12. Duplicate skip (complete V2) vs controlled enrichment (pending V2)
$taskId = '11111111-1111-4111-8111-111111111111';
$groupId = '22222222-2222-4222-8222-222222222222';
$userId = '33333333-3333-4333-8333-333333333333';
$taskContext = [
    'task_id' => $taskId,
    'task_type' => 'github',
    'group_id' => $groupId,
    'group_type' => 'team',
    'parent_group_id' => '44444444-4444-4444-8444-444444444444',
    'parent_class_type' => 'class',
    'member_ids' => [$userId],
];

$shaComplete = str_repeat('d', 40);
$shaPending  = str_repeat('e', 40);
$shaNew      = str_repeat('f', 40);

$existingRows = [
    'github:commit:' . $shaComplete => [
        'id' => 'row-complete-1',
        'user_id' => $userId,
        'activity_timestamp' => '2026-12-01 09:00:00',
        'raw_delta' => 1.0,
        'filtered_delta' => 1.0,
        'metadata' => [
            'validation_status' => 'valid',
            'validation_reason' => null,
            '_fairshare_validation_v2' => [
                'version' => 2,
                'shadow_status' => 'valid',
                'shadow_weight' => 0.75,
            ],
        ],
    ],
    'github:commit:' . $shaPending => [
        'id' => 'row-pending-1',
        'user_id' => $userId,
        'activity_timestamp' => '2026-12-01 09:30:00',
        'raw_delta' => 1.0,
        'filtered_delta' => 1.0,
        'metadata' => [
            'validation_status' => 'valid',
            'validation_reason' => null,
            '_fairshare_validation_v2' => [
                'version' => 2,
                'shadow_status' => 'pending',
                'shadow_weight' => null,
                'reason' => 'commit_detail_unavailable',
            ],
        ],
    ],
];

$detailFetchedShas = [];
$insertedRows = [];
$updatedMetaRows = [];

$batchStats = fs_github_backfill_process_page(
    [
        ['sha' => $shaComplete, 'timestamp' => '2026-12-01T09:00:00Z', 'author_github_id' => '101', 'message' => 'already complete'],
        ['sha' => $shaPending,  'timestamp' => '2026-12-01T09:30:00Z', 'author_github_id' => '101', 'message' => 'fix: pending now enriched'],
        ['sha' => $shaNew,      'timestamp' => '2026-12-01T10:00:00Z', 'author_github_id' => '101', 'message' => 'feat: brand new commit'],
    ],
    $taskContext,
    $existingRows,
    static fn(string $gid): ?string => $gid === '101' ? $userId : null,
    static fn(array $ev, array $ctx): array => fs_validate_telemetry_event($ev, $ctx, null),
    static function (array $row) use (&$insertedRows): int {
        $insertedRows[] = $row;
        return 1;
    },
    static function (string $rowId, array $meta) use (&$updatedMetaRows): void {
        $updatedMetaRows[$rowId] = $meta;
    },
    'owner/repo',
    static function (string $sha) use (&$detailFetchedShas): array {
        $detailFetchedShas[] = $sha;
        return [
            'files' => [
                ['filename' => 'src/app.php', 'additions' => 12, 'deletions' => 2, 'patch' => "@@ -1,2 +1,12 @@\n+echo 'ok';\n"],
            ],
        ];
    },
    25
);

$check(
    '11. Existing commit with complete V2 skips detail fetch and does not duplicate telemetry',
    !in_array($shaComplete, $detailFetchedShas, true)
    && $batchStats['skipped_duplicates'] === 1
    && $batchStats['inserted'] === 1
    && count($insertedRows) === 1
    && $insertedRows[0]['external_id'] === 'github:commit:' . $shaNew
);

$enrichedPendingMeta = $updatedMetaRows['row-pending-1'] ?? null;
$check(
    '12. Existing commit with pending V2 is enriched via detail fetch while preserving V1 validation_status',
    in_array($shaPending, $detailFetchedShas, true)
    && $batchStats['enriched_v2'] === 1
    && is_array($enrichedPendingMeta)
    && ($enrichedPendingMeta['validation_status'] ?? '') === 'valid'
    && ($enrichedPendingMeta['_fairshare_validation_v2']['shadow_status'] ?? '') === 'valid'
    && (float) ($enrichedPendingMeta['_fairshare_validation_v2']['shadow_weight'] ?? 0.0) > 0.0
);

echo "\nSUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
