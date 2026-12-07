<?php
declare(strict_types=1);

require_once __DIR__ . '/../integrations/github/github_service.php';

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
$throws = static function (callable $fn): bool {
    try { $fn(); return false; } catch (Throwable) { return true; }
};

$expectedEnvPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . '.env';
$check('Runtime environment source is fixed to data/.env', fairshare_env_path() === $expectedEnvPath);
$parsedEnv = fairshare_parse_env_contents("# fixture\nGITHUB_APP_CLIENT_ID=client-id-fixture\nOTHER_SETTING=a=b\n");
$check('Shared environment parser handles keys and preserves values after first equals', $parsedEnv['GITHUB_APP_CLIENT_ID'] === 'client-id-fixture' && $parsedEnv['OTHER_SETTING'] === 'a=b');

$githubServiceSource = (string) file_get_contents(dirname(__DIR__) . '/integrations/github/github_service.php');
$integrationPageSource = (string) file_get_contents(dirname(__DIR__) . '/pages/settings/integrations.php');
$githubConnectSource = (string) file_get_contents(dirname(__DIR__) . '/integrations/github/connect.php');
$githubCallbackSource = (string) file_get_contents(dirname(__DIR__) . '/integrations/github/callback.php');
$githubDisconnectSource = (string) file_get_contents(dirname(__DIR__) . '/integrations/github/disconnect.php');
$check('GitHub schema detection uses a safe to_regclass table-kind catalog probe', str_contains($githubServiceSource, "pg_catalog.to_regclass('public.github_user_accounts')") && str_contains($githubServiceSource, "c.relkind = 'r'"));

$legacyReadCalls = 0;
$legacyAccount = fs_github_account_if_available(false, static function () use (&$legacyReadCalls): ?array {
    $legacyReadCalls++;
    return ['github_user_id' => '12345', 'github_login' => 'unexpected'];
});
$legacyStatus = fs_github_account_status(false, $legacyAccount, 'legacy-user');
$check('Missing migration table skips account SELECT and leaves account null', $legacyAccount === null && $legacyReadCalls === 0);
$check('Missing migration table reports GitHub App inactive while retaining legacy username status context', $legacyStatus['class'] === 'warning' && $legacyStatus['label'] === 'GitHub App belum diaktifkan');

$availableReadCalls = 0;
$verifiedFixture = ['github_user_id' => '12345', 'github_login' => 'octocat', 'linked_at' => '2026-01-01 00:00:00+00'];
$verifiedAccount = fs_github_account_if_available(true, static function () use (&$availableReadCalls, $verifiedFixture): ?array {
    $availableReadCalls++;
    return $verifiedFixture;
});
$verifiedStatus = fs_github_account_status(true, $verifiedAccount, 'octocat');
$check('Available migration table invokes the account reader and preserves verified data', $availableReadCalls === 1 && $verifiedAccount === $verifiedFixture);
$check('Available verified account keeps the verified GitHub status', $verifiedStatus['class'] === 'success' && $verifiedStatus['label'] === 'Akun GitHub terverifikasi');
$check('Page guards the GitHub account SELECT behind the schema-availability helper', strpos($integrationPageSource, 'fs_github_account_if_available($githubAccountSchemaAvailable') < strpos($integrationPageSource, 'FROM public.github_user_accounts'));
$check('Legacy GitHub username read and update remain on public.users', str_contains($integrationPageSource, 'SELECT github_username FROM public.users') && str_contains($integrationPageSource, 'UPDATE public.users SET github_username'));
$check('Connect, callback, and standalone disconnect gate GitHub actions before processing',
    strpos($githubConnectSource, 'if (!fs_github_app_schema_available($pdo))') < strpos($githubConnectSource, 'fs_github_config()')
    && strpos($githubCallbackSource, 'if (!fs_github_app_schema_available($pdo))') < strpos($githubCallbackSource, 'fs_github_process_callback(')
    && strpos($githubDisconnectSource, 'if (!fs_github_app_schema_available($pdo))') < strpos($githubDisconnectSource, 'fs_github_disconnect('));
$check('Google integration rendering and connect/disconnect routes remain present', str_contains($integrationPageSource, 'fs_google_integration(') && str_contains($integrationPageSource, 'integrations/google/connect.php') && str_contains($integrationPageSource, 'integrations/google/disconnect.php'));

