<?php
declare(strict_types=1);

/**
 * Test Suite: Google OAuth Token Lifecycle & Integration Health
 *
 * Isolated local unit/integration tests using an in-memory PDO test double
 * and mocked Google HTTP transport (never touches production DB or Google Cloud).
 */

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}

// Configure isolated dummy environment variables before loading bootstrap/google_service
putenv('APP_ENCRYPTION_KEY=' . str_repeat('a', 64));
putenv('GOOGLE_CLIENT_ID=test-client-id.apps.googleusercontent.com');
putenv('GOOGLE_CLIENT_SECRET=test-client-secret-value-do-not-log');
putenv('GOOGLE_REDIRECT_URI=https://fairshare.example.test/integrations/google/callback.php');

require_once FS_ROOT . '/includes/bootstrap.php';
require_once FS_ROOT . '/integrations/google/google_service.php';

/**
 * Lightweight in-memory PDO & PDOStatement double for public.user_integrations.
 */
final class FsGoogleTestStmt
{
    private FsGoogleTestPdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $cursor = 0;

    public function __construct(FsGoogleTestPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(array $params = []): bool
    {
        $this->rows = $this->pdo->runQuery($this->sql, $params);
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_ASSOC): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_ASSOC): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }
}

final class FsGoogleTestPdo extends PDO
{
    /** @var array<string, array<string, mixed>> keyed by lower(user_id) */
    public array $integrations = [];

    public function __construct()
    {
        // Bypass parent PDO DSN connection completely
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        // Return a minimal fake PDOStatement-like object via SQLite in-memory only for information_schema checks
        $sqlite = new PDO('sqlite::memory:');
        if (str_contains($query, 'information_schema.columns')) {
            $count = str_contains($query, 'IN (') ? 3 : 1;
            return $sqlite->query("SELECT {$count}");
        }
        return $sqlite->query('SELECT 0');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        // Return our custom statement wrapped or directly? PHP requires PDOStatement return type on override.
        // We store a helper or return a subclass of PDOStatement? Wait: PDOStatement cannot be freely constructed without PDO.
        // Instead, let's check: SQLite :memory: with a real SQLite table!
        throw new BadMethodCallException('Use FsGoogleSqlitePdo');
    }
}

/**
 * Better approach: real PDO('sqlite::memory:')? No, SQL uses PostgreSQL ::text and CAST(:x AS UUID).
 * Instead, PHP's PDO::ATTR_STATEMENT_CLASS allows a custom PDOStatement subclass on a sqlite::memory: PDO!
 */
final class FsGooglePgCompatStatement extends PDOStatement
{
    private array $boundResultRows = [];
    private int $pos = 0;
    private ?FsGooglePgCompatPdo $compatPdo = null;
    private string $origSql = '';

    protected function __construct()
    {
    }

    public function initCompat(FsGooglePgCompatPdo $pdo, string $sql): void
    {
        $this->compatPdo = $pdo;
        $this->origSql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        if ($this->compatPdo !== null) {
            $this->boundResultRows = $this->compatPdo->executeCompat($this->origSql, $params ?? []);
            $this->pos = 0;
            return true;
        }
        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->compatPdo !== null) {
            if (!isset($this->boundResultRows[$this->pos])) {
                return false;
            }
            return $this->boundResultRows[$this->pos++];
        }
        return parent::fetch($mode, $cursorOrientation, $cursorOffset);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->compatPdo !== null) {
            return $this->boundResultRows;
        }
        return parent::fetchAll($mode, ...$args);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->compatPdo !== null) {
            $row = $this->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return false;
            }
            $vals = array_values($row);
            return $vals[$column] ?? false;
        }
        return parent::fetchColumn($column);
    }
}