$environmentSource = (string) file_get_contents(dirname(__DIR__) . '/config/environment.php');
$dbSource = (string) file_get_contents(dirname(__DIR__) . '/config/db.php');
$bootstrapSource = (string) file_get_contents(dirname(__DIR__) . '/includes/bootstrap.php');
$check('Shared loader reads only its fixed data/.env path', str_contains($environmentSource, "'data' . DIRECTORY_SEPARATOR . '.env'") && !preg_match('/(?:config|dirname\(__DIR__\))\s*\.\s*[\'\"]\.env[\'\"]/', $environmentSource));
$check('Environment values remain lazily cached for the request', str_contains($environmentSource, 'static $values = null;') && str_contains($environmentSource, 'if (!is_array($values))'));
$check('Database loader delegates every setting to the shared environment resolver', str_contains($dbSource, 'fairshare_db_settings()') && !str_contains($dbSource, 'getenv(') && !str_contains($dbSource, 'parse_ini_file('));
$check('app_env delegates to the shared cached loader', preg_match('/function app_env\([^}]+return fairshare_env\(\$key, \$default\);/s', $bootstrapSource) === 1);
$environmentPath = realpath(dirname(__DIR__) . '/config/environment.php');
$phpSources = '';
$phpIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 1), FilesystemIterator::SKIP_DOTS));
foreach ($phpIterator as $phpFile) {
    if ($phpFile->isFile() && strtolower($phpFile->getExtension()) === 'php' && $phpFile->getPathname() !== __FILE__) {
        $content = (string) file_get_contents($phpFile->getPathname());
        if ($phpFile->getRealPath() === $environmentPath) {
            $content = preg_replace('/\bgetenv\s*\(/i', 'fairshare_allowed_env_reader(', $content) ?? $content;
        }
        $phpSources .= $content . "\n";
    }
}
$hasAlternateEnvLoader = preg_match('/(?:getenv\s*\(|parse_ini_file\s*\(|Dotenv|(?:config|dirname\(__DIR__\))\s*\.\s*[\'\"]\.env[\'\"])/i', $phpSources) === 1;
$check('No PHP module declares an alternate environment loader or root/config fallback', !$hasAlternateEnvLoader);

putenv('FAIRSHARE_TEST_RENDER_ENV=render-override-value');
$check('Shared environment loader prioritizes process environment variables for Render', fairshare_env('FAIRSHARE_TEST_RENDER_ENV') === 'render-override-value');
putenv('FAIRSHARE_TEST_RENDER_ENV');
$check('Shared environment loader returns default when neither process env nor data/.env defines key', fairshare_env('FAIRSHARE_TEST_RENDER_ENV', 'fallback-default') === 'fallback-default');

$settingsFrom = static function (array $values): callable {
    return static fn(string $key, string $default = ''): string => $values[$key] ?? $default;
};
$canonicalDb = fairshare_db_settings($settingsFrom(['DB_DATABASE' => 'canonical', 'DB_NAME' => 'legacy', 'DB_SSLMODE' => 'verify-full']));
$legacyDb = fairshare_db_settings($settingsFrom(['DB_DATABASE' => '', 'DB_NAME' => 'legacy']));
$defaultDb = fairshare_db_settings($settingsFrom([]));
$check('DB_DATABASE takes priority over DB_NAME', $canonicalDb['database'] === 'canonical');
$check('Blank DB_DATABASE falls back to DB_NAME', $legacyDb['database'] === 'legacy');
$check('Missing DB names and SSL mode keep postgres and require defaults', $defaultDb['database'] === 'postgres' && $defaultDb['sslmode'] === 'require');
$check('Configured SSL mode is retained', $canonicalDb['sslmode'] === 'verify-full');

$consumerFiles = [
    'Google' => dirname(__DIR__) . '/integrations/google/google_service.php',
    'GitHub' => dirname(__DIR__) . '/integrations/github/github_service.php',
    'Brevo' => dirname(__DIR__) . '/includes/mailer.php',
    'Registration' => dirname(__DIR__) . '/pages/auth/register.php',
];
$consumerKeys = [
    'Google' => ['GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI', 'APP_ENCRYPTION_KEY'],
    'GitHub' => ['GITHUB_APP_CLIENT_ID', 'GITHUB_APP_CLIENT_SECRET', 'GITHUB_APP_REDIRECT_URI'],
    'Brevo' => ['BREVO_API_KEY', 'BREVO_SENDER_EMAIL', 'BREVO_SENDER_NAME'],
    'Registration' => ['DOSEN_REGISTRATION_CODE'],
];
$allConsumersUseAppEnv = true;
$allConsumerKeysPresent = true;
foreach ($consumerFiles as $name => $path) {
    $source = (string) file_get_contents($path);
    $allConsumersUseAppEnv = $allConsumersUseAppEnv && str_contains($source, 'app_env(');
    foreach ($consumerKeys[$name] as $key) {
        $allConsumerKeysPresent = $allConsumerKeysPresent && str_contains($source, $key);
    }
}
$check('Google, GitHub, Brevo, and registration use app_env', $allConsumersUseAppEnv);
$check('All requested integration and registration keys remain referenced', $allConsumerKeysPresent);