final class FsGooglePgCompatPdo extends PDO
{
    /** @var array<string, array<string, mixed>> */
    public array $integrations = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FsGooglePgCompatStatement::class, []]);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'information_schema.columns')) {
            $count = str_contains($query, 'IN (') ? 3 : 1;
            $stmt = parent::prepare("SELECT {$count}");
            $stmt->execute();
            return $stmt;
        }
        return parent::query($query);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        /** @var FsGooglePgCompatStatement $stmt */
        $stmt = parent::prepare('SELECT 1', $options);
        $stmt->initCompat($this, $query);
        return $stmt;
    }

    /** @return array<int, array<string, mixed>> */
    public function executeCompat(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        // SELECT by user_id
        if (str_contains($norm, 'FROM public.user_integrations') && str_contains($norm, 'WHERE user_id = CAST(:user_id AS UUID)')) {
            $uid = strtolower((string) ($params['user_id'] ?? ''));
            return isset($this->integrations[$uid]) ? [$this->integrations[$uid]] : [];
        }

        // SELECT by ui.user_id (from fs_get_api_integrations_summary)
        if (str_contains($norm, 'FROM public.user_integrations ui') && str_contains($norm, 'WHERE ui.user_id = CAST(:user_id AS uuid)')) {
            $uid = strtolower((string) ($params['user_id'] ?? ''));
            return isset($this->integrations[$uid]) ? [$this->integrations[$uid]] : [];
        }

        // SELECT provider_user_id check
        if (str_contains($norm, 'WHERE provider = \'google\' AND provider_user_id = :provider_user_id')) {
            $sub = (string) ($params['provider_user_id'] ?? '');
            foreach ($this->integrations as $row) {
                if (($row['provider_user_id'] ?? '') === $sub) {
                    return [['user_id' => $row['user_id']]];
                }
            }
            return [];
        }

        // INSERT ... ON CONFLICT DO UPDATE
        if (str_starts_with($norm, 'INSERT INTO public.user_integrations')) {
            $uid = strtolower((string) ($params['user_id'] ?? ''));
            $now = gmdate('Y-m-d H:i:s');
            $existing = $this->integrations[$uid] ?? null;
            $this->integrations[$uid] = [
                'id' => $existing['id'] ?? '11111111-1111-4111-8111-111111111111',
                'user_id' => $uid,
                'provider' => 'google',
                'provider_user_id' => $params['provider_user_id'],
                'provider_email' => $params['provider_email'],
                'access_token_encrypted' => $params['access_token'],
                'refresh_token_encrypted' => $params['refresh_token'],
                'token_expires_at' => $params['expires_at'],
                'scopes' => $params['scopes'],
                'token_status' => 'active',
                'last_token_error_code' => null,
                'token_error_at' => null,
                'created_at' => $existing['created_at'] ?? $now,
                'updated_at' => $now,
            ];
            return [];
        }

        // UPDATE reauth_required
        if (str_contains($norm, "SET token_status = 'reauth_required'")) {
            $uid = strtolower((string) ($params['user_id'] ?? ''));
            if (isset($this->integrations[$uid])) {
                $this->integrations[$uid]['token_status'] = 'reauth_required';
                $this->integrations[$uid]['last_token_error_code'] = $params['error_code'] ?? 'invalid_grant';
                $this->integrations[$uid]['token_error_at'] = gmdate('Y-m-d H:i:s');
                $this->integrations[$uid]['updated_at'] = gmdate('Y-m-d H:i:s');
            }
            return [];
        }

        // UPDATE after successful refresh
        if (str_contains($norm, 'SET access_token_encrypted = :access_token')) {
            $uid = strtolower((string) ($params['user_id'] ?? ''));
            if (isset($this->integrations[$uid])) {
                $this->integrations[$uid]['access_token_encrypted'] = $params['access_token'];
                $this->integrations[$uid]['refresh_token_encrypted'] = $params['refresh_token'];
                $this->integrations[$uid]['token_expires_at'] = $params['expires_at'];
                $this->integrations[$uid]['token_status'] = 'active';
                $this->integrations[$uid]['last_token_error_code'] = null;
                $this->integrations[$uid]['token_error_at'] = null;
                $this->integrations[$uid]['updated_at'] = gmdate('Y-m-d H:i:s');
            }
            return [];
        }

        return [];
    }
}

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

$pdo = new FsGooglePgCompatPdo();
$userA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$userB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

// Capture error_log output to verify no secrets/tokens leak
$logFile = tempnam(sys_get_temp_dir(), 'fs_oauth_log_');
$prevErrorLog = ini_get('error_log');
ini_set('error_log', $logFile);