$templatePath = dirname(__DIR__) . '/data/.env.example';
$template = is_file($templatePath) ? (string) file_get_contents($templatePath) : '';
$requiredTemplateKeys = ['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_SSLMODE', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI', 'APP_ENCRYPTION_KEY', 'GITHUB_APP_CLIENT_ID', 'GITHUB_APP_CLIENT_SECRET', 'GITHUB_APP_REDIRECT_URI', 'BREVO_API_KEY', 'BREVO_SENDER_EMAIL', 'BREVO_SENDER_NAME', 'DOSEN_REGISTRATION_CODE'];
$templateHasKeys = $template !== '';
foreach ($requiredTemplateKeys as $key) {
    $keyPattern = $key === 'DB_NAME'
        ? '/^(?:#\s*)?' . preg_quote($key, '/') . '=/m'
        : '/^' . preg_quote($key, '/') . '=/m';
    $templateHasKeys = $templateHasKeys && preg_match($keyPattern, $template) === 1;
}
$check('data/.env.example contains every required configuration key', $templateHasKeys);
$check('Template uses required SSL default and contains no non-placeholder secrets', str_contains($template, 'DB_SSLMODE=require') && !preg_match('/^(?:DB_PASSWORD|GOOGLE_CLIENT_SECRET|APP_ENCRYPTION_KEY|GITHUB_APP_CLIENT_SECRET|BREVO_API_KEY|DOSEN_REGISTRATION_CODE)=\S+/m', $template));

$session = [];
$flow = fs_github_start_link($session, '11111111-1111-4111-8111-111111111111', 1000, 'client-id', 'https://localhost/callback');
$check('State generated with sufficient entropy', strlen($flow['state']) === 64);
$check('State bound to FairShare user and start time', $session['github_oauth']['user_id'] === '11111111-1111-4111-8111-111111111111' && $session['github_oauth']['started_at'] === 1000);
$check('PKCE S256 challenge matches verifier', $flow['challenge'] === rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='));
$check('Authorization URL carries state, callback, and PKCE', str_contains($flow['authorization_url'], 'code_challenge_method=S256') && str_contains($flow['authorization_url'], rawurlencode('https://localhost/callback')));
$query = ['state' => $flow['state'], 'code' => 'test-code'];
$consumed = fs_github_consume_callback($query, $session, '11111111-1111-4111-8111-111111111111', 1100);
$check('Callback consumes valid state once', $consumed['code'] === 'test-code' && !isset($session['github_oauth']));
$check('State replay rejected', $throws(static fn() => fs_github_consume_callback($query, $session, '11111111-1111-4111-8111-111111111111', 1101)));

$expiredSession = [];
$expired = fs_github_start_link($expiredSession, '11111111-1111-4111-8111-111111111111', 1000, 'client-id', 'https://localhost/callback');
$check('Expired state rejected', $throws(static fn() => fs_github_consume_callback(['state' => $expired['state'], 'code' => 'x'], $expiredSession, '11111111-1111-4111-8111-111111111111', 1901)));
$missingCodeSession = [];
$missing = fs_github_start_link($missingCodeSession, '11111111-1111-4111-8111-111111111111', 2000, 'client-id', 'https://localhost/callback');
$check('Callback without code rejected', $throws(static fn() => fs_github_consume_callback(['state' => $missing['state']], $missingSession = $missingCodeSession, '11111111-1111-4111-8111-111111111111', 2001)));

$goodTransport = static fn(string $method, string $url, array $payload, array $headers): array => ['status' => 200, 'body' => ['id' => 12345, 'login' => 'fairshare-test']];
$identity = fs_github_fetch_identity('temporary-token', $goodTransport);
$check('Positive numeric GitHub user ID accepted', $identity['github_user_id'] === '12345');
$badIdTransport = static fn(string $method, string $url, array $payload, array $headers): array => ['status' => 200, 'body' => ['id' => 'not-numeric', 'login' => 'user']];
$check('Invalid numeric GitHub user ID rejected', $throws(static fn() => fs_github_fetch_identity('temporary-token', $badIdTransport)));
$errorTransport = static fn(string $method, string $url, array $payload, array $headers): array => ['status' => 403, 'body' => ['message' => 'forbidden']];
$check('GitHub API error is rejected', $throws(static fn() => fs_github_fetch_identity('temporary-token', $errorTransport)));
$tokenTransport = static function (string $method, string $url, array $payload, array $headers): array {
    return ['status' => 200, 'body' => ['access_token' => 'temporary-only-token']];
};
$token = fs_github_exchange_code('code', $flow['verifier'], ['client_id' => 'id', 'client_secret' => 'secret', 'redirect_uri' => 'https://localhost/callback'], $tokenTransport);
$check('Exchange returns token to caller without session persistence', $token === 'temporary-only-token' && !isset($session['github_access_token']));

$maxId = fs_github_normalize_user_id('9223372036854775807');
$check('PostgreSQL BIGINT maximum accepted exactly', $maxId === '9223372036854775807');
$check('PostgreSQL BIGINT maximum integer accepted exactly', fs_github_normalize_user_id(PHP_INT_MAX) === (string) PHP_INT_MAX);
$check('PostgreSQL BIGINT maximum plus one rejected', $throws(static fn() => fs_github_normalize_user_id('9223372036854775808')));
$check('Zero string and integer GitHub IDs rejected', $throws(static fn() => fs_github_normalize_user_id('0')) && $throws(static fn() => fs_github_normalize_user_id(0)));
$check('Negative string and integer GitHub IDs rejected', $throws(static fn() => fs_github_normalize_user_id('-1')) && $throws(static fn() => fs_github_normalize_user_id(-1)));
$check('Float, exponent, decimal, and non-digit IDs rejected', $throws(static fn() => fs_github_normalize_user_id(1.0)) && $throws(static fn() => fs_github_normalize_user_id('1e3')) && $throws(static fn() => fs_github_normalize_user_id('1.5')) && $throws(static fn() => fs_github_normalize_user_id('1x')));
$bigJsonTransport = static fn(string $method, string $url, array $payload, array $headers): array => ['status' => 200, 'body' => '{"id":9223372036854775808,"login":"oversized"}'];
$check('Out-of-range JSON integer is preserved as string then rejected precisely', $throws(static fn() => fs_github_fetch_identity('temporary-token', $bigJsonTransport)));

$fairshareUser = '11111111-1111-4111-8111-111111111111';
$sameId = '12345';
$transaction = static function (array &$state, array $identity, ?Throwable $profileError = null) use ($fairshareUser): void {
    fs_github_link_identity_with_repository(
        $fairshareUser,
        $identity,
        static function () use (&$state): void { $state['transaction'] = true; $state['before'] = $state['data']; },
        static function (string $uid, string $githubId, string $login) use (&$state): bool {
            $state['repo_args'] = [$uid, $githubId, $login];
            if (isset($state['duplicate_owner']) && $state['duplicate_owner'] !== $uid) throw new PDOException('duplicate', 23505);
            if (isset($state['data']['github_id']) && $state['data']['github_id'] !== $githubId) return false;
            $state['data']['github_id'] = $githubId;
            return true;
        },
        static function (string $uid, string $login) use (&$state, $profileError): void {
            if ($profileError !== null) throw $profileError;
            $state['data']['profile_login'] = $login;
        },
        static function () use (&$state): void { $state['committed'] = true; },
        static function () use (&$state): void { $state['data'] = $state['before']; $state['rolled_back'] = true; }
    );
};

$sameState = ['data' => ['github_id' => $sameId, 'profile_login' => 'old-login']];
$transaction($sameState, ['github_user_id' => $sameId, 'github_login' => 'new-login']);
$check('Same-ID reconnect updates username and commits', $sameState['committed'] && $sameState['data']['github_id'] === $sameId && $sameState['data']['profile_login'] === 'new-login');
$differentState = ['data' => ['github_id' => $sameId, 'profile_login' => 'old-login']];
$differentRejected = $throws(static function () use (&$differentState, $transaction): void { $transaction($differentState, ['github_user_id' => '54321', 'github_login' => 'other']); });
$check('Different-ID reconnect rejected without changing mapping', $differentRejected && ($differentState['rolled_back'] ?? false) && $differentState['data']['github_id'] === $sameId);
$duplicateState = ['data' => [], 'duplicate_owner' => '22222222-2222-4222-8222-222222222222'];
$duplicateRejected = $throws(static function () use (&$duplicateState, $transaction, $sameId): void { $transaction($duplicateState, ['github_user_id' => $sameId, 'github_login' => 'test']); });
$check('Duplicate GitHub identity owned by another FairShare user is rejected', $duplicateRejected && ($duplicateState['rolled_back'] ?? false));
$rollbackState = ['data' => ['github_id' => null, 'profile_login' => null]];
$profileFailed = $throws(static function () use (&$rollbackState, $transaction, $sameId): void { $transaction($rollbackState, ['github_user_id' => $sameId, 'github_login' => 'test'], new RuntimeException('profile write failed')); });
$check('Profile update failure rolls back mapping transaction', $profileFailed && ($rollbackState['rolled_back'] ?? false) && $rollbackState['data']['github_id'] === null);

$disconnectState = ['data' => ['owner' => $fairshareUser, 'active' => true, 'profile_login' => 'test']];
fs_github_disconnect_with_repository(
    $fairshareUser,
    static function () use (&$disconnectState): void { $disconnectState['transaction'] = true; },
    static function (string $uid) use (&$disconnectState): void { $disconnectState['deactivated_user'] = $uid; $disconnectState['data']['active'] = false; },
    static function (string $uid) use (&$disconnectState): void { $disconnectState['cleared_user'] = $uid; $disconnectState['data']['profile_login'] = null; },
    static function () use (&$disconnectState): void { $disconnectState['committed'] = true; },
    static function () use (&$disconnectState): void { $disconnectState['rolled_back'] = true; }
);
$check('Disconnect targets only the authenticated user and soft-deactivates mapping', $disconnectState['deactivated_user'] === $fairshareUser && $disconnectState['cleared_user'] === $fairshareUser && !$disconnectState['data']['active'] && $disconnectState['committed']);

$configFailureSession = [];
$configFailure = fs_github_start_link($configFailureSession, $fairshareUser, 3000, 'client-id', 'https://localhost/callback');
$exchangeCalled = false;
$configFailed = $throws(static function () use (&$configFailureSession, $configFailure, $fairshareUser, &$exchangeCalled): void { fs_github_process_callback(
    ['state' => $configFailure['state'], 'code' => 'must-not-exchange'],
    $configFailureSession,
    $fairshareUser,
    3001,
    static function (): array { throw new RuntimeException('config unavailable'); },
    static function () use (&$exchangeCalled): string { $exchangeCalled = true; return ''; },
    static fn(): array => [],
    static function (): void {}
); });
$check('State consumed on configuration failure before exchange', $configFailed && !isset($configFailureSession['github_oauth']) && !$exchangeCalled);

$badStateSession = [];
$badState = fs_github_start_link($badStateSession, $fairshareUser, 4000, 'client-id', 'https://localhost/callback');
$exchangeCalled = false;
$badStateRejected = $throws(static function () use (&$badStateSession, $fairshareUser, &$exchangeCalled): void { fs_github_process_callback(
    ['state' => 'wrong-state', 'code' => 'must-not-exchange'],
    $badStateSession,
    $fairshareUser,
    4001,
    static fn(): array => [],
    static function () use (&$exchangeCalled): string { $exchangeCalled = true; return ''; },
    static fn(): array => [],
    static function (): void {}
); });
$check('Invalid callback state is consumed and never triggers code exchange', $badStateRejected && !$exchangeCalled && !isset($badStateSession['github_oauth']));

$persistArgs = null;
$tokenTransport = static function (string $method, string $url, array $payload, array $headers): array {
    return ['status' => 200, 'body' => ['access_token' => 'ephemeral-token']];
};
$noTokenSession = [];
$noTokenFlow = fs_github_start_link($noTokenSession, $fairshareUser, 5000, 'client-id', 'https://localhost/callback');
fs_github_process_callback(
    ['state' => $noTokenFlow['state'], 'code' => 'temporary-code'],
    $noTokenSession,
    $fairshareUser,
    5001,
    static fn(): array => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect_uri' => 'https://localhost/callback'],
    static fn(string $code, string $verifier, array $config): string => fs_github_exchange_code($code, $verifier, $config, $tokenTransport),
    static fn(string $token): array => $token === 'ephemeral-token' ? ['github_user_id' => $sameId, 'github_login' => 'linked'] : [],
    static function (string $uid, array $identity) use (&$persistArgs): void { $persistArgs = func_get_args(); }
);
$check('Token is not passed to account repository or stored in session', count($persistArgs) === 2 && !in_array('ephemeral-token', $persistArgs, true) && !isset($noTokenSession['github_access_token']));

// Regression tests for multi-user GitHub OAuth account linking against fs_github_link_identity() & fs_github_disconnect()
final class FsGitHubMockStatement extends PDOStatement
{
    private Closure $executor;
    private array $rows = [];
    private int $cursor = 0;
    private int $affected = 0;

    public function __construct(Closure $executor)
    {
        $this->executor = $executor;
    }

    public function execute(?array $params = null): bool
    {
        $result = ($this->executor)($params ?? []);
        $this->rows = $result['rows'] ?? [];
        $this->affected = (int) ($result['rowCount'] ?? count($this->rows));
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->cursor >= count($this->rows)) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_NUM);
        if (!is_array($row)) {
            return false;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class FsGitHubMockPdo extends PDO
{
    public array $users = [];
    public array $accounts = [];
    public bool $simulateConcurrentGitHubIdRace = false;
    private bool $inTx = false;
    private array $txSnapshot = [];
    private array $savepoints = [];
    private int $seq = 1;

    public function __construct() {}

    public function beginTransaction(): bool
    {
        $this->inTx = true;
        $this->txSnapshot = ['users' => $this->users, 'accounts' => $this->accounts];
        $this->savepoints = [];
        return true;
    }

    public function commit(): bool
    {
        $this->inTx = false;
        $this->txSnapshot = [];
        $this->savepoints = [];
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->inTx) {
            $this->users = $this->txSnapshot['users'];
            $this->accounts = $this->txSnapshot['accounts'];
        }
        $this->inTx = false;
        $this->txSnapshot = [];
        $this->savepoints = [];
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function exec(string $statement): int|false
    {
        if (preg_match('/^SAVEPOINT\s+(\w+)$/i', trim($statement), $m)) {
            $this->savepoints[$m[1]] = ['users' => $this->users, 'accounts' => $this->accounts];
            return 0;
        }
        if (preg_match('/^ROLLBACK\s+TO\s+SAVEPOINT\s+(\w+)$/i', trim($statement), $m)) {
            if (isset($this->savepoints[$m[1]])) {
                $this->users = $this->savepoints[$m[1]]['users'];
                $this->accounts = $this->savepoints[$m[1]]['accounts'];
            }
            return 0;
        }
        if (preg_match('/^RELEASE\s+SAVEPOINT\s+(\w+)$/i', trim($statement), $m)) {
            unset($this->savepoints[$m[1]]);
            return 0;
        }
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $pdo = $this;
        return new FsGitHubMockStatement(static function (array $params) use ($pdo, $query): array {
            if (str_contains($query, 'FROM public.github_user_accounts') && str_contains($query, 'WHERE github_user_id =')) {
                $gid = (string) $params['github_user_id'];
                foreach ($pdo->accounts as $acc) {
                    if ($acc['github_user_id'] === $gid && $acc['disconnected_at'] === null) {
                        return ['rows' => [['user_id' => $acc['user_id']]]];
                    }
                }
                return ['rows' => []];
            }
            if (str_contains($query, 'FROM public.github_user_accounts') && str_contains($query, 'WHERE user_id =')) {
                $uid = strtolower((string) $params['user_id']);
                foreach ($pdo->accounts as $acc) {
                    if ($acc['user_id'] === $uid && $acc['disconnected_at'] === null) {
                        return ['rows' => [['id' => $acc['id'], 'github_user_id' => $acc['github_user_id']]]];
                    }
                }
                return ['rows' => []];
            }
            if (str_contains($query, 'UPDATE public.github_user_accounts') && str_contains($query, 'SET github_login =')) {
                $id = (string) $params['id'];
                foreach ($pdo->accounts as &$acc) {
                    if ($acc['id'] === $id && $acc['disconnected_at'] === null) {
                        $acc['github_login'] = (string) $params['github_login'];
                        return ['rows' => [], 'rowCount' => 1];
                    }
                }
                return ['rows' => [], 'rowCount' => 0];
            }
            if (str_contains($query, 'INSERT INTO public.github_user_accounts')) {
                $uid = strtolower((string) $params['user_id']);
                $gid = (string) $params['github_user_id'];
                $login = (string) $params['github_login'];
                if ($pdo->simulateConcurrentGitHubIdRace) {
                    $pdo->simulateConcurrentGitHubIdRace = false;
                    throw new PDOException('SQLSTATE[23505]: Unique violation: uq_github_user_accounts_active_github_id', 23505);
                }
                foreach ($pdo->accounts as $acc) {
                    if ($acc['github_user_id'] === $gid && $acc['disconnected_at'] === null && $acc['user_id'] !== $uid) {
                        throw new PDOException('SQLSTATE[23505]: Unique violation: uq_github_user_accounts_active_github_id', 23505);
                    }
                }
                foreach ($pdo->accounts as &$acc) {
                    if ($acc['user_id'] === $uid && $acc['disconnected_at'] === null) {
                        if ($acc['github_user_id'] !== $gid) {
                            return ['rows' => [], 'rowCount' => 0];
                        }
                        $acc['github_login'] = $login;
                        return ['rows' => [], 'rowCount' => 1];
                    }
                }
                $pdo->accounts[] = [
                    'id' => sprintf('00000000-0000-4000-8000-%012d', $pdo->seq++),
                    'user_id' => $uid,
                    'github_user_id' => $gid,
                    'github_login' => $login,
                    'disconnected_at' => null,
                ];
                return ['rows' => [], 'rowCount' => 1];
            }
            if (str_contains($query, 'UPDATE public.github_user_accounts SET disconnected_at =')) {
                $uid = strtolower((string) $params['user_id']);
                $count = 0;
                foreach ($pdo->accounts as &$acc) {
                    if ($acc['user_id'] === $uid && $acc['disconnected_at'] === null) {
                        $acc['disconnected_at'] = '2026-12-05T00:00:00Z';
                        $count++;
                    }
                }
                return ['rows' => [], 'rowCount' => $count];
            }
            if (str_contains($query, 'SELECT 1 FROM public.users WHERE id =')) {
                $uid = strtolower((string) $params['user_id']);
                return ['rows' => isset($pdo->users[$uid]) ? [[1]] : []];
            }
            if (str_contains($query, 'SELECT 1 FROM public.users WHERE github_username =')) {
                $login = (string) $params['login'];
                $uid = strtolower((string) $params['user_id']);
                foreach ($pdo->users as $otherUid => $u) {
                    if ($otherUid !== $uid && $u['github_username'] === $login) {
                        return ['rows' => [[1]]];
                    }
                }
                return ['rows' => []];
            }
            if (str_contains($query, 'UPDATE public.users SET github_username = NULL')) {
                $uid = strtolower((string) $params['user_id']);
                if (!isset($pdo->users[$uid])) {
                    return ['rows' => [], 'rowCount' => 0];
                }
                $pdo->users[$uid]['github_username'] = null;
                return ['rows' => [], 'rowCount' => 1];
            }
            if (str_contains($query, 'UPDATE public.users SET github_username = :login')) {
                $uid = strtolower((string) $params['user_id']);
                $login = (string) $params['login'];
                if (!isset($pdo->users[$uid])) {
                    return ['rows' => [], 'rowCount' => 0];
                }
                foreach ($pdo->users as $otherUid => $u) {
                    if ($otherUid !== $uid && $u['github_username'] === $login) {
                        throw new PDOException('SQLSTATE[23505]: Unique violation: users_github_username_key', 23505);
                    }
                }
                $pdo->users[$uid]['github_username'] = $login;
                return ['rows' => [], 'rowCount' => 1];
            }
            throw new RuntimeException('Unexpected query in FsGitHubMockPdo: ' . $query);
        });
    }
}

$studentA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$studentB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$mockPdo = new FsGitHubMockPdo();
$mockPdo->users = [
    $studentA => ['github_username' => null],
    $studentB => ['github_username' => null],
];

// 1. Two students link different GitHub accounts: both succeed.
fs_github_link_identity($mockPdo, $studentA, ['github_user_id' => '1001', 'github_login' => 'mhs-alpha']);
fs_github_link_identity($mockPdo, $studentB, ['github_user_id' => '1002', 'github_login' => 'mhs-beta']);
$check('Two students linking different GitHub accounts both succeed', count($mockPdo->accounts) === 2 && $mockPdo->users[$studentA]['github_username'] === 'mhs-alpha' && $mockPdo->users[$studentB]['github_username'] === 'mhs-beta');

// 2. One GitHub ID cannot be actively linked to two students (takeover rejected).
$studentC = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
$mockPdo->users[$studentC] = ['github_username' => null];
$takeoverRejected = $throws(static fn() => fs_github_link_identity($mockPdo, $studentC, ['github_user_id' => '1001', 'github_login' => 'mhs-alpha']));
$check('Active GitHub ID takeover by another student is rejected', $takeoverRejected && count($mockPdo->accounts) === 2 && $mockPdo->users[$studentC]['github_username'] === null);

// 3. Username changes while numeric ID stays the same: still recognized as same account and updated.
fs_github_link_identity($mockPdo, $studentA, ['github_user_id' => '1001', 'github_login' => 'mhs-alpha-renamed']);
$activeA = array_values(array_filter($mockPdo->accounts, static fn(array $r): bool => $r['user_id'] === $studentA && $r['disconnected_at'] === null));
$check('Username change with same numeric GitHub ID updates github_login and profile', count($activeA) === 1 && $activeA[0]['github_login'] === 'mhs-alpha-renamed' && $mockPdo->users[$studentA]['github_username'] === 'mhs-alpha-renamed');

// 4. Disconnected mapping can be safely re-linked (by another student) without deleting history.
fs_github_disconnect($mockPdo, $studentA);
fs_github_link_identity($mockPdo, $studentC, ['github_user_id' => '1001', 'github_login' => 'mhs-alpha-relinked']);
$historyA = array_values(array_filter($mockPdo->accounts, static fn(array $r): bool => $r['user_id'] === $studentA));
$activeC = array_values(array_filter($mockPdo->accounts, static fn(array $r): bool => $r['user_id'] === $studentC && $r['disconnected_at'] === null));
$check('Disconnected GitHub ID can be re-linked safely while preserving disconnected history', count($historyA) === 1 && $historyA[0]['disconnected_at'] !== null && count($activeC) === 1 && $activeC[0]['github_user_id'] === '1001');

// 5. Legacy users.github_username collision on another user does not block verified OAuth or alter other profile.
$studentD = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
$studentE = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
$mockPdo->users[$studentD] = ['github_username' => 'shared-legacy-login'];
$mockPdo->users[$studentE] = ['github_username' => null];
fs_github_link_identity($mockPdo, $studentE, ['github_user_id' => '1003', 'github_login' => 'shared-legacy-login']);
$activeE = array_values(array_filter($mockPdo->accounts, static fn(array $r): bool => $r['user_id'] === $studentE && $r['disconnected_at'] === null));
$check('Legacy github_username collision does not block verified OAuth or modify other user profile', count($activeE) === 1 && $activeE[0]['github_user_id'] === '1003' && $mockPdo->users[$studentD]['github_username'] === 'shared-legacy-login');

// 6. Concurrent linking of the same GitHub ID does not produce duplicate ownership.
$studentF = 'ffffffff-ffff-4fff-8fff-ffffffffffff';
$mockPdo->users[$studentF] = ['github_username' => null];
$mockPdo->simulateConcurrentGitHubIdRace = true;
$raceRejected = $throws(static fn() => fs_github_link_identity($mockPdo, $studentF, ['github_user_id' => '1004', 'github_login' => 'race-user']));
$active1004 = array_values(array_filter($mockPdo->accounts, static fn(array $r): bool => $r['github_user_id'] === '1004' && $r['disconnected_at'] === null));
$check('Concurrent linking conflict is rejected and rolls back without duplicate ownership', $raceRejected && count($active1004) === 0 && !$mockPdo->inTransaction());

// 7. Migration 008 structure & safety verification (without modifying 005/006/007).
$migration008Path = dirname(__DIR__) . '/database/migrations/008_fix_github_multiuser_linking.sql';
$migration008 = is_file($migration008Path) ? (string) file_get_contents($migration008Path) : '';
$check('Migration 008 defines preflight, transaction, partial unique indexes, verification, and no CASCADE drop',
    $migration008 !== ''
    && str_contains($migration008, 'BEGIN;')
    && str_contains($migration008, '$preflight$')
    && str_contains($migration008, '$verify$')
    && str_contains($migration008, 'uq_github_user_accounts_active_user')
    && str_contains($migration008, 'uq_github_user_accounts_active_github_id')
    && str_contains($migration008, 'WHERE disconnected_at IS NULL')
    && !preg_match('/DROP\s+CONSTRAINT[^;]*CASCADE/i', $migration008));

// 8. Production authorization URL & localhost-in-production rejection.
$prevCid = getenv('GITHUB_APP_CLIENT_ID');
$prevCs = getenv('GITHUB_APP_CLIENT_SECRET');
$prevRu = getenv('GITHUB_APP_REDIRECT_URI');
putenv('GITHUB_APP_CLIENT_ID=Iv1.railwaytestclient');
putenv('GITHUB_APP_CLIENT_SECRET=secret-placeholder-value');
putenv('GITHUB_APP_REDIRECT_URI=https://fairshare-core-production.up.railway.app/integrations/github/callback.php');
$prodCfg = fs_github_config('fairshare-core-production.up.railway.app');
$prodSession = [];
$prodFlow = fs_github_start_link($prodSession, $studentA, 1700000000, $prodCfg['client_id'], $prodCfg['redirect_uri']);
$prodQuery = [];
parse_str((string) parse_url($prodFlow['authorization_url'], PHP_URL_QUERY), $prodQuery);
$check(
    'Production authorization URL uses exact HTTPS Railway callback and GitHub App client_id',
    str_starts_with($prodFlow['authorization_url'], 'https://github.com/login/oauth/authorize?')
    && ($prodQuery['client_id'] ?? '') === 'Iv1.railwaytestclient'
    && ($prodQuery['redirect_uri'] ?? '') === 'https://fairshare-core-production.up.railway.app/integrations/github/callback.php'
    && ($prodQuery['code_challenge_method'] ?? '') === 'S256'
);

putenv('GITHUB_APP_REDIRECT_URI=http://localhost:8000/integrations/github/callback.php');
$rejectLocalInProd = $throws(static fn() => fs_github_config('fairshare-core-production.up.railway.app'));
$allowLocalInDev = fs_github_config('localhost:8000')['redirect_uri'] === 'http://localhost:8000/integrations/github/callback.php';
$check('Production host rejects localhost redirect_uri while local dev allows it', $rejectLocalInProd && $allowLocalInDev);

if ($prevCid === false) { putenv('GITHUB_APP_CLIENT_ID'); } else { putenv('GITHUB_APP_CLIENT_ID=' . $prevCid); }
if ($prevCs === false) { putenv('GITHUB_APP_CLIENT_SECRET'); } else { putenv('GITHUB_APP_CLIENT_SECRET=' . $prevCs); }
if ($prevRu === false) { putenv('GITHUB_APP_REDIRECT_URI'); } else { putenv('GITHUB_APP_REDIRECT_URI=' . $prevRu); }

// 9. Webhook X-Hub-Signature-256 verification (valid vs invalid/missing).
$whPayload = '{"ref":"refs/heads/main","commits":[]}';
$whSecret = 'webhook-test-secret-only';
$validSig = 'sha256=' . hash_hmac('sha256', $whPayload, $whSecret);
$check(
    'Webhook signature verification accepts valid HMAC-SHA256 and rejects tampered/missing signatures',
    fs_github_verify_webhook_signature($whPayload, $validSig, $whSecret)
    && !fs_github_verify_webhook_signature($whPayload, 'sha256=' . str_repeat('0', 64), $whSecret)
    && !fs_github_verify_webhook_signature($whPayload, '', $whSecret)
    && !fs_github_verify_webhook_signature($whPayload . ' ', $validSig, $whSecret)
);

// 10. Commit ingestion pipeline: numeric GitHub ID mapping, duplicate commit dedup, and telemetry storage.
$telemetryStore = [];
$verifiedMap = ['2001' => $studentA];
$taskCtx = ['task_id' => '11111111-1111-4111-8111-111111111111', 'group_id' => '22222222-2222-4222-8222-222222222222', 'task_type' => 'github'];
$sampleCommits = [
    ['sha' => 'abcdef1234567890abcdef1234567890abcdef12', 'timestamp' => '2026-12-01T10:00:00Z', 'author_github_id' => '2001'],
    ['sha' => 'abcdef1234567890abcdef1234567890abcdef12', 'timestamp' => '2026-12-01T10:00:00Z', 'author_github_id' => '2001'],
    ['sha' => '1234567890abcdef1234567890abcdef12345678', 'timestamp' => '2026-12-01T10:05:00Z', 'author_github_id' => '9999'],
];
$ingestStats = fs_github_ingest_commits(
    $sampleCommits,
    $taskCtx,
    static fn(string $gid): ?string => $verifiedMap[$gid] ?? null,
    static fn(array $event, array $ctx): array => [
        'is_valid' => !empty($event['actor_attributed']),
        'validation_status' => !empty($event['actor_attributed']) ? 'valid' : 'unattributed',
        'validation_reason' => !empty($event['actor_attributed']) ? 'ok' : 'actor_not_verified',
        'reason_description' => '',
        'validation_version' => 'v1',
        'validated_at' => '2026-12-01T10:00:00Z',
        'actor_attributed' => !empty($event['actor_attributed']),
        'attribution_method' => $event['attribution_method'],
        'raw_delta' => 1.0,
        'filtered_delta' => !empty($event['actor_attributed']) ? 1.0 : 0.0,
    ],
    static function (array $row) use (&$telemetryStore): int {
        $key = $row['task_id'] . '|' . $row['external_id'];
        if (isset($telemetryStore[$key])) {
            return 0;
        }
        $telemetryStore[$key] = $row;
        return 1;
    },
    'fairshare-org/fairshare-repo',
    'delivery-xyz'
);
$firstRow = $telemetryStore['11111111-1111-4111-8111-111111111111|github:commit:abcdef1234567890abcdef1234567890abcdef12'] ?? null;
$secondRow = $telemetryStore['11111111-1111-4111-8111-111111111111|github:commit:1234567890abcdef1234567890abcdef12345678'] ?? null;
$check(
    'Commit pipeline maps numeric GitHub ID, deduplicates SHA, and records telemetry metadata',
    $ingestStats['inserted'] === 2
    && $ingestStats['valid'] === 1
    && $ingestStats['unattributed'] === 1
    && $ingestStats['skipped_duplicates'] === 1
    && is_array($firstRow)
    && $firstRow['user_id'] === $studentA
    && $firstRow['filtered_delta'] === 1.0
    && ($firstRow['metadata']['attribution_method'] ?? '') === 'github_app_numeric_id'
    && ($firstRow['metadata']['github_delivery_id'] ?? '') === 'delivery-xyz'
    && is_array($secondRow)
    && $secondRow['user_id'] === null
    && $secondRow['filtered_delta'] === 0.0
);

echo "RESULT: PASS {$passed}, FAIL {$failed}\n";
exit($failed === 0 ? 0 : 1);