// 1. Initial store tokens for User A and User B
$storeA = fs_google_store_tokens($userA, [
    'sub' => 'google-sub-a',
    'email' => 'alice@example.test',
    'email_verified' => true,
], [
    'access_token' => 'secret-access-token-a1',
    'refresh_token' => 'secret-refresh-token-a1',
    'expires_in' => 3600,
    'scope' => 'openid https://www.googleapis.com/auth/drive.activity.readonly https://www.googleapis.com/auth/drive.metadata.readonly',
], $pdo);

$storeB = fs_google_store_tokens($userB, [
    'sub' => 'google-sub-b',
    'email' => 'bob@example.test',
    'email_verified' => true,
], [
    'access_token' => 'secret-access-token-b1',
    'refresh_token' => 'secret-refresh-token-b1',
    'expires_in' => 3600,
    'scope' => 'openid https://www.googleapis.com/auth/drive.activity.readonly https://www.googleapis.com/auth/drive.metadata.readonly',
], $pdo);

$rowA = fs_google_integration($userA, $pdo);
$check(
    '1. Initial store_tokens sets token_status=active and encrypts refresh token',
    $rowA !== null
    && $rowA['token_status'] === 'active'
    && $rowA['last_token_error_code'] === null
    && $rowA['token_error_at'] === null
    && fs_decrypt_secret($rowA['refresh_token_encrypted']) === 'secret-refresh-token-a1'
);

// 2. Refresh token success preserves active status and old refresh token when Google omits refresh_token
$pdo->integrations[$userA]['token_expires_at'] = gmdate('Y-m-d H:i:s', time() - 120);
$refreshedAccess = fs_google_access_token($userA, $pdo, static fn(): array => [
    'access_token' => 'secret-access-token-a2',
    'expires_in' => 3600,
]);
$rowAAfterRefresh = fs_google_integration($userA, $pdo);
$check(
    '2. Successful refresh returns new access token, keeps token_status=active, and preserves old refresh token',
    $refreshedAccess === 'secret-access-token-a2'
    && $rowAAfterRefresh['token_status'] === 'active'
    && fs_decrypt_secret($rowAAfterRefresh['refresh_token_encrypted']) === 'secret-refresh-token-a1'
);

// 3. Transient HTTP 429 rate limit or 500 does NOT mark reauth_required
$pdo->integrations[$userA]['token_expires_at'] = gmdate('Y-m-d H:i:s', time() - 120);
$rateLimitCaught = false;
try {
    fs_google_access_token($userA, $pdo, static function (): array {
        throw new FsGoogleApiException('Google API HTTP 429: rate_limit_exceeded', 429, ['error' => 'rate_limit_exceeded']);
    });
} catch (RuntimeException $e) {
    $rateLimitCaught = true;
}
$rowAAfter429 = fs_google_integration($userA, $pdo);
$check(
    '3. Rate limit (HTTP 429) does NOT mark token_status as reauth_required',
    $rateLimitCaught && $rowAAfter429['token_status'] === 'active'
);

// 4. Non-invalid_grant HTTP 400 (e.g. invalid_request) does NOT mark reauth_required
$badReqCaught = false;
try {
    fs_google_access_token($userA, $pdo, static function (): array {
        throw new FsGoogleApiException('Google API HTTP 400: invalid_request', 400, ['error' => 'invalid_request']);
    });
} catch (RuntimeException $e) {
    $badReqCaught = true;
}
$rowAAfter400 = fs_google_integration($userA, $pdo);
$check(
    '4. Non-invalid_grant HTTP 400 does NOT mark token_status as reauth_required',
    $badReqCaught && $rowAAfter400['token_status'] === 'active'
);

// 5. invalid_grant marks token_status=reauth_required, preserves refresh_token_encrypted, and isolates User B
$invalidGrantEx = null;
try {
    fs_google_access_token($userA, $pdo, static function (): array {
        throw new FsGoogleApiException('Google API HTTP 400: invalid_grant: Token has been expired or revoked.', 400, [
            'error' => 'invalid_grant',
            'error_description' => 'Token has been expired or revoked.',
        ]);
    });
} catch (FsGoogleApiException $e) {
    $invalidGrantEx = $e;
}
$rowAAfterInvalidGrant = fs_google_integration($userA, $pdo);
$rowBUnchanged = fs_google_integration($userB, $pdo);
$check(
    '5. invalid_grant sets User A token_status=reauth_required with error_code=invalid_grant and preserves refresh token',
    $invalidGrantEx !== null
    && $invalidGrantEx->getHttpStatus() === 401
    && ($invalidGrantEx->getDetails()['token_status'] ?? '') === 'reauth_required'
    && $rowAAfterInvalidGrant['token_status'] === 'reauth_required'
    && $rowAAfterInvalidGrant['last_token_error_code'] === 'invalid_grant'
    && !empty($rowAAfterInvalidGrant['token_error_at'])
    && fs_decrypt_secret($rowAAfterInvalidGrant['refresh_token_encrypted']) === 'secret-refresh-token-a1'
);

$check(
    '6. Failure on User A does NOT affect User B integration status',
    $rowBUnchanged !== null && $rowBUnchanged['token_status'] === 'active' && $rowBUnchanged['last_token_error_code'] === null
);

// 7. fs_is_integration_active and fs_get_api_integrations_summary treat reauth_required as inactive
$check(
    '7. fs_is_integration_active returns false for reauth_required even when refresh_token_encrypted is present',
    fs_is_integration_active($rowAAfterInvalidGrant, time()) === false
    && fs_is_integration_active($rowBUnchanged, time()) === true
);

$summaryA = fs_get_api_integrations_summary(['id' => $userA, 'role' => 'mahasiswa'], $pdo, time());
$summaryB = fs_get_api_integrations_summary(['id' => $userB, 'role' => 'mahasiswa'], $pdo, time());
$check(
    '8. fs_get_api_integrations_summary reports 0 active for reauth_required user and 1 active for healthy user',
    $summaryA['active_provider_count'] === 0 && $summaryB['active_provider_count'] === 1
);

// 9. Reauthorization (store_tokens) restores token_status=active and clears errors
fs_google_store_tokens($userA, [
    'sub' => 'google-sub-a',
    'email' => 'alice@example.test',
    'email_verified' => true,
], [
    'access_token' => 'secret-access-token-a3',
    'refresh_token' => 'secret-refresh-token-a3',
    'expires_in' => 3600,
    'scope' => 'openid https://www.googleapis.com/auth/drive.activity.readonly https://www.googleapis.com/auth/drive.metadata.readonly',
], $pdo);
$rowAReauthed = fs_google_integration($userA, $pdo);
$check(
    '9. Reauthorization restores token_status=active, clears error fields, and stores new refresh token',
    $rowAReauthed['token_status'] === 'active'
    && $rowAReauthed['last_token_error_code'] === null
    && $rowAReauthed['token_error_at'] === null
    && fs_decrypt_secret($rowAReauthed['refresh_token_encrypted']) === 'secret-refresh-token-a3'
    && fs_is_integration_active($rowAReauthed, time()) === true
);

// 10. Reauthorization without new refresh_token preserves existing refresh token (never overwrites with null/empty)
fs_google_store_tokens($userA, [
    'sub' => 'google-sub-a',
    'email' => 'alice@example.test',
    'email_verified' => true,
], [
    'access_token' => 'secret-access-token-a4',
    'expires_in' => 3600,
], $pdo);
$rowAPreserved = fs_google_integration($userA, $pdo);
$check(
    '10. Reauthorization without refresh_token preserves previous refresh token and scopes',
    fs_decrypt_secret($rowAPreserved['refresh_token_encrypted']) === 'secret-refresh-token-a3'
    && str_contains((string) $rowAPreserved['scopes'], 'drive.activity.readonly')
);

// 11. Verify no sensitive token or client secret appears in PHP error_log
ini_set('error_log', $prevErrorLog ?: '');
$logContents = is_file($logFile) ? (string) file_get_contents($logFile) : '';
@unlink($logFile);
$leaked = str_contains($logContents, 'secret-access-token')
    || str_contains($logContents, 'secret-refresh-token')
    || str_contains($logContents, 'test-client-secret-value-do-not-log');
$check('11. Sensitive tokens and client secrets do NOT appear in error_log', !$leaked);

echo "\nSUMMARY: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
