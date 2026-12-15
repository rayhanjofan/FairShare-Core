<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}
require_once FS_ROOT . '/includes/bootstrap.php';
require_once FS_ROOT . '/includes/validation_v2.php';

/** Safely detect the migration-005 table; database errors are allowed to surface. */
function fs_github_app_schema_available(PDO $pdo): bool
{
    $statement = $pdo->query("SELECT COALESCE((SELECT c.relkind = 'r' FROM pg_catalog.pg_class AS c WHERE c.oid = pg_catalog.to_regclass('public.github_user_accounts')), FALSE)");
    if (!$statement) {
        throw new RuntimeException('Tidak dapat memeriksa ketersediaan tabel GitHub App.');
    }
    return (bool) $statement->fetchColumn();
}

/** Do not invoke the account reader when migration 005 has not created its table. */
function fs_github_account_if_available(bool $schemaAvailable, callable $reader): ?array
{
    if (!$schemaAvailable) {
        return null;
    }
    $account = $reader();
    return is_array($account) ? $account : null;
}

/** @return array{class:string,label:string} */
function fs_github_account_status(bool $schemaAvailable, ?array $account, string $legacyUsername): array
{
    if (!$schemaAvailable) {
        return ['class' => 'warning', 'label' => 'GitHub App belum diaktifkan'];
    }
    if ($account !== null) {
        return ['class' => 'success', 'label' => 'Akun GitHub terverifikasi'];
    }
    if ($legacyUsername !== '') {
        return ['class' => 'warning', 'label' => 'Username tersimpan, belum terverifikasi'];
    }
    return ['class' => 'muted', 'label' => 'Belum terhubung'];
}

function fs_github_config(string $requestHost = ''): array
{
    $config = [
        'client_id' => trim(app_env('GITHUB_APP_CLIENT_ID')),
        'client_secret' => trim(app_env('GITHUB_APP_CLIENT_SECRET')),
        'redirect_uri' => trim(app_env('GITHUB_APP_REDIRECT_URI')),
    ];
    $effectiveHost = $requestHost !== '' ? $requestHost : (string) ($_SERVER['HTTP_HOST'] ?? '');
    $effectiveHost = strtolower(trim((string) (explode(':', $effectiveHost, 2)[0] ?? '')));
    $isProductionRequest = $effectiveHost !== '' && !in_array($effectiveHost, ['localhost', '127.0.0.1'], true);

    $uri = parse_url($config['redirect_uri']);
    $scheme = strtolower((string) ($uri['scheme'] ?? ''));
    $redirectHost = strtolower((string) ($uri['host'] ?? ''));
    $isLocalRedirect = in_array($redirectHost, ['localhost', '127.0.0.1'], true);

    $validUri = $uri !== false
        && in_array($scheme, ['https', 'http'], true)
        && $redirectHost !== ''
        && ($scheme === 'https' || ($isLocalRedirect && !$isProductionRequest))
        && (!$isProductionRequest || !$isLocalRedirect);
    if ($config['client_id'] === '' || $config['client_secret'] === '' || !$validUri) {
        throw new RuntimeException('Konfigurasi GitHub App belum lengkap atau callback URL tidak aman.');
    }
    return $config;
}

function fs_github_pkce_challenge(string $verifier): string
{
    if (strlen($verifier) < 43 || strlen($verifier) > 128) {
        throw new InvalidArgumentException('PKCE verifier length is invalid.');
    }
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

function fs_github_start_link(array &$session, string $userId, int $now, string $clientId, string $redirectUri): array
{
    if (!valid_uuid($userId)) {
        throw new InvalidArgumentException('Pengguna FairShare tidak valid.');
    }
    $state = bin2hex(random_bytes(32));
    $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
    $session['github_oauth'] = [
        'state' => $state,
        'verifier' => $verifier,
        'started_at' => $now,
        'user_id' => strtolower($userId),
    ];
    return [
        'state' => $state,
        'verifier' => $verifier,
        'challenge' => fs_github_pkce_challenge($verifier),
        'authorization_url' => 'https://github.com/login/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => fs_github_pkce_challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986),
    ];
}

function fs_github_consume_callback(array $query, array &$session, string $userId, int $now): array
{
    $pending = $session['github_oauth'] ?? null;
    unset($session['github_oauth']); // Single use even if callback validation fails.
    if (!is_array($pending)) {
        throw new RuntimeException('State GitHub tidak ada atau sudah digunakan.');
    }
    $returnedState = (string) ($query['state'] ?? '');
    if ($returnedState === '' || !hash_equals((string) ($pending['state'] ?? ''), $returnedState)) {
        throw new RuntimeException('Validasi state GitHub gagal.');
    }
    $started = (int) ($pending['started_at'] ?? 0);
    if ($started <= 0 || $started > $now || $started < $now - 900) {
        throw new RuntimeException('Sesi linking GitHub kedaluwarsa.');
    }
    if (!hash_equals((string) ($pending['user_id'] ?? ''), strtolower($userId))) {
        throw new RuntimeException('Sesi linking tidak cocok dengan akun FairShare.');
    }
    if (!empty($query['error'])) {
        throw new RuntimeException('Otorisasi GitHub dibatalkan atau ditolak.');
    }
    $code = trim((string) ($query['code'] ?? ''));
    $verifier = (string) ($pending['verifier'] ?? '');
    if ($code === '' || $verifier === '') {
        throw new RuntimeException('Callback GitHub tidak memiliki code atau PKCE verifier.');
    }
    return ['code' => $code, 'verifier' => $verifier];
}

function fs_github_process_callback(
    array $query,
    array &$session,
    string $userId,
    int $now,
    callable $configLoader,
    callable $codeExchanger,
    callable $identityFetcher,
    callable $identityPersister,
    ?callable $stageReporter = null
): array {
    $report = static function (string $stage) use ($stageReporter): void {
        if ($stageReporter !== null) {
            $stageReporter($stage);
        }
    };

    $report('consume_callback_state');
    $callback = fs_github_consume_callback($query, $session, $userId, $now);

    $report('load_github_config');
    $config = $configLoader();

    $report('exchange_authorization_code');
    $token = $codeExchanger($callback['code'], $callback['verifier'], $config);
    try {
        $report('fetch_github_identity');
        $identity = $identityFetcher($token);

        $report('validate_github_identity');
        if (!is_array($identity)
            || trim((string) ($identity['github_login'] ?? '')) === ''
            || ($identity['github_user_id'] ?? '') === '') {
            throw new RuntimeException('Identitas GitHub tidak lengkap.');
        }

        $report('link_identity_database');
        $identityPersister($userId, $identity);

        $report('callback_complete');
        return $identity;
    } finally {
        unset($token);
    }
}

function fs_github_normalize_user_id(mixed $rawId): string
{
    if (is_int($rawId)) {
        if ($rawId <= 0) {
            throw new RuntimeException('GitHub API tidak memberikan numeric user ID yang valid.');
        }
        $id = (string) $rawId;
    } elseif (is_string($rawId) && preg_match('/^[0-9]+$/D', $rawId)) {
        $id = ltrim($rawId, '0');
    } else {
        // Reject floats (including values produced by imprecise JSON decoding),
        // exponent notation, decimals, signs, and non-digit characters.
        throw new RuntimeException('GitHub API tidak memberikan numeric user ID yang valid.');
    }
    if ($id === '' || $id === '0') {
        throw new RuntimeException('GitHub API tidak memberikan numeric user ID yang valid.');
    }
    $max = '9223372036854775807';
    if (strlen($id) > strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) > 0)) {
        throw new RuntimeException('GitHub user ID berada di luar rentang database.');
    }
    return $id;
}

class FsGitHubRateLimitException extends RuntimeException
{
    private int $httpStatus;
    private int $retryAfterSeconds;
    private string $retryAfterAt;
    private array $details;

    public function __construct(
        string $message,
        int $httpStatus,
        int $retryAfterSeconds,
        string $retryAfterAt,
        array $details = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
        $this->httpStatus = $httpStatus;
        $this->retryAfterSeconds = $retryAfterSeconds;
        $this->retryAfterAt = $retryAfterAt;
        $this->details = $details;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getRetryAfterSeconds(): int
    {
        return $this->retryAfterSeconds;
    }

    public function getRetryAfterAt(): string
    {
        return $this->retryAfterAt;
    }

    public function getDetails(): array
    {
        return $this->details;
    }
}

/**
 * Normalize HTTP response headers from either cURL header lines or mock transport arrays.
 *
 * @return array<string, string> Lowercased header name => value
 */
function fs_github_normalize_response_headers(array $rawHeaders): array
{
    $normalized = [];
    foreach ($rawHeaders as $key => $val) {
        if (is_int($key) && is_string($val)) {
            $pos = strpos($val, ':');
            if ($pos !== false) {
                $name = strtolower(trim(substr($val, 0, $pos)));
                $value = trim(substr($val, $pos + 1));
                if ($name !== '') {
                    $normalized[$name] = $value;
                }
            }
        } elseif (is_string($key)) {
            $name = strtolower(trim($key));
            if ($name !== '') {
                $normalized[$name] = is_array($val) ? implode(', ', array_map('strval', $val)) : trim((string) $val);
            }
        }
    }
    return $normalized;
}

/**
 * Execute a GitHub JSON HTTP request and return status, normalized headers, and decoded body.
 *
 * @return array{status: int, headers: array<string, string>, data: array}
 */
function fs_github_http_json_with_headers(string $method, string $url, array $payload, array $headers = [], ?callable $transport = null): array
{
    $responseHeaders = [];
    if ($transport !== null) {
        $response = $transport($method, $url, $payload, $headers);
        if (!is_array($response) || !isset($response['status'], $response['body'])) {
            throw new RuntimeException('Respons GitHub tidak valid.');
        }
        $status = (int) $response['status'];
        if (is_array($response['headers'] ?? null)) {
            $responseHeaders = fs_github_normalize_response_headers($response['headers']);
        }
        $data = is_array($response['body'])
            ? $response['body']
            : json_decode((string) $response['body'], true, 512, JSON_BIGINT_AS_STRING);
    } else {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('HTTP client GitHub tidak tersedia.');
        }
        $requestHeaders = array_merge(['Accept: application/vnd.github+json', 'User-Agent: FairShare'], $headers);
        $rawHeaderLines = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$rawHeaderLines): int {
                $rawHeaderLines[] = $headerLine;
                return strlen($headerLine);
            },
        ]);
        if ($payload !== []) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $requestHeaders[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $requestHeaders);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            throw new RuntimeException('Permintaan GitHub gagal: ' . ($error !== '' ? $error : 'transport error'));
        }
        $responseHeaders = fs_github_normalize_response_headers($rawHeaderLines);
        $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
    }

    if ($status === 403 || $status === 429) {
        $retryAfterHeader = $responseHeaders['retry-after'] ?? '';
        $remainingHeader = $responseHeaders['x-ratelimit-remaining'] ?? '';
        $resetHeader = $responseHeaders['x-ratelimit-reset'] ?? '';
        $apiMsg = is_array($data) ? strtolower(trim((string) ($data['message'] ?? ''))) : '';
        $isRateLimit = $status === 429
            || $retryAfterHeader !== ''
            || $remainingHeader === '0'
            || str_contains($apiMsg, 'rate limit');

        if ($isRateLimit) {
            $now = time();
            if ($retryAfterHeader !== '' && ctype_digit($retryAfterHeader)) {
                $retryAfterSeconds = max(1, (int) $retryAfterHeader);
            } elseif ($resetHeader !== '' && ctype_digit($resetHeader)) {
                $retryAfterSeconds = max(1, (int) $resetHeader - $now);
            } else {
                $retryAfterSeconds = 60;
            }
            $retryAfterAt = gmdate('Y-m-d\TH:i:s\Z', $now + $retryAfterSeconds);
            throw new FsGitHubRateLimitException(
                'Batas rate limit GitHub API tercapai (HTTP ' . $status . '). Coba lagi pada ' . $retryAfterAt . '.',
                $status,
                $retryAfterSeconds,
                $retryAfterAt,
                [
                    'http_status' => $status,
                    'retry_after_seconds' => $retryAfterSeconds,
                    'retry_after_at' => $retryAfterAt,
                    'x_ratelimit_remaining' => $remainingHeader !== '' ? $remainingHeader : null,
                    'x_ratelimit_reset' => $resetHeader !== '' ? $resetHeader : null,
                ]
            );
        }
    }

    if ($status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException('GitHub API mengembalikan error HTTP ' . $status . '.');
    }

    return [
        'status' => $status,
        'headers' => $responseHeaders,
        'data' => $data,
    ];
}

function fs_github_http_json(string $method, string $url, array $payload, array $headers = [], ?callable $transport = null): array
{
    return fs_github_http_json_with_headers($method, $url, $payload, $headers, $transport)['data'];
}

function fs_github_exchange_code(string $code, string $verifier, array $config, ?callable $transport = null): string
{
    $data = fs_github_http_json('POST', 'https://github.com/login/oauth/access_token', [
        'client_id' => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'code' => $code,
        'redirect_uri' => $config['redirect_uri'],
        'code_verifier' => $verifier,
    ], ['Accept: application/json'], $transport);
    $token = trim((string) ($data['access_token'] ?? ''));
    if ($token === '') {
        throw new RuntimeException('GitHub tidak mengembalikan access token.');
    }
    return $token;
}

function fs_github_fetch_identity(string $accessToken, ?callable $transport = null): array
{
    $identity = fs_github_http_json('GET', 'https://api.github.com/user', [], [
        'Authorization: Bearer ' . $accessToken,
        'X-GitHub-Api-Version: 2022-11-28',
    ], $transport);
    $githubUserId = fs_github_normalize_user_id($identity['id'] ?? null);
    $login = trim((string) ($identity['login'] ?? ''));
    if ($login === '' || strlen($login) > 100) {
        throw new RuntimeException('GitHub API tidak memberikan username yang valid.');
    }
    return ['github_user_id' => $githubUserId, 'github_login' => $login];
}

function fs_github_link_identity_with_repository(
    string $userId,
    array $identity,
    callable $begin,
    callable $upsertAccount,
    callable $updateProfile,
    callable $commit,
    callable $rollback
): void
{
    if (!valid_uuid($userId)
        || trim((string) ($identity['github_login'] ?? '')) === '') {
        throw new InvalidArgumentException('Identitas GitHub tidak valid.');
    }
    $githubUserId = fs_github_normalize_user_id($identity['github_user_id'] ?? null);
    $begin();
    try {
        $updated = $upsertAccount($userId, $githubUserId, (string) $identity['github_login']);
        if (!$updated) {
            throw new RuntimeException('Akun FairShare sudah tertaut ke identitas GitHub lain; hubungi administrator untuk perubahan identitas.');
        }
        $updateProfile($userId, (string) $identity['github_login']);
        $commit();
    } catch (Throwable $e) {
        $rollback();
        if ($e instanceof PDOException && $e->getCode() === '23505') {
            throw new RuntimeException('Akun GitHub tersebut sudah tertaut ke akun FairShare lain.');
        }
        throw $e;
    }
}

function fs_github_link_identity(PDO $pdo, string $userId, array $identity): void
{
    fs_github_link_identity_with_repository(
        $userId,
        $identity,
        static fn() => $pdo->beginTransaction(),
        static function (string $uid, string $githubId, string $login) use ($pdo): bool {
            $ownerStmt = $pdo->prepare(<<<'SQL'
                SELECT user_id::text
                FROM public.github_user_accounts
                WHERE github_user_id = CAST(:github_user_id AS BIGINT)
                  AND disconnected_at IS NULL
                LIMIT 1
                FOR UPDATE
            SQL);
            $ownerStmt->execute(['github_user_id' => $githubId]);
            $activeOwner = $ownerStmt->fetchColumn();
            if (is_string($activeOwner) && strcasecmp($activeOwner, $uid) !== 0) {
                throw new RuntimeException('Akun GitHub tersebut sudah tertaut ke akun FairShare lain.');
            }

            $userStmt = $pdo->prepare(<<<'SQL'
                SELECT id::text, github_user_id::text AS github_user_id
                FROM public.github_user_accounts
                WHERE user_id = CAST(:user_id AS UUID)
                  AND disconnected_at IS NULL
                LIMIT 1
                FOR UPDATE
            SQL);
            $userStmt->execute(['user_id' => $uid]);
            $activeUserRow = $userStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($activeUserRow)) {
                if ((string) ($activeUserRow['github_user_id'] ?? '') !== $githubId) {
                    return false;
                }
                $updateStmt = $pdo->prepare(<<<'SQL'
                    UPDATE public.github_user_accounts
                    SET github_login = :github_login,
                        linked_at = CURRENT_TIMESTAMP,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = CAST(:id AS UUID)
                      AND disconnected_at IS NULL
                SQL);
                $updateStmt->execute(['github_login' => $login, 'id' => (string) $activeUserRow['id']]);
                return $updateStmt->rowCount() === 1;
            }

            $insertStmt = $pdo->prepare(<<<'SQL'
                INSERT INTO public.github_user_accounts (user_id, github_user_id, github_login, linked_at, disconnected_at)
                VALUES (CAST(:user_id AS UUID), CAST(:github_user_id AS BIGINT), :github_login, CURRENT_TIMESTAMP, NULL)
                ON CONFLICT (user_id) WHERE disconnected_at IS NULL DO UPDATE
                SET github_login = EXCLUDED.github_login,
                    linked_at = CURRENT_TIMESTAMP,
                    updated_at = CURRENT_TIMESTAMP
                WHERE public.github_user_accounts.github_user_id = EXCLUDED.github_user_id
            SQL);
            $insertStmt->execute(['user_id' => $uid, 'github_user_id' => $githubId, 'github_login' => $login]);
            return $insertStmt->rowCount() === 1;
        },
        static function (string $uid, string $login) use ($pdo): void {
            $existsStmt = $pdo->prepare('SELECT 1 FROM public.users WHERE id = CAST(:user_id AS UUID) LIMIT 1');
            $existsStmt->execute(['user_id' => $uid]);
            if ($existsStmt->fetchColumn() === false) {
                throw new RuntimeException('Profil FairShare tidak ditemukan untuk akun aktif.');
            }

            $conflictStmt = $pdo->prepare('SELECT 1 FROM public.users WHERE github_username = :login AND id <> CAST(:user_id AS UUID) LIMIT 1');
            $conflictStmt->execute(['login' => $login, 'user_id' => $uid]);
            if ($conflictStmt->fetchColumn() !== false) {
                // Legacy github_username collision on another user must not block verified numeric ID linking
                // and must never alter another FairShare user's profile.
                return;
            }

            $pdo->exec('SAVEPOINT fs_github_users_username');
            try {
                $stmt = $pdo->prepare('UPDATE public.users SET github_username = :login, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:user_id AS UUID)');
                $stmt->execute(['login' => $login, 'user_id' => $uid]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('Profil FairShare tidak ditemukan untuk akun aktif.');
                }
                $pdo->exec('RELEASE SAVEPOINT fs_github_users_username');
            } catch (PDOException $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT fs_github_users_username');
                $pdo->exec('RELEASE SAVEPOINT fs_github_users_username');
                if ($e->getCode() === '23505') {
                    return;
                }
                throw $e;
            }
        },
        static fn() => $pdo->commit(),
        static function () use ($pdo): void { if ($pdo->inTransaction()) $pdo->rollBack(); }
    );
}

function fs_github_disconnect_with_repository(
    string $userId,
    callable $begin,
    callable $deactivateAccount,
    callable $clearProfile,
    callable $commit,
    callable $rollback
): void
{
    if (!valid_uuid($userId)) {
        throw new InvalidArgumentException('Pengguna FairShare tidak valid.');
    }
    $begin();
    try {
        $deactivateAccount($userId);
        $clearProfile($userId);
        $commit();
    } catch (Throwable $e) {
        $rollback();
        throw $e;
    }
}

function fs_github_disconnect(PDO $pdo, string $userId): void
{
    fs_github_disconnect_with_repository(
        $userId,
        static fn() => $pdo->beginTransaction(),
        static function (string $uid) use ($pdo): void {
            $stmt = $pdo->prepare("UPDATE public.github_user_accounts SET disconnected_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE user_id = CAST(:user_id AS UUID) AND disconnected_at IS NULL");
            $stmt->execute(['user_id' => $uid]);
        },
        static function (string $uid) use ($pdo): void {
            $stmt = $pdo->prepare('UPDATE public.users SET github_username = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:user_id AS UUID)');
            $stmt->execute(['user_id' => $uid]);
        },
        static fn() => $pdo->commit(),
        static function () use ($pdo): void { if ($pdo->inTransaction()) $pdo->rollBack(); }
    );
}

function fs_github_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function fs_github_resolve_private_key(string $rawValue): string
{
    $trimmed = trim($rawValue);
    if ($trimmed === '') {
        return '';
    }
    if (str_contains($trimmed, '-----BEGIN')) {
        return str_replace(["\r\n", "\\n"], "\n", $trimmed);
    }
    // Support reading a PEM file from a safe, readable path (never directory traversal).
    if (!str_contains($trimmed, '..') && is_file($trimmed) && is_readable($trimmed)) {
        $contents = file_get_contents($trimmed);
        if (is_string($contents) && str_contains($contents, '-----BEGIN')) {
            return str_replace("\r\n", "\n", trim($contents));
        }
    }
    return '';
}

function fs_github_app_config(): array
{
    $appId = trim(app_env('GITHUB_APP_ID'));
    $privateKey = fs_github_resolve_private_key(app_env('GITHUB_APP_PRIVATE_KEY'));
    if ($appId === '' || !preg_match('/^[0-9]+$/', $appId) || $privateKey === '') {
        throw new RuntimeException('Konfigurasi GitHub App (App ID / Private Key) belum lengkap.');
    }
    return [
        'app_id' => $appId,
        'private_key' => $privateKey,
    ];
}

function fs_github_app_configured(): bool
{
    try {
        fs_github_config();
        fs_github_app_config();
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function fs_github_webhook_secret(): string
{
    $secret = trim(app_env('GITHUB_WEBHOOK_SECRET'));
    if ($secret === '') {
        throw new RuntimeException('GITHUB_WEBHOOK_SECRET belum dikonfigurasi.');
    }
    return $secret;
}

function fs_github_webhook_configured(): bool
{
    return trim(app_env('GITHUB_WEBHOOK_SECRET')) !== '';
}

function fs_github_app_jwt(string $appId, string $privateKeyPem, ?int $now = null): string
{
    $appId = trim($appId);
    if ($appId === '' || !preg_match('/^[0-9]+$/', $appId)) {
        throw new InvalidArgumentException('GitHub App ID tidak valid.');
    }
    $key = openssl_pkey_get_private($privateKeyPem);
    if ($key === false) {
        throw new RuntimeException('Private key GitHub App tidak valid.');
    }
    $issuedAt = ($now ?? time()) - 60;
    $expiresAt = ($now ?? time()) + 540;
    $header = fs_github_base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $payload = fs_github_base64url_encode(json_encode([
        'iat' => $issuedAt,
        'exp' => $expiresAt,
        'iss' => $appId,
    ], JSON_THROW_ON_ERROR));
    $signingInput = $header . '.' . $payload;
    $signature = '';
    if (!openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Gagal menandatangani JWT GitHub App.');
    }
    return $signingInput . '.' . fs_github_base64url_encode($signature);
}

/** @return array{token:string,expires_at:string} */
function fs_github_create_installation_token(int $installationId, array $appConfig, ?callable $transport = null, ?int $now = null): array
{
    if ($installationId <= 0) {
        throw new InvalidArgumentException('GitHub installation ID tidak valid.');
    }
    $jwt = fs_github_app_jwt((string) $appConfig['app_id'], (string) $appConfig['private_key'], $now);
    $url = 'https://api.github.com/app/installations/' . $installationId . '/access_tokens';
    $data = fs_github_http_json('POST', $url, [], [
        'Authorization: Bearer ' . $jwt,
        'X-GitHub-Api-Version: 2022-11-28',
    ], $transport);
    unset($jwt);
    $token = trim((string) ($data['token'] ?? ''));
    if ($token === '') {
        throw new RuntimeException('GitHub tidak mengembalikan installation access token.');
    }
    return [
        'token' => $token,
        'expires_at' => (string) ($data['expires_at'] ?? ''),
    ];
}

function fs_github_token_expired(?string $expiresAt, ?int $now = null): bool
{
    $expiresAt = trim((string) $expiresAt);
    if ($expiresAt === '') {
        return false;
    }
    $ts = strtotime($expiresAt);
    return $ts !== false && $ts <= (($now ?? time()) + 60);
}

function fs_github_verify_webhook_signature(string $rawBody, string $signatureHeader, string $secret): bool
{
    $secret = trim($secret);
    $signatureHeader = trim($signatureHeader);
    if ($secret === '' || $signatureHeader === '' || !str_starts_with($signatureHeader, 'sha256=')) {
        return false;
    }
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    return hash_equals($expected, $signatureHeader);
}

function fs_github_http_get_with_token(string $url, string $token, ?callable $transport = null): array
{
    return fs_github_http_json('GET', $url, [], [
        'Authorization: Bearer ' . $token,
        'X-GitHub-Api-Version: 2022-11-28',
    ], $transport);
}

function fs_github_http_get_with_headers(string $url, string $token, ?callable $transport = null): array
{
    return fs_github_http_json_with_headers('GET', $url, [], [
        'Authorization: Bearer ' . $token,
        'X-GitHub-Api-Version: 2022-11-28',
    ], $transport);
}

/**
 * Parse RFC 8288 Link header from GitHub API responses safely, ignoring malformed entries or untrusted hosts.
 *
 * @return array{next_url: ?string, next_page: ?int}
 */
function fs_github_parse_link_header(?string $linkHeader, int $currentPage = 1): array
{
    if (!is_string($linkHeader) || trim($linkHeader) === '') {
        return ['next_url' => null, 'next_page' => null];
    }
    foreach (explode(',', $linkHeader) as $segment) {
        if (!preg_match('/<([^>]+)>\s*;([^,]*)/', trim($segment), $match)) {
            continue;
        }
        $url = trim($match[1]);
        $params = $match[2];
        if (!preg_match('/\brel\s*=\s*"?([^";\s]+)"?/i', $params, $relMatch)) {
            continue;
        }
        $rels = preg_split('/\s+/', strtolower(trim($relMatch[1]))) ?: [];
        if (!in_array('next', $rels, true)) {
            continue;
        }
        $parsed = parse_url($url);
        if (!$parsed
            || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parsed['host'] ?? '')) !== 'api.github.com') {
            continue;
        }
        $nextPage = $currentPage + 1;
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $q);
            if (isset($q['page']) && ctype_digit((string) $q['page']) && (int) $q['page'] >= 1) {
                $nextPage = (int) $q['page'];
            }
        }
        return ['next_url' => $url, 'next_page' => $nextPage];
    }
    return ['next_url' => null, 'next_page' => null];
}

/**
 * Validate explicit UTC ISO 8601 date range for GitHub historical backfill.
 *
 * @return array{since_iso: string, until_iso: string, since_epoch: int, until_epoch: int}
 */
function fs_github_validate_date_range(
    string $sinceIso,
    ?string $untilIso = null,
    ?int $now = null,
    int $maxRangeDays = 365
): array {
    $now ??= time();
    $sinceTrim = trim($sinceIso);
    if ($sinceTrim === '') {
        throw new InvalidArgumentException('Tanggal awal (since) backfill wajib diisi dalam format UTC ISO 8601.');
    }
    try {
        $sinceDt = new DateTimeImmutable($sinceTrim, new DateTimeZone('UTC'));
    } catch (Throwable) {
        throw new InvalidArgumentException('Format tanggal awal (since) tidak valid.');
    }
    $sinceEpoch = $sinceDt->getTimestamp();

    $untilTrim = $untilIso !== null ? trim($untilIso) : '';
    if ($untilTrim === '') {
        $untilEpoch = $now;
    } else {
        try {
            $untilDt = new DateTimeImmutable($untilTrim, new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new InvalidArgumentException('Format tanggal akhir (until) tidak valid.');
        }
        $untilEpoch = $untilDt->getTimestamp();
    }

    if ($sinceEpoch >= $untilEpoch) {
        throw new InvalidArgumentException('Tanggal awal (since) harus lebih awal daripada tanggal akhir (until).');
    }
    if ($maxRangeDays > 0 && ($untilEpoch - $sinceEpoch) > ($maxRangeDays * 86400)) {
        throw new InvalidArgumentException('Rentang backfill maksimal adalah ' . $maxRangeDays . ' hari.');
    }

    return [
        'since_iso' => gmdate('Y-m-d\TH:i:s\Z', $sinceEpoch),
        'until_iso' => gmdate('Y-m-d\TH:i:s\Z', $untilEpoch),
        'since_epoch' => $sinceEpoch,
        'until_epoch' => $untilEpoch,
    ];
}

/**
 * Fetch a paginated GitHub REST API collection using per_page=100 and sequential page=1..N.
 * Fails explicitly on invalid structure, HTTP error, or if maxPages is reached with more pages remaining.
 */
function fs_github_fetch_paginated_collection(
    string $baseUrl,
    string $collectionKey,
    string $token,
    ?callable $transport = null,
    int $maxPages = 20
): array {
    if ($maxPages < 1) {
        throw new InvalidArgumentException('Batas maksimum halaman pagination tidak valid.');
    }
    $parsed = parse_url($baseUrl);
    if (!$parsed || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https' || strtolower((string) ($parsed['host'] ?? '')) !== 'api.github.com') {
        throw new InvalidArgumentException('Host pagination GitHub API tidak dipercaya.');
    }

    $items = [];
    $seenIds = [];
    $perPage = 100;

    for ($page = 1; $page <= $maxPages; $page++) {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        $url = $baseUrl . $separator . 'per_page=' . $perPage . '&page=' . $page;
        $data = fs_github_http_get_with_token($url, $token, $transport);

        if (!is_array($data) || !array_key_exists($collectionKey, $data) || !is_array($data[$collectionKey]) || !array_is_list($data[$collectionKey])) {
            throw new RuntimeException('Respons halaman GitHub API tidak valid.');
        }

        $pageItems = $data[$collectionKey];
        foreach ($pageItems as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                throw new RuntimeException('Item respons GitHub API tidak memiliki ID yang valid.');
            }
            $normalizedId = fs_github_normalize_user_id($item['id']);
            if (isset($seenIds[$normalizedId])) {
                continue;
            }
            $seenIds[$normalizedId] = true;
            $items[] = $item;
        }

        if (count($pageItems) < $perPage) {
            return $items;
        }

        if ($page === $maxPages) {
            throw new RuntimeException('Batas maksimum halaman pagination GitHub (' . $maxPages . ') tercapai; hasil tidak lengkap.');
        }
    }

    return $items;
}

function fs_github_fetch_installation_repositories(string $installationToken, ?callable $transport = null, int $maxPages = 20): array
{
    return fs_github_fetch_paginated_collection(
        'https://api.github.com/installation/repositories',
        'repositories',
        $installationToken,
        $transport,
        $maxPages
    );
}

function fs_github_fetch_commit_detail(string $owner, string $repo, string $sha, string $installationToken, ?callable $transport = null): array
{
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/commits/' . rawurlencode($sha);
    return fs_github_http_get_with_token($url, $installationToken, $transport);
}

function fs_github_fetch_repository_commits(
    string $owner,
    string $repo,
    string $sinceIso,
    string $installationToken,
    ?callable $transport = null,
    ?string $untilIso = null,
    int $page = 1,
    int $perPage = 100,
    bool $withPaginationMeta = false
): array {
    $safePage = max(1, $page);
    $safePerPage = min(100, max(1, $perPage));
    $query = [
        'since' => $sinceIso,
        'per_page' => $safePerPage,
        'page' => $safePage,
    ];
    if ($untilIso !== null && trim($untilIso) !== '') {
        $query['until'] = trim($untilIso);
    }
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
        . '/commits?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

    $resp = fs_github_http_get_with_headers($url, $installationToken, $transport);
    $data = $resp['data'];
    if (!array_is_list($data)) {
        throw new RuntimeException('Respons daftar commit GitHub API tidak valid.');
    }

    if (!$withPaginationMeta) {
        return $data;
    }

    $linkInfo = fs_github_parse_link_header($resp['headers']['link'] ?? null, $safePage);
    $lastSha = null;
    if ($data !== []) {
        $lastItem = $data[count($data) - 1];
        if (is_array($lastItem) && !empty($lastItem['sha'])) {
            $lastSha = (string) $lastItem['sha'];
        }
    }

    return [
        'commits' => $data,
        'page' => $safePage,
        'per_page' => $safePerPage,
        'has_more' => $linkInfo['next_url'] !== null,
        'next_page' => $linkInfo['next_page'],
        'last_commit_sha' => $lastSha,
    ];
}

function fs_github_upsert_installation(PDO $pdo, array $installationPayload, string $status = 'active', ?string $installedByUserId = null): string
{
    $githubInstallationId = (int) fs_github_normalize_user_id($installationPayload['id'] ?? null);
    $account = is_array($installationPayload['account'] ?? null) ? $installationPayload['account'] : [];
    $accountType = (string) ($account['type'] ?? 'User');
    if (!in_array($accountType, ['User', 'Organization'], true)) {
        throw new InvalidArgumentException('Tipe akun instalasi GitHub tidak valid.');
    }
    $accountGithubId = fs_github_normalize_user_id($account['id'] ?? null);
    $accountLogin = trim((string) ($account['login'] ?? ''));
    if ($accountLogin === '' || strlen($accountLogin) > 100) {
        throw new InvalidArgumentException('Login akun instalasi GitHub tidak valid.');
    }
    if (!in_array($status, ['active', 'suspended', 'uninstalled', 'access_lost'], true)) {
        throw new InvalidArgumentException('Status instalasi GitHub tidak valid.');
    }
    $permissionsPayload = is_array($installationPayload['permissions'] ?? null) ? $installationPayload['permissions'] : [];
    $repoSelection = strtolower(trim((string) ($installationPayload['repository_selection'] ?? '')));
    if (in_array($repoSelection, ['all', 'selected'], true)) {
        $existingMeta = is_array($permissionsPayload['_fairshare'] ?? null) ? $permissionsPayload['_fairshare'] : [];
        $existingMeta['repository_selection'] = $repoSelection;
        $existingMeta['verified_at'] = gmdate('c');
        $permissionsPayload['_fairshare'] = $existingMeta;
    }
    $permissionsJson = json_encode(
        $permissionsPayload !== [] ? $permissionsPayload : new stdClass(),
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
    $suspendedAt = $status === 'suspended' ? gmdate('c') : null;
    $uninstalledAt = $status === 'uninstalled' ? gmdate('c') : null;

    $stmt = $pdo->prepare(<<<'SQL'
        INSERT INTO public.github_app_installations (
            github_installation_id, account_type, account_github_id, account_login,
            installed_by_user_id, status, permissions, suspended_at, uninstalled_at
        ) VALUES (
            CAST(:github_installation_id AS BIGINT), :account_type, CAST(:account_github_id AS BIGINT), :account_login,
            CAST(:installed_by_user_id AS UUID), :status, CAST(:permissions AS JSONB),
            CAST(:suspended_at AS TIMESTAMPTZ), CAST(:uninstalled_at AS TIMESTAMPTZ)
        )
        ON CONFLICT (github_installation_id) DO UPDATE
        SET account_type = EXCLUDED.account_type,
            account_github_id = EXCLUDED.account_github_id,
            account_login = EXCLUDED.account_login,
            installed_by_user_id = COALESCE(EXCLUDED.installed_by_user_id, public.github_app_installations.installed_by_user_id),
            status = EXCLUDED.status,
            permissions = CASE
                WHEN jsonb_exists(EXCLUDED.permissions, '_fairshare') THEN EXCLUDED.permissions
                WHEN jsonb_exists(public.github_app_installations.permissions, '_fairshare')
                    THEN EXCLUDED.permissions || jsonb_build_object('_fairshare', public.github_app_installations.permissions->'_fairshare')
                ELSE EXCLUDED.permissions
            END,
            suspended_at = CASE WHEN EXCLUDED.status = 'suspended' THEN COALESCE(public.github_app_installations.suspended_at, CURRENT_TIMESTAMP) ELSE NULL END,
            uninstalled_at = CASE WHEN EXCLUDED.status = 'uninstalled' THEN COALESCE(public.github_app_installations.uninstalled_at, CURRENT_TIMESTAMP) ELSE NULL END,
            updated_at = CURRENT_TIMESTAMP
        RETURNING id::text
    SQL);
    $stmt->execute([
        'github_installation_id' => (string) $githubInstallationId,
        'account_type' => $accountType,
        'account_github_id' => $accountGithubId,
        'account_login' => $accountLogin,
        'installed_by_user_id' => $installedByUserId !== null && valid_uuid($installedByUserId) ? $installedByUserId : null,
        'status' => $status,
        'permissions' => $permissionsJson,
        'suspended_at' => $suspendedAt,
        'uninstalled_at' => $uninstalledAt,
    ]);
    return (string) $stmt->fetchColumn();
}

function fs_github_upsert_repository(PDO $pdo, string $taskId, string $installationUuid, array $repoPayload, string $status = 'active'): string
{
    if (!valid_uuid($taskId) || !valid_uuid($installationUuid)) {
        throw new InvalidArgumentException('Task atau installation UUID tidak valid.');
    }
    if (!in_array($status, ['active', 'access_lost', 'disabled'], true)) {
        throw new InvalidArgumentException('Status repository GitHub tidak valid.');
    }
    $githubRepoId = fs_github_normalize_user_id($repoPayload['id'] ?? null);
    $fullName = trim((string) ($repoPayload['full_name'] ?? ''));
    $parts = explode('/', $fullName);
    if (count($parts) !== 2) {
        throw new InvalidArgumentException('Nama repository GitHub tidak valid.');
    }
    [$ownerLogin, $repoName] = $parts;
    $owner = is_array($repoPayload['owner'] ?? null) ? $repoPayload['owner'] : [];
    $ownerGithubId = fs_github_normalize_user_id($owner['id'] ?? ($repoPayload['owner_github_id'] ?? null));
    $isPrivate = !empty($repoPayload['private']) ? 'true' : 'false';

    $stmt = $pdo->prepare(<<<'SQL'
        INSERT INTO public.github_repositories (
            task_id, task_type, installation_id, github_repository_id,
            owner_github_id, owner_login, repository_name, full_name, private, status, verified_at
        ) VALUES (
            CAST(:task_id AS UUID), 'github', CAST(:installation_id AS UUID), CAST(:github_repository_id AS BIGINT),
            CAST(:owner_github_id AS BIGINT), :owner_login, :repository_name, :full_name, CAST(:private AS BOOLEAN),
            :status, CURRENT_TIMESTAMP
        )
        ON CONFLICT (task_id) DO UPDATE
        SET installation_id = EXCLUDED.installation_id,
            github_repository_id = EXCLUDED.github_repository_id,
            owner_github_id = EXCLUDED.owner_github_id,
            owner_login = EXCLUDED.owner_login,
            repository_name = EXCLUDED.repository_name,
            full_name = EXCLUDED.full_name,
            private = EXCLUDED.private,
            status = EXCLUDED.status,
            verified_at = CURRENT_TIMESTAMP,
            updated_at = CURRENT_TIMESTAMP
        RETURNING id::text
    SQL);
    $stmt->execute([
        'task_id' => $taskId,
        'installation_id' => $installationUuid,
        'github_repository_id' => $githubRepoId,
        'owner_github_id' => $ownerGithubId,
        'owner_login' => $ownerLogin,
        'repository_name' => $repoName,
        'full_name' => $fullName,
        'private' => $isPrivate,
        'status' => $status,
    ]);
    $repositoryUuid = (string) $stmt->fetchColumn();

    $syncInit = $pdo->prepare(<<<'SQL'
        INSERT INTO public.github_sync_state (repository_id, sync_status)
        VALUES (CAST(:repository_id AS UUID), 'pending')
        ON CONFLICT (repository_id) DO NOTHING
    SQL);
    $syncInit->execute(['repository_id' => $repositoryUuid]);
    return $repositoryUuid;
}

function fs_github_mark_installation_repositories_access_lost(PDO $pdo, string $installationUuid, ?array $githubRepoIds = null): int
{
    if (!valid_uuid($installationUuid)) {
        return 0;
    }
    if ($githubRepoIds === null) {
        $stmt = $pdo->prepare("UPDATE public.github_repositories SET status = 'access_lost', updated_at = CURRENT_TIMESTAMP WHERE installation_id = CAST(:installation_id AS UUID)");
        $stmt->execute(['installation_id' => $installationUuid]);
        return $stmt->rowCount();
    }
    $count = 0;
    $stmt = $pdo->prepare("UPDATE public.github_repositories SET status = 'access_lost', updated_at = CURRENT_TIMESTAMP WHERE installation_id = CAST(:installation_id AS UUID) AND github_repository_id = CAST(:repo_id AS BIGINT)");
    foreach ($githubRepoIds as $rawId) {
        $repoId = fs_github_normalize_user_id($rawId);
        $stmt->execute(['installation_id' => $installationUuid, 'repo_id' => $repoId]);
        $count += $stmt->rowCount();
    }
    return $count;
}

function fs_github_resolve_verified_user_id(PDO $pdo, string $githubNumericUserId): ?string
{
    $normalized = fs_github_normalize_user_id($githubNumericUserId);
    $stmt = $pdo->prepare("SELECT user_id::text FROM public.github_user_accounts WHERE github_user_id = CAST(:gid AS BIGINT) AND disconnected_at IS NULL LIMIT 1");
    $stmt->execute(['gid' => $normalized]);
    $userId = $stmt->fetchColumn();
    return is_string($userId) && valid_uuid($userId) ? $userId : null;
}

/**
 * Extract normalized commit message from either GitHub REST API (`commit.message`)
 * or webhook/normalized payload (`message`).
 */
function fs_github_extract_commit_message(array $commit): string
{
    $nested = is_array($commit['commit'] ?? null) ? (string) ($commit['commit']['message'] ?? '') : '';
    $direct = (string) ($commit['message'] ?? '');
    $raw = trim($nested !== '' ? $nested : $direct);
    return $raw !== '' ? mb_substr($raw, 0, 1000) : '';
}

/**
 * Extract the first non-empty line of a commit message for compact UI display.
 */
function fs_github_extract_commit_title(string $message): string
{
    $trimmed = trim($message);
    if ($trimmed === '') {
        return '';
    }
    $firstLine = strtok($trimmed, "\r\n");
    $title = $firstLine !== false ? trim((string) $firstLine) : '';
    return $title !== '' ? mb_substr($title, 0, 200) : '';
}

/**
 * Validate and ingest normalized commit items into telemetry_logs without double-counting.
 * Each commit item: ['sha' => string, 'timestamp' => string, 'author_github_id' => ?string, 'message' => ?string]
 * @return array{inserted:int,valid:int,unattributed:int,skipped_duplicates:int}
 */
function fs_github_ingest_commits(
    array $commits,
    array $taskContext,
    callable $authorResolver,
    callable $validator,
    callable $inserter,
    string $repositoryFullName,
    ?string $deliveryId = null,
    ?callable $detailFetcher = null,
    int $maxDetailFetches = 30
): array {
    $inserted = 0;
    $valid = 0;
    $unattributed = 0;
    $skippedDuplicates = 0;

    $prepared = [];
    $v2Inputs = [];
    $detailCache = [];
    $detailFetchCount = 0;

    foreach ($commits as $commit) {
        if (!is_array($commit)) {
            continue;
        }
        $sha = strtolower(trim((string) ($commit['sha'] ?? '')));
        if ($sha === '' || !preg_match('/^[0-9a-f]{7,64}$/', $sha)) {
            continue;
        }
        $rawTimestamp = trim((string) ($commit['timestamp'] ?? ''));
        if ($rawTimestamp === '') {
            continue;
        }
        $timestamp = fs_normalize_timestamp_to_utc($rawTimestamp);
        if ($timestamp === null) {
            continue;
        }
        $authorGithubId = $commit['author_github_id'] ?? null;
        $userId = null;
        $actorAttributed = false;
        if ($authorGithubId !== null && $authorGithubId !== '') {
            $normalizedAuthorId = fs_github_normalize_user_id($authorGithubId);
            $userId = $authorResolver($normalizedAuthorId);
            $actorAttributed = ($userId !== null && $userId !== '');
        } else {
            $normalizedAuthorId = null;
        }

        $externalId = 'github:commit:' . $sha;
        $event = [
            'source' => 'github',
            'external_id' => $externalId,
            'task_id' => (string) ($taskContext['task_id'] ?? ''),
            'group_id' => (string) ($taskContext['group_id'] ?? ''),
            'user_id' => $userId,
            'action_type' => 'edit',
            'activity_timestamp' => $timestamp,
            'raw_delta' => 1.0,
            'actor_attributed' => $actorAttributed,
            'is_current_user' => $actorAttributed,
            'attribution_method' => $actorAttributed ? 'github_app_numeric_id' : 'unverified_github_author',
        ];
        $validation = $validator($event, $taskContext);

        // Shadow Mode V2 detail enrichment (aman terhadap rate limit & tanpa mengubah V1)
        $commitDetail = is_array($commit['detail'] ?? null) ? $commit['detail'] : null;
        if ($commitDetail === null && !empty($validation['is_valid']) && $detailFetcher !== null) {
            if (array_key_exists($sha, $detailCache)) {
                $commitDetail = $detailCache[$sha];
            } elseif ($detailFetchCount < $maxDetailFetches) {
                $detailFetchCount++;
                try {
                    $fetched = $detailFetcher($sha);
                    $commitDetail = is_array($fetched) ? $fetched : null;
                } catch (Throwable) {
                    $commitDetail = null;
                }
                $detailCache[$sha] = $commitDetail;
            }
        }

        $rawCommitMsg = fs_github_extract_commit_message($commit);
        $commitTitle = fs_github_extract_commit_title($rawCommitMsg);

        $metadata = [
            'validation_status' => $validation['validation_status'],
            'validation_reason' => $validation['validation_reason'],
            'reason_description' => $validation['reason_description'],
            'validation_version' => $validation['validation_version'],
            'validated_at' => $validation['validated_at'],
            'actor_attributed' => $validation['actor_attributed'],
            'attribution_method' => $validation['attribution_method'],
            'commit_sha' => $sha,
            'commit_short_sha' => substr($sha, 0, 7),
            'repository' => $repositoryFullName,
        ];
        if ($rawCommitMsg !== '') {
            $metadata['commit_message'] = $rawCommitMsg;
        }
        if ($commitTitle !== '') {
            $metadata['commit_title'] = $commitTitle;
        }
        if ($normalizedAuthorId !== null) {
            $metadata['github_user_id'] = $normalizedAuthorId;
        }
        if ($deliveryId !== null && $deliveryId !== '') {
            $metadata['github_delivery_id'] = $deliveryId;
        }

        $prepared[] = [
            'external_id' => $externalId,
            'timestamp' => $timestamp,
            'actor_attributed' => $actorAttributed,
            'user_id' => $userId,
            'validation' => $validation,
            'metadata' => $metadata,
        ];
        $v2Inputs[] = [
            'source' => 'github',
            'external_id' => $externalId,
            'task_id' => (string) ($taskContext['task_id'] ?? ''),
            'user_id' => $userId,
            'repository' => $repositoryFullName,
            'activity_timestamp' => $timestamp,
            'commit_message' => (string) ($commit['message'] ?? ''),
            'commit_detail' => $commitDetail,
            'v1_validation' => $validation,
        ];
    }

    $v2Map = $v2Inputs !== [] ? fs_v2_evaluate_batch($v2Inputs) : [];

    foreach ($prepared as $item) {
        $extId = $item['external_id'];
        $metadata = $item['metadata'];
        if (isset($v2Map[$extId])) {
            $metadata['_fairshare_validation_v2'] = $v2Map[$extId];
        }
        $validation = $item['validation'];

        $rowCount = (int) $inserter([
            'task_id' => (string) ($taskContext['task_id'] ?? ''),
            'group_id' => (string) ($taskContext['group_id'] ?? ''),
            'user_id' => $item['actor_attributed'] ? $item['user_id'] : null,
            'external_id' => $extId,
            'activity_timestamp' => $item['timestamp'],
            'raw_delta' => (float) $validation['raw_delta'],
            'filtered_delta' => (float) $validation['filtered_delta'],
            'metadata' => $metadata,
        ]);

        if ($rowCount > 0) {
            $inserted += $rowCount;
            if ($validation['is_valid']) {
                $valid++;
            } else {
                $unattributed++;
            }
        } else {
            $skippedDuplicates++;
        }
    }

    return [
        'inserted' => $inserted,
        'valid' => $valid,
        'unattributed' => $unattributed,
        'skipped_duplicates' => $skippedDuplicates,
    ];
}

function fs_github_insert_telemetry_row(PDO $pdo, array $row): int
{
    $stmt = $pdo->prepare(<<<'SQL'
        INSERT INTO public.telemetry_logs (
            task_id, group_id, user_id, source, external_id,
            activity_timestamp, raw_delta, filtered_delta, metadata, created_at
        ) VALUES (
            CAST(:task_id AS UUID), CAST(:group_id AS UUID), CAST(:user_id AS UUID),
            'github', :external_id, :activity_timestamp,
            :raw_delta, :filtered_delta, CAST(:metadata AS JSONB), CURRENT_TIMESTAMP
        )
        ON CONFLICT (task_id, source, external_id)
        WHERE task_id IS NOT NULL AND external_id IS NOT NULL
        DO NOTHING
    SQL);
    $normalizedTimestamp = fs_normalize_timestamp_to_utc((string) ($row['activity_timestamp'] ?? ''));
    if ($normalizedTimestamp === null) {
        throw new InvalidArgumentException('Timestamp aktivitas GitHub tidak valid.');
    }
    $stmt->execute([
        'task_id' => $row['task_id'],
        'group_id' => $row['group_id'],
        'user_id' => $row['user_id'],
        'external_id' => $row['external_id'],
        'activity_timestamp' => $normalizedTimestamp,
        'raw_delta' => $row['raw_delta'],
        'filtered_delta' => $row['filtered_delta'],
        'metadata' => json_encode($row['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    ]);
    return $stmt->rowCount();
}

/**
 * Re-attribute existing unattributed GitHub telemetry_logs rows for a task
 * once the author has linked an active GitHub account in FairShare.
 * Preserves raw_delta and _fairshare_validation_v2 metadata.
 */
function fs_github_reattribute_unattributed_events(
    PDO $pdo,
    string $taskId,
    array $taskContext,
    ?callable $authorResolver = null,
    ?callable $validator = null
): int {
    if (!valid_uuid($taskId)) {
        return 0;
    }

    require_once FS_ROOT . '/includes/telemetry_validator.php';

    $resolveAuthor = $authorResolver ?? static fn(string $gid): ?string => fs_github_resolve_verified_user_id($pdo, $gid);
    $validateEvent = $validator ?? static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx, $pdo);

    $stmt = $pdo->prepare(<<<'SQL'
        SELECT id::text AS id, external_id, activity_timestamp::text AS activity_timestamp, raw_delta, metadata::text AS metadata_json
        FROM public.telemetry_logs
        WHERE task_id = CAST(:task_id AS UUID)
          AND source = 'github'
          AND user_id IS NULL
        ORDER BY activity_timestamp ASC
    SQL);
    $stmt->execute(['task_id' => $taskId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return 0;
    }

    $updStmt = $pdo->prepare(<<<'SQL'
        UPDATE public.telemetry_logs
        SET user_id = CAST(:user_id AS UUID),
            filtered_delta = :filtered_delta,
            metadata = CAST(:metadata AS JSONB)
        WHERE id = CAST(:id AS UUID)
          AND user_id IS NULL
    SQL);

    $reattributed = 0;
    $resolvedCache = [];

    foreach ($rows as $row) {
        $meta = json_decode((string) ($row['metadata_json'] ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }

        $rawAuthorId = $meta['github_user_id'] ?? ($meta['author']['id'] ?? null);
        if ($rawAuthorId === null || trim((string) $rawAuthorId) === '') {
            continue;
        }
        $normalizedAuthorId = fs_github_normalize_user_id($rawAuthorId);
        if ($normalizedAuthorId === '') {
            continue;
        }

        if (!array_key_exists($normalizedAuthorId, $resolvedCache)) {
            $resolvedCache[$normalizedAuthorId] = $resolveAuthor($normalizedAuthorId);
        }
        $userId = $resolvedCache[$normalizedAuthorId];
        if (!is_string($userId) || !valid_uuid($userId)) {
            continue;
        }

        $activityTimestamp = fs_normalize_timestamp_to_utc((string) ($row['activity_timestamp'] ?? ''));
        if ($activityTimestamp === null) {
            continue;
        }

        $event = [
            'source' => 'github',
            'external_id' => (string) ($row['external_id'] ?? ''),
            'task_id' => (string) ($taskContext['task_id'] ?? $taskId),
            'group_id' => (string) ($taskContext['group_id'] ?? ''),
            'user_id' => $userId,
            'action_type' => 'edit',
            'activity_timestamp' => $activityTimestamp,
            'raw_delta' => (float) ($row['raw_delta'] ?? 1.0),
            'actor_attributed' => true,
            'is_current_user' => true,
            'attribution_method' => 'github_app_numeric_id_reattributed',
        ];
        $validation = $validateEvent($event, $taskContext);

        $meta['validation_status'] = $validation['validation_status'];
        $meta['validation_reason'] = $validation['validation_reason'];
        $meta['reason_description'] = $validation['reason_description'];
        $meta['validation_version'] = $validation['validation_version'];
        $meta['validated_at'] = $validation['validated_at'];
        $meta['actor_attributed'] = $validation['actor_attributed'];
        $meta['attribution_method'] = $validation['attribution_method'];
        $meta['github_user_id'] = $normalizedAuthorId;
        $meta['reattributed_at'] = gmdate('Y-m-d\TH:i:s\Z');

        $updStmt->execute([
            'user_id' => $userId,
            'filtered_delta' => (float) $validation['filtered_delta'],
            'metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'id' => (string) $row['id'],
        ]);
        if ($updStmt->rowCount() > 0) {
            $reattributed++;
        }
    }

    return $reattributed;
}

/**
 * Enrich existing GitHub telemetry_logs rows that are missing `commit_title`
 * by merging only `commit_title`, `commit_message`, and `commit_short_sha` into JSONB metadata.
 * Preserves user_id, raw_delta, filtered_delta, and _fairshare_validation_v2.
 */
function fs_github_enrich_existing_commit_titles(PDO $pdo, string $taskId, array $normalizedCommits): int
{
    if (!valid_uuid($taskId) || $normalizedCommits === []) {
        return 0;
    }

    $updStmt = $pdo->prepare(<<<'SQL'
        UPDATE public.telemetry_logs
        SET metadata = COALESCE(metadata, '{}'::jsonb) || CAST(:patch AS JSONB)
        WHERE task_id = CAST(:task_id AS UUID)
          AND source = 'github'
          AND external_id = :external_id
          AND COALESCE(NULLIF(TRIM(metadata->>'commit_title'), ''), '') = ''
    SQL);

    $updated = 0;
    $seen = [];
    foreach ($normalizedCommits as $commit) {
        if (!is_array($commit)) {
            continue;
        }
        $sha = strtolower(trim((string) ($commit['sha'] ?? '')));
        if ($sha === '' || !preg_match('/^[0-9a-f]{7,64}$/', $sha)) {
            continue;
        }
        $extId = 'github:commit:' . $sha;
        if (isset($seen[$extId])) {
            continue;
        }
        $seen[$extId] = true;

        $msg = fs_github_extract_commit_message($commit);
        $title = fs_github_extract_commit_title($msg);
        if ($title === '') {
            continue;
        }

        $patch = [
            'commit_title' => $title,
            'commit_message' => $msg,
            'commit_short_sha' => substr($sha, 0, 7),
        ];
        $updStmt->execute([
            'patch' => json_encode($patch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'task_id' => $taskId,
            'external_id' => $extId,
        ]);
        $updated += $updStmt->rowCount();
    }

    return $updated;
}

function fs_github_link_task_repository(PDO $pdo, string $taskId, ?callable $transport = null): array
{
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $taskStmt = $pdo->prepare("SELECT id::text AS id, task_type, external_resource_id FROM public.tasks WHERE id = CAST(:task_id AS UUID) LIMIT 1");
    $taskStmt->execute(['task_id' => $taskId]);
    $task = $taskStmt->fetch(PDO::FETCH_ASSOC);
    if (!$task || ($task['task_type'] ?? '') !== 'github' || empty($task['external_resource_id'])) {
        throw new RuntimeException('Tugas GitHub belum memiliki URL repository yang valid.');
    }
    $fullName = (string) $task['external_resource_id'];
    $appConfig = fs_github_app_config();

    $instStmt = $pdo->query("SELECT id::text AS id, github_installation_id FROM public.github_app_installations WHERE status = 'active' ORDER BY updated_at DESC");
    $installations = $instStmt ? $instStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    // Fallback: query GitHub App installations API if DB has none yet.
    if ($installations === []) {
        $jwt = fs_github_app_jwt((string) $appConfig['app_id'], (string) $appConfig['private_key']);
        $apiInstalls = fs_github_http_get_with_token('https://api.github.com/app/installations?per_page=100', $jwt, $transport);
        unset($jwt);
        if (array_is_list($apiInstalls)) {
            foreach ($apiInstalls as $apiInst) {
                if (!is_array($apiInst) || empty($apiInst['id'])) {
                    continue;
                }
                $status = !empty($apiInst['suspended_at']) ? 'suspended' : 'active';
                $uuid = fs_github_upsert_installation($pdo, $apiInst, $status);
                if ($status === 'active') {
                    $installations[] = ['id' => $uuid, 'github_installation_id' => (int) $apiInst['id']];
                }
            }
        }
    }

    foreach ($installations as $inst) {
        $tokenInfo = fs_github_create_installation_token((int) $inst['github_installation_id'], $appConfig, $transport);
        $token = $tokenInfo['token'];
        try {
            $repos = fs_github_fetch_installation_repositories($token, $transport);
        } finally {
            unset($token);
        }
        foreach ($repos as $repo) {
            if (!is_array($repo)) {
                continue;
            }
            if (strcasecmp((string) ($repo['full_name'] ?? ''), $fullName) === 0) {
                $repoUuid = fs_github_upsert_repository($pdo, $taskId, (string) $inst['id'], $repo, 'active');
                $updTask = $pdo->prepare("UPDATE public.tasks SET sync_status = 'connected', sync_error = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
                $updTask->execute(['task_id' => $taskId]);
                return ['repository_id' => $repoUuid, 'installation_id' => (string) $inst['id'], 'full_name' => (string) $repo['full_name']];
            }
        }
    }

    throw new RuntimeException('Repository ' . $fullName . ' belum diizinkan pada instalasi GitHub App aktif.');
}

function fs_github_acquire_sync_lock(PDO $pdo, string $repositoryUuid, string $lockToken, int $ttlSeconds = 300): bool
{
    $stmt = $pdo->prepare(<<<'SQL'
        UPDATE public.github_sync_state
        SET sync_lock_token = CAST(:lock_token AS UUID),
            sync_locked_until = CURRENT_TIMESTAMP + (CAST(:ttl AS INTEGER) * INTERVAL '1 second'),
            sync_started_at = CURRENT_TIMESTAMP,
            sync_status = 'running',
            error_code = NULL,
            updated_at = CURRENT_TIMESTAMP
        WHERE repository_id = CAST(:repository_id AS UUID)
          AND (sync_lock_token IS NULL OR sync_locked_until < CURRENT_TIMESTAMP)
    SQL);
    $stmt->execute([
        'lock_token' => $lockToken,
        'ttl' => max(30, $ttlSeconds),
        'repository_id' => $repositoryUuid,
    ]);
    return $stmt->rowCount() === 1;
}

function fs_github_release_sync_lock(
    PDO $pdo,
    string $repositoryUuid,
    string $lockToken,
    string $status,
    ?string $headSha = null,
    ?string $errorCode = null,
    bool $updateLastSuccess = true,
    ?string $retryAfterIso = null
): void {
    $stmt = $pdo->prepare(<<<'SQL'
        UPDATE public.github_sync_state
        SET sync_lock_token = NULL,
            sync_locked_until = NULL,
            sync_status = :status,
            last_seen_head_sha = COALESCE(:head_sha, last_seen_head_sha),
            last_successful_sync_at = CASE WHEN CAST(:update_last_success AS INTEGER) = 1 THEN CURRENT_TIMESTAMP ELSE last_successful_sync_at END,
            retry_after = CAST(:retry_after AS TIMESTAMPTZ),
            error_code = :error_code,
            updated_at = CURRENT_TIMESTAMP
        WHERE repository_id = CAST(:repository_id AS UUID)
          AND sync_lock_token = CAST(:lock_token AS UUID)
    SQL);
    $stmt->execute([
        'status' => $status,
        'head_sha' => $headSha,
        'update_last_success' => ($updateLastSuccess && $status === 'synced') ? 1 : 0,
        'retry_after' => $retryAfterIso,
        'error_code' => $errorCode !== null ? mb_substr($errorCode, 0, 80) : null,
        'repository_id' => $repositoryUuid,
        'lock_token' => $lockToken,
    ]);
}

function fs_github_sync_task(string $taskId, ?PDO $pdo = null, ?callable $transport = null): array
{
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $pdo = $pdo ?? require_db();
    require_once FS_ROOT . '/includes/telemetry_validator.php';

    $repoStmt = $pdo->prepare(<<<'SQL'
        SELECT
            gr.id::text AS repository_uuid,
            gr.owner_login,
            gr.repository_name,
            gr.full_name,
            gr.status AS repo_status,
            gr.sync_from::text AS sync_from,
            gai.github_installation_id,
            gai.status AS installation_status,
            gss.last_successful_sync_at::text AS last_successful_sync_at,
            gss.overlap_window_seconds
        FROM public.github_repositories gr
        JOIN public.github_app_installations gai ON gai.id = gr.installation_id
        LEFT JOIN public.github_sync_state gss ON gss.repository_id = gr.id
        WHERE gr.task_id = CAST(:task_id AS UUID)
        LIMIT 1
    SQL);
    $repoStmt->execute(['task_id' => $taskId]);
    $repoRow = $repoStmt->fetch(PDO::FETCH_ASSOC);
    if (!$repoRow) {
        $linked = fs_github_link_task_repository($pdo, $taskId, $transport);
        $repoStmt->execute(['task_id' => $taskId]);
        $repoRow = $repoStmt->fetch(PDO::FETCH_ASSOC);
        if (!$repoRow) {
            throw new RuntimeException('Repository GitHub gagal dihubungkan (' . ($linked['full_name'] ?? '') . ').');
        }
    }
    if (($repoRow['installation_status'] ?? '') !== 'active' || ($repoRow['repo_status'] ?? '') !== 'active') {
        throw new RuntimeException('Instalasi atau akses repository GitHub App sedang tidak aktif.');
    }

    $taskContext = fs_fetch_task_validation_context($taskId, $pdo);
    if (!$taskContext || ($taskContext['task_type'] ?? '') !== 'github') {
        throw new RuntimeException('Konteks tugas GitHub tidak valid.');
    }

    $lockToken = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
    $repositoryUuid = (string) $repoRow['repository_uuid'];
    if (!fs_github_acquire_sync_lock($pdo, $repositoryUuid, $lockToken)) {
        throw new RuntimeException('Sinkronisasi repository GitHub sedang berjalan. Tunggu beberapa saat.');
    }

    $finalStatus = 'error';
    $headSha = null;
    $errorCode = 'SYNC_FAILED';
    $result = ['inserted' => 0, 'valid' => 0, 'unattributed' => 0, 'skipped_duplicates' => 0, 'status' => 'error'];

    try {
        $appConfig = fs_github_app_config();
        $tokenInfo = fs_github_create_installation_token((int) $repoRow['github_installation_id'], $appConfig, $transport);
        $token = $tokenInfo['token'];
        $overlap = max(0, (int) ($repoRow['overlap_window_seconds'] ?? 86400));
        $baseRef = !empty($repoRow['last_successful_sync_at'])
            ? (string) $repoRow['last_successful_sync_at']
            : (string) $repoRow['sync_from'];
        $baseUtc = fs_normalize_timestamp_to_utc($baseRef);
        $baseEpoch = $baseUtc !== null
            ? (new DateTimeImmutable($baseUtc, new DateTimeZone('UTC')))->getTimestamp()
            : 0;
        $baseTs = max(0, $baseEpoch - $overlap);
        $sinceIso = gmdate('Y-m-d\TH:i:s\Z', $baseTs);

        try {
            $rawCommits = fs_github_fetch_repository_commits(
                (string) $repoRow['owner_login'],
                (string) $repoRow['repository_name'],
                $sinceIso,
                $token,
                $transport
            );

            $normalizedCommits = [];
            foreach ($rawCommits as $item) {
                if (!is_array($item) || empty($item['sha'])) {
                    continue;
                }
                if ($headSha === null) {
                    $headSha = (string) $item['sha'];
                }
                $commitData = is_array($item['commit'] ?? null) ? $item['commit'] : [];
                $authorMeta = is_array($commitData['author'] ?? null) ? $commitData['author'] : [];
                $committerMeta = is_array($commitData['committer'] ?? null) ? $commitData['committer'] : [];
                $authorObj = is_array($item['author'] ?? null) ? $item['author'] : [];
                $normalizedCommits[] = [
                    'sha' => (string) $item['sha'],
                    'timestamp' => (string) ($authorMeta['date'] ?? ($committerMeta['date'] ?? '')),
                    'author_github_id' => $authorObj['id'] ?? null,
                    'message' => fs_github_extract_commit_message($item),
                ];
            }

            $detailFetcher = static fn(string $sha): ?array => fs_github_fetch_commit_detail(
                (string) $repoRow['owner_login'],
                (string) $repoRow['repository_name'],
                $sha,
                $token,
                $transport
            );

            $result = fs_github_ingest_commits(
                $normalizedCommits,
                $taskContext,
                static fn(string $gid): ?string => fs_github_resolve_verified_user_id($pdo, $gid),
                static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx, $pdo),
                static fn(array $row): int => fs_github_insert_telemetry_row($pdo, $row),
                (string) $repoRow['full_name'],
                null,
                $detailFetcher
            );
            $result['reattributed'] = fs_github_reattribute_unattributed_events($pdo, $taskId, $taskContext);
            $result['enriched_titles'] = fs_github_enrich_existing_commit_titles($pdo, $taskId, $normalizedCommits);
        } finally {
            unset($token);
        }
        $finalStatus = 'synced';
        $errorCode = null;
        $result['status'] = 'synced';

        $updTask = $pdo->prepare("UPDATE public.tasks SET sync_status = 'synced', last_synced_at = CURRENT_TIMESTAMP, sync_error = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
        $updTask->execute(['task_id' => $taskId]);
        return $result;
    } catch (Throwable $e) {
        $errorCode = 'GITHUB_SYNC_ERROR';
        $safeMsg = mb_substr(trim($e->getMessage()), 0, 220);
        $updTask = $pdo->prepare("UPDATE public.tasks SET sync_status = 'error', sync_error = :err, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:task_id AS UUID)");
        $updTask->execute(['err' => $safeMsg, 'task_id' => $taskId]);
        throw $e;
    } finally {
        fs_github_release_sync_lock($pdo, $repositoryUuid, $lockToken, $finalStatus, $headSha, $errorCode);
    }
}

/**
 * Process one backfill batch of normalized GitHub commits:
 * - New commits: normal V1 + Shadow V2 ingestion with detail fetch.
 * - Existing commits with complete V2 metadata: skip detail fetch and skip insert.
 * - Existing commits with missing or pending V2 metadata: controlled V2-only metadata enrichment
 *   while preserving all WEI V1 columns and validation fields.
 *
 * @param array<int, array<string, mixed>> $normalizedCommits
 * @param array<string, array<string, mixed>> $existingRowsByExtId Map [external_id => ['id' => string, 'raw_delta' => float, 'filtered_delta' => float, 'metadata' => array]]
 * @return array{inserted:int,valid:int,unattributed:int,skipped_duplicates:int,enriched_v2:int,detail_fetches:int}
 */
function fs_github_backfill_process_page(
    array $normalizedCommits,
    array $taskContext,
    array $existingRowsByExtId,
    callable $authorResolver,
    callable $validator,
    callable $inserter,
    callable $metadataUpdater,
    string $repositoryFullName,
    ?callable $detailFetcher = null,
    int $maxDetailFetches = 25
): array {
    $newCommits = [];
    $pendingEnrichRows = [];
    $skippedDuplicates = 0;

    foreach ($normalizedCommits as $commit) {
        if (!is_array($commit)) {
            continue;
        }
        $sha = strtolower(trim((string) ($commit['sha'] ?? '')));
        if ($sha === '' || !preg_match('/^[0-9a-f]{7,64}$/', $sha)) {
            continue;
        }
        $extId = 'github:commit:' . $sha;
        if (!isset($existingRowsByExtId[$extId])) {
            $newCommits[] = $commit;
            continue;
        }

        $existing = $existingRowsByExtId[$extId];
        $meta = is_array($existing['metadata'] ?? null) ? $existing['metadata'] : [];
        $v2 = is_array($meta['_fairshare_validation_v2'] ?? null) ? $meta['_fairshare_validation_v2'] : null;
        $v2Status = $v2 !== null ? strtolower(trim((string) ($v2['shadow_status'] ?? 'pending'))) : 'missing';

        if ($v2 !== null && $v2Status !== 'pending') {
            $skippedDuplicates++;
            continue;
        }

        $pendingEnrichRows[] = [
            'commit' => $commit,
            'sha' => $sha,
            'external_id' => $extId,
            'existing' => $existing,
            'metadata' => $meta,
        ];
    }

    $detailFetches = 0;
    $countedDetailFetcher = $detailFetcher === null
        ? null
        : static function (string $sha) use ($detailFetcher, &$detailFetches, $maxDetailFetches): ?array {
            if ($detailFetches >= $maxDetailFetches) {
                return null;
            }
            $detailFetches++;
            return $detailFetcher($sha);
        };

    $ingestStats = $newCommits !== []
        ? fs_github_ingest_commits(
            $newCommits,
            $taskContext,
            $authorResolver,
            $validator,
            $inserter,
            $repositoryFullName,
            null,
            $countedDetailFetcher,
            $maxDetailFetches
        )
        : ['inserted' => 0, 'valid' => 0, 'unattributed' => 0, 'skipped_duplicates' => 0];

    $enrichedV2 = 0;
    if ($pendingEnrichRows !== []) {
        $v2Inputs = [];
        $enrichMetaByExt = [];
        foreach ($pendingEnrichRows as $item) {
            $sha = $item['sha'];
            $extId = $item['external_id'];
            $meta = $item['metadata'];
            $existing = $item['existing'];
            $commit = $item['commit'];

            $v1Status = strtolower(trim((string) ($meta['validation_status'] ?? 'rejected')));
            $v1Filt = (float) ($existing['filtered_delta'] ?? 0.0);
            $v1Valid = in_array($v1Status, ['valid', 'verified', 'terverifikasi'], true) && $v1Filt > 0;

            $commitDetail = is_array($commit['detail'] ?? null) ? $commit['detail'] : null;
            if ($commitDetail === null && $v1Valid && $countedDetailFetcher !== null) {
                try {
                    $fetched = $countedDetailFetcher($sha);
                    $commitDetail = is_array($fetched) ? $fetched : null;
                } catch (Throwable) {
                    $commitDetail = null;
                }
            }

            $v2Inputs[] = [
                'source' => 'github',
                'external_id' => $extId,
                'task_id' => (string) ($taskContext['task_id'] ?? ''),
                'user_id' => $existing['user_id'] ?? null,
                'repository' => $repositoryFullName,
                'activity_timestamp' => (string) ($existing['activity_timestamp'] ?? ($commit['timestamp'] ?? '')),
                'commit_message' => (string) ($commit['message'] ?? ''),
                'commit_detail' => $commitDetail,
                'v1_validation' => [
                    'is_valid' => $v1Valid,
                    'validation_status' => $v1Status,
                    'validation_reason' => $meta['validation_reason'] ?? null,
                ],
            ];
            $enrichMetaByExt[$extId] = [
                'row_id' => (string) ($existing['id'] ?? ''),
                'metadata' => $meta,
            ];
        }

        $v2Map = $v2Inputs !== [] ? fs_v2_evaluate_batch($v2Inputs) : [];
        foreach ($enrichMetaByExt as $extId => $target) {
            if (!isset($v2Map[$extId]) || $target['row_id'] === '') {
                continue;
            }
            $updatedMeta = $target['metadata'];
            $updatedMeta['_fairshare_validation_v2'] = $v2Map[$extId];
            $metadataUpdater($target['row_id'], $updatedMeta);
            $enrichedV2++;
        }
    }

    return [
        'inserted' => (int) $ingestStats['inserted'],
        'valid' => (int) $ingestStats['valid'],
        'unattributed' => (int) $ingestStats['unattributed'],
        'skipped_duplicates' => $skippedDuplicates + (int) $ingestStats['skipped_duplicates'],
        'enriched_v2' => $enrichedV2,
        'detail_fetches' => $detailFetches,
    ];
}

/**
 * Check whether public.github_sync_state.backfill_state (migration 010) is available.
 */
function fs_github_backfill_state_available(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'github_sync_state' AND column_name = 'backfill_state'");
        $cache[$key] = $stmt !== false && (int) $stmt->fetchColumn() === 1;
    } catch (Throwable) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Atomically persist historical backfill cursor to public.github_sync_state while holding sync_lock_token.
 * Never stores tokens or secrets and never alters last_successful_sync_at.
 */
function fs_github_save_backfill_state(PDO $pdo, string $repositoryUuid, string $lockToken, array $state): void
{
    if (!fs_github_backfill_state_available($pdo)) {
        return;
    }
    $cleanState = [
        'version' => 1,
        'status' => (string) ($state['status'] ?? 'running'),
        'run_id' => (string) ($state['run_id'] ?? ''),
        'since_iso' => (string) ($state['since_iso'] ?? ''),
        'until_iso' => (string) ($state['until_iso'] ?? ''),
        'next_page' => isset($state['next_page']) && $state['next_page'] !== null ? (int) $state['next_page'] : null,
        'last_commit_sha' => isset($state['last_commit_sha']) && $state['last_commit_sha'] !== null ? (string) $state['last_commit_sha'] : null,
        'pages_completed' => (int) ($state['pages_completed'] ?? 0),
        'inserted' => (int) ($state['inserted'] ?? 0),
        'skipped_duplicates' => (int) ($state['skipped_duplicates'] ?? 0),
        'unattributed' => (int) ($state['unattributed'] ?? 0),
        'enriched_v2' => (int) ($state['enriched_v2'] ?? 0),
        'retry_after_at' => isset($state['retry_after_at']) && $state['retry_after_at'] !== null ? (string) $state['retry_after_at'] : null,
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'error_code' => isset($state['error_code']) && $state['error_code'] !== null ? (string) $state['error_code'] : null,
    ];
    $stmt = $pdo->prepare(<<<'SQL'
        UPDATE public.github_sync_state
        SET backfill_state = CAST(:backfill_state AS JSONB),
            updated_at = CURRENT_TIMESTAMP
        WHERE repository_id = CAST(:repository_id AS UUID)
          AND sync_lock_token = CAST(:lock_token AS UUID)
    SQL);
    $stmt->execute([
        'backfill_state' => json_encode($cleanState, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'repository_id' => $repositoryUuid,
        'lock_token' => $lockToken,
    ]);
}

/**
 * Safely read persisted backfill_state for a GitHub task.
 */
function fs_github_get_backfill_state(PDO $pdo, string $taskId): ?array
{
    if (!valid_uuid($taskId) || !fs_github_backfill_state_available($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT gss.backfill_state::text AS backfill_state
        FROM public.github_repositories gr
        JOIN public.github_sync_state gss ON gss.repository_id = gr.id
        WHERE gr.task_id = CAST(:task_id AS UUID)
        LIMIT 1
    SQL);
    $stmt->execute(['task_id' => $taskId]);
    $raw = $stmt->fetchColumn();
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) && $decoded !== [] ? $decoded : null;
}

/**
 * Safely cancel an active/paused backfill while preserving cursor so it can be resumed later.
 */
function fs_github_cancel_backfill(string $taskId, ?PDO $pdo = null): array
{
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $pdo = $pdo ?? require_db();
    $state = fs_github_get_backfill_state($pdo, $taskId);
    if (!$state) {
        throw new RuntimeException('Belum ada proses backfill untuk tugas ini.');
    }
    if (($state['status'] ?? '') === 'completed') {
        return $state;
    }
    $state['status'] = 'cancelled';
    $state['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
    $stmt = $pdo->prepare(<<<'SQL'
        UPDATE public.github_sync_state gss
        SET backfill_state = CAST(:backfill_state AS JSONB),
            updated_at = CURRENT_TIMESTAMP
        FROM public.github_repositories gr
        WHERE gss.repository_id = gr.id
          AND gr.task_id = CAST(:task_id AS UUID)
          AND (gss.sync_lock_token IS NULL OR gss.sync_locked_until < CURRENT_TIMESTAMP)
    SQL);
    $stmt->execute([
        'backfill_state' => json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'task_id' => $taskId,
    ]);
    return $state;
}

/**
 * Execute one paginated historical backfill batch for a GitHub task.
 * Supports mode: 'start', 'resume', and 'completed'.
 * Preserves sync_from and last_successful_sync_at used by incremental sync.
 *
 * @return array<string, mixed>
 */
function fs_github_backfill_task(
    string $taskId,
    ?string $sinceIso = null,
    ?string $untilIso = null,
    int $page = 1,
    int $batchSize = 25,
    ?PDO $pdo = null,
    ?callable $transport = null,
    string $mode = 'start',
    ?string $expectedRunId = null
): array {
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $mode = strtolower(trim($mode));
    if (!in_array($mode, ['start', 'resume', 'completed'], true)) {
        throw new InvalidArgumentException('Mode backfill tidak valid.');
    }
    $safeBatch = min(25, max(1, $batchSize));

    $pdo = $pdo ?? require_db();
    require_once FS_ROOT . '/includes/telemetry_validator.php';

    $hasBackfillStateCol = fs_github_backfill_state_available($pdo);
    $backfillSelect = $hasBackfillStateCol ? ", gss.backfill_state::text AS backfill_state, gss.retry_after::text AS db_retry_after" : ", '{}' AS backfill_state, gss.retry_after::text AS db_retry_after";

    $repoStmt = $pdo->prepare("
        SELECT
            gr.id::text AS repository_uuid,
            gr.owner_login,
            gr.repository_name,
            gr.full_name,
            gr.status AS repo_status,
            gai.github_installation_id,
            gai.status AS installation_status
            {$backfillSelect}
        FROM public.github_repositories gr
        JOIN public.github_app_installations gai ON gai.id = gr.installation_id
        LEFT JOIN public.github_sync_state gss ON gss.repository_id = gr.id
        WHERE gr.task_id = CAST(:task_id AS UUID)
        LIMIT 1
    ");
    $repoStmt->execute(['task_id' => $taskId]);
    $repoRow = $repoStmt->fetch(PDO::FETCH_ASSOC);
    if (!$repoRow) {
        fs_github_link_task_repository($pdo, $taskId, $transport);
        $repoStmt->execute(['task_id' => $taskId]);
        $repoRow = $repoStmt->fetch(PDO::FETCH_ASSOC);
        if (!$repoRow) {
            throw new RuntimeException('Repository GitHub gagal dihubungkan.');
        }
    }
    if (($repoRow['installation_status'] ?? '') !== 'active' || ($repoRow['repo_status'] ?? '') !== 'active') {
        throw new RuntimeException('Instalasi atau akses repository GitHub App sedang tidak aktif.');
    }

    $taskContext = fs_fetch_task_validation_context($taskId, $pdo);
    if (!$taskContext || ($taskContext['task_type'] ?? '') !== 'github') {
        throw new RuntimeException('Konteks tugas GitHub tidak valid.');
    }

    $storedState = json_decode((string) ($repoRow['backfill_state'] ?? '{}'), true);
    if (!is_array($storedState)) {
        $storedState = [];
    }

    if ($mode === 'completed') {
        if (($storedState['status'] ?? '') !== 'completed') {
            throw new RuntimeException('Backfill belum berstatus selesai.');
        }
        return $storedState + ['already_completed' => true, 'has_more' => false];
    }

    if ($mode === 'resume') {
        if ($storedState === [] || empty($storedState['since_iso']) || empty($storedState['until_iso'])) {
            throw new RuntimeException('Cursor backfill tidak ditemukan di database. Mulai backfill baru.');
        }
        if (($storedState['status'] ?? '') === 'completed') {
            return $storedState + ['already_completed' => true, 'has_more' => false];
        }
        if ($expectedRunId !== null && ($storedState['run_id'] ?? '') !== $expectedRunId) {
            throw new RuntimeException('Run ID backfill tidak cocok dengan state database.');
        }
        $retryCheck = (string) ($storedState['retry_after_at'] ?? ($repoRow['db_retry_after'] ?? ''));
        if ($retryCheck !== '') {
            $retryEpoch = strtotime($retryCheck);
            if ($retryEpoch !== false && $retryEpoch > time()) {
                $waitSec = max(1, $retryEpoch - time());
                throw new FsGitHubRateLimitException(
                    'Rate limit GitHub masih berlaku. Lanjutkan backfill setelah ' . gmdate('Y-m-d\TH:i:s\Z', $retryEpoch) . '.',
                    429,
                    $waitSec,
                    gmdate('Y-m-d\TH:i:s\Z', $retryEpoch)
                );
            }
        }
        $range = fs_github_validate_date_range((string) $storedState['since_iso'], (string) $storedState['until_iso']);
        $safePage = max(1, (int) ($storedState['next_page'] ?? 1));
        $runId = (string) ($storedState['run_id'] ?? '');
        $cumPages = (int) ($storedState['pages_completed'] ?? 0);
        $cumInserted = (int) ($storedState['inserted'] ?? 0);
        $cumSkipped = (int) ($storedState['skipped_duplicates'] ?? 0);
        $cumUnattr = (int) ($storedState['unattributed'] ?? 0);
        $cumEnriched = (int) ($storedState['enriched_v2'] ?? 0);
        $lastSha = $storedState['last_commit_sha'] ?? null;
    } else {
        $range = fs_github_validate_date_range((string) ($sinceIso ?? ''), $untilIso);
        $safePage = max(1, $page);
        $runId = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff), random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
        );
        $cumPages = 0;
        $cumInserted = 0;
        $cumSkipped = 0;
        $cumUnattr = 0;
        $cumEnriched = 0;
        $lastSha = null;
    }

    $lockToken = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
    $repositoryUuid = (string) $repoRow['repository_uuid'];
    if (!fs_github_acquire_sync_lock($pdo, $repositoryUuid, $lockToken)) {
        throw new RuntimeException('Sinkronisasi atau backfill repository GitHub sedang berjalan. Tunggu beberapa saat.');
    }

    $currentBackfillState = [
        'version' => 1,
        'status' => 'running',
        'run_id' => $runId,
        'since_iso' => $range['since_iso'],
        'until_iso' => $range['until_iso'],
        'next_page' => $safePage,
        'last_commit_sha' => $lastSha,
        'pages_completed' => $cumPages,
        'inserted' => $cumInserted,
        'skipped_duplicates' => $cumSkipped,
        'unattributed' => $cumUnattr,
        'enriched_v2' => $cumEnriched,
        'retry_after_at' => null,
        'error_code' => null,
    ];
    fs_github_save_backfill_state($pdo, $repositoryUuid, $lockToken, $currentBackfillState);

    $finalStatus = 'error';
    $errorCode = 'GITHUB_BACKFILL_ERROR';
    $retryAfterIso = null;

    try {
        $appConfig = fs_github_app_config();
        $tokenInfo = fs_github_create_installation_token((int) $repoRow['github_installation_id'], $appConfig, $transport);
        $token = $tokenInfo['token'];

        try {
            $pageResult = fs_github_fetch_repository_commits(
                (string) $repoRow['owner_login'],
                (string) $repoRow['repository_name'],
                $range['since_iso'],
                $token,
                $transport,
                $range['until_iso'],
                $safePage,
                $safeBatch,
                true
            );

            $normalizedCommits = [];
            $extIds = [];
            foreach ($pageResult['commits'] as $item) {
                if (!is_array($item) || empty($item['sha'])) {
                    continue;
                }
                $sha = strtolower(trim((string) $item['sha']));
                $commitData = is_array($item['commit'] ?? null) ? $item['commit'] : [];
                $authorMeta = is_array($commitData['author'] ?? null) ? $commitData['author'] : [];
                $committerMeta = is_array($commitData['committer'] ?? null) ? $commitData['committer'] : [];
                $authorObj = is_array($item['author'] ?? null) ? $item['author'] : [];
                $normalizedCommits[] = [
                    'sha' => $sha,
                    'timestamp' => (string) ($authorMeta['date'] ?? ($committerMeta['date'] ?? '')),
                    'author_github_id' => $authorObj['id'] ?? null,
                    'message' => fs_github_extract_commit_message($item),
                ];
                $extIds[] = 'github:commit:' . $sha;
            }

            $existingByExt = [];
            if ($extIds !== []) {
                $placeholders = [];
                $qParams = ['task_id' => $taskId];
                foreach ($extIds as $i => $ext) {
                    $ph = ':ext_' . $i;
                    $placeholders[] = $ph;
                    $qParams['ext_' . $i] = $ext;
                }
                $exStmt = $pdo->prepare("
                    SELECT id::text AS id, user_id::text AS user_id, external_id, activity_timestamp::text AS activity_timestamp, raw_delta, filtered_delta, metadata::text AS metadata_json
                    FROM public.telemetry_logs
                    WHERE task_id = CAST(:task_id AS UUID)
                      AND source = 'github'
                      AND external_id IN (" . implode(', ', $placeholders) . ")
                ");
                $exStmt->execute($qParams);
                foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
                    $meta = json_decode((string) ($exRow['metadata_json'] ?? '{}'), true);
                    $existingByExt[(string) $exRow['external_id']] = [
                        'id' => (string) $exRow['id'],
                        'user_id' => $exRow['user_id'] ?? null,
                        'activity_timestamp' => (string) ($exRow['activity_timestamp'] ?? ''),
                        'raw_delta' => (float) ($exRow['raw_delta'] ?? 0.0),
                        'filtered_delta' => (float) ($exRow['filtered_delta'] ?? 0.0),
                        'metadata' => is_array($meta) ? $meta : [],
                    ];
                }
            }

            $detailFetcher = static fn(string $sha): ?array => fs_github_fetch_commit_detail(
                (string) $repoRow['owner_login'],
                (string) $repoRow['repository_name'],
                $sha,
                $token,
                $transport
            );

            $metadataUpdater = static function (string $rowId, array $updatedMeta) use ($pdo): void {
                $upd = $pdo->prepare("UPDATE public.telemetry_logs SET metadata = CAST(:metadata AS JSONB) WHERE id = CAST(:id AS UUID)");
                $upd->execute([
                    'metadata' => json_encode($updatedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'id' => $rowId,
                ]);
            };

            $stats = fs_github_backfill_process_page(
                $normalizedCommits,
                $taskContext,
                $existingByExt,
                static fn(string $gid): ?string => fs_github_resolve_verified_user_id($pdo, $gid),
                static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx, $pdo),
                static fn(array $row): int => fs_github_insert_telemetry_row($pdo, $row),
                $metadataUpdater,
                (string) $repoRow['full_name'],
                $detailFetcher,
                $safeBatch
            );
            $stats['reattributed'] = fs_github_reattribute_unattributed_events($pdo, $taskId, $taskContext);
            $stats['enriched_titles'] = fs_github_enrich_existing_commit_titles($pdo, $taskId, $normalizedCommits);
        } finally {
            unset($token);
        }

        $hasMore = (bool) $pageResult['has_more'];
        $finalStatus = $hasMore ? 'partial' : 'synced';
        $errorCode = null;
        $nextPage = $hasMore ? (int) $pageResult['next_page'] : null;

        $completedState = [
            'version' => 1,
            'status' => $hasMore ? 'has_more' : 'completed',
            'run_id' => $runId,
            'since_iso' => $range['since_iso'],
            'until_iso' => $range['until_iso'],
            'next_page' => $nextPage,
            'last_commit_sha' => $pageResult['last_commit_sha'] ?? $lastSha,
            'pages_completed' => $cumPages + 1,
            'inserted' => $cumInserted + (int) $stats['inserted'],
            'skipped_duplicates' => $cumSkipped + (int) $stats['skipped_duplicates'],
            'unattributed' => $cumUnattr + (int) $stats['unattributed'],
            'reattributed' => (int) ($stats['reattributed'] ?? 0),
            'enriched_v2' => $cumEnriched + (int) $stats['enriched_v2'],
            'retry_after_at' => null,
            'error_code' => null,
        ];
        fs_github_save_backfill_state($pdo, $repositoryUuid, $lockToken, $completedState);

        return $stats + [
            'status' => $completedState['status'],
            'run_id' => $runId,
            'since_iso' => $range['since_iso'],
            'until_iso' => $range['until_iso'],
            'page' => $pageResult['page'],
            'per_page' => $pageResult['per_page'],
            'has_more' => $hasMore,
            'next_page' => $nextPage,
            'last_commit_sha' => $completedState['last_commit_sha'],
            'pages_completed' => $completedState['pages_completed'],
        ];
    } catch (FsGitHubRateLimitException $e) {
        $finalStatus = 'error';
        $errorCode = 'RATE_LIMITED';
        $retryAfterIso = $e->getRetryAfterAt();
        $currentBackfillState['status'] = 'rate_limited';
        $currentBackfillState['error_code'] = 'RATE_LIMITED';
        $currentBackfillState['retry_after_at'] = $retryAfterIso;
        fs_github_save_backfill_state($pdo, $repositoryUuid, $lockToken, $currentBackfillState);

        return [
            'status' => 'rate_limited',
            'run_id' => $runId,
            'error_code' => 'RATE_LIMITED',
            'http_status' => $e->getHttpStatus(),
            'retry_after_seconds' => $e->getRetryAfterSeconds(),
            'retry_after_at' => $retryAfterIso,
            'since_iso' => $range['since_iso'],
            'until_iso' => $range['until_iso'],
            'page' => $safePage,
            'per_page' => $safeBatch,
            'has_more' => true,
            'next_page' => $safePage,
            'last_commit_sha' => $lastSha,
            'inserted' => 0,
            'valid' => 0,
            'unattributed' => 0,
            'reattributed' => 0,
            'skipped_duplicates' => 0,
            'enriched_v2' => 0,
            'detail_fetches' => 0,
        ];
    } catch (Throwable $e) {
        $currentBackfillState['status'] = 'error';
        $currentBackfillState['error_code'] = 'GITHUB_BACKFILL_ERROR';
        fs_github_save_backfill_state($pdo, $repositoryUuid, $lockToken, $currentBackfillState);
        throw $e;
    } finally {
        fs_github_release_sync_lock($pdo, $repositoryUuid, $lockToken, $finalStatus, null, $errorCode, false, $retryAfterIso);
    }
}

/**
 * Read-only preview of GitHub contributors & commits for a historical backfill date range.
 * Never writes telemetry, never modifies backfill_state or last_successful_sync_at, and
 * strictly attributes contributors only via verified numeric GitHub user IDs.
 *
 * @return array<string, mixed>
 */
function fs_github_preview_backfill(
    string $taskId,
    string $sinceIso,
    ?string $untilIso = null,
    int $page = 1,
    int $batchSize = 25,
    ?PDO $pdo = null,
    ?callable $transport = null
): array {
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $range = fs_github_validate_date_range($sinceIso, $untilIso);
    $safePage = max(1, $page);
    $safeBatch = min(25, max(1, $batchSize));

    $pdo = $pdo ?? require_db();
    require_once FS_ROOT . '/includes/telemetry_validator.php';

    $repoStmt = $pdo->prepare("
        SELECT
            gr.owner_login,
            gr.repository_name,
            gr.full_name,
            gr.status AS repo_status,
            gai.github_installation_id,
            gai.status AS installation_status
        FROM public.github_repositories gr
        JOIN public.github_app_installations gai ON gai.id = gr.installation_id
        WHERE gr.task_id = CAST(:task_id AS UUID)
        LIMIT 1
    ");
    $repoStmt->execute(['task_id' => $taskId]);
    $repoRow = $repoStmt->fetch(PDO::FETCH_ASSOC);
    if (!$repoRow || ($repoRow['installation_status'] ?? '') !== 'active' || ($repoRow['repo_status'] ?? '') !== 'active') {
        throw new RuntimeException('Repository atau instalasi GitHub App belum aktif untuk tugas ini.');
    }

    $taskContext = fs_fetch_task_validation_context($taskId, $pdo);
    if (!$taskContext || ($taskContext['task_type'] ?? '') !== 'github') {
        throw new RuntimeException('Konteks tugas GitHub tidak valid.');
    }
    $memberIds = array_map('strtolower', (array) ($taskContext['member_ids'] ?? []));

    $userNameStmt = $pdo->prepare("
        SELECT u.id::text AS id, u.name
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        WHERE gm.group_id = CAST(:group_id AS UUID)
    ");
    $userNameStmt->execute(['group_id' => (string) $taskContext['group_id']]);
    $userNames = [];
    foreach ($userNameStmt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
        $userNames[strtolower((string) $ur['id'])] = (string) $ur['name'];
    }

    $appConfig = fs_github_app_config();
    $tokenInfo = fs_github_create_installation_token((int) $repoRow['github_installation_id'], $appConfig, $transport);
    $token = $tokenInfo['token'];

    try {
        $pageResult = fs_github_fetch_repository_commits(
            (string) $repoRow['owner_login'],
            (string) $repoRow['repository_name'],
            $range['since_iso'],
            $token,
            $transport,
            $range['until_iso'],
            $safePage,
            $safeBatch,
            true
        );
    } finally {
        unset($token);
    }

    $commits = is_array($pageResult['commits'] ?? null) ? $pageResult['commits'] : [];
    $extIds = [];
    foreach ($commits as $item) {
        if (is_array($item) && !empty($item['sha'])) {
            $extIds[] = 'github:commit:' . strtolower(trim((string) $item['sha']));
        }
    }

    $existingExt = [];
    if ($extIds !== []) {
        $placeholders = [];
        $qParams = ['task_id' => $taskId];
        foreach ($extIds as $i => $ext) {
            $ph = ':pext_' . $i;
            $placeholders[] = $ph;
            $qParams['pext_' . $i] = $ext;
        }
        $exStmt = $pdo->prepare("
            SELECT external_id
            FROM public.telemetry_logs
            WHERE task_id = CAST(:task_id AS UUID)
              AND source = 'github'
              AND external_id IN (" . implode(', ', $placeholders) . ")
        ");
        $exStmt->execute($qParams);
        foreach ($exStmt->fetchAll(PDO::FETCH_COLUMN) as $ex) {
            $existingExt[(string) $ex] = true;
        }
    }

    $verifiedLinked = [];
    $unlinkedGithub = [];
    $bots = [];
    $noVerifiedAuthorCount = 0;
    $alreadyImportedCount = 0;
    $newCommitsCount = 0;
    $resolvedCache = [];

    foreach ($commits as $item) {
        if (!is_array($item) || empty($item['sha'])) {
            continue;
        }
        $sha = strtolower(trim((string) $item['sha']));
        $extId = 'github:commit:' . $sha;
        if (isset($existingExt[$extId])) {
            $alreadyImportedCount++;
        } else {
            $newCommitsCount++;
        }

        $authorObj = is_array($item['author'] ?? null) ? $item['author'] : null;
        $rawAuthorId = $authorObj['id'] ?? null;
        if ($authorObj === null || $rawAuthorId === null || $rawAuthorId === '') {
            $noVerifiedAuthorCount++;
            continue;
        }

        $authorLogin = trim((string) ($authorObj['login'] ?? 'unknown'));
        $authorType = trim((string) ($authorObj['type'] ?? 'User'));
        $isBot = strcasecmp($authorType, 'Bot') === 0 || str_ends_with(strtolower($authorLogin), '[bot]');
        $gid = fs_github_normalize_user_id($rawAuthorId);

        if ($isBot) {
            if (!isset($bots[$gid])) {
                $bots[$gid] = ['github_user_id' => $gid, 'github_login' => $authorLogin, 'commits' => 0];
            }
            $bots[$gid]['commits']++;
            continue;
        }

        if (!array_key_exists($gid, $resolvedCache)) {
            $resolvedCache[$gid] = fs_github_resolve_verified_user_id($pdo, $gid);
        }
        $fsUserId = $resolvedCache[$gid];

        if ($fsUserId !== null && in_array(strtolower($fsUserId), $memberIds, true)) {
            $key = strtolower($fsUserId);
            if (!isset($verifiedLinked[$key])) {
                $verifiedLinked[$key] = [
                    'user_id' => $fsUserId,
                    'name' => $userNames[$key] ?? 'Anggota',
                    'github_user_id' => $gid,
                    'github_login' => $authorLogin,
                    'commits' => 0,
                ];
            }
            $verifiedLinked[$key]['commits']++;
        } else {
            if (!isset($unlinkedGithub[$gid])) {
                $unlinkedGithub[$gid] = [
                    'github_user_id' => $gid,
                    'github_login' => $authorLogin,
                    'commits' => 0,
                    'note' => $fsUserId !== null
                        ? 'Terhubung ke pengguna di luar anggota kelompok (unattributed untuk tugas ini)'
                        : 'Belum menghubungkan GitHub di FairShare (berpotensi unattributed sampai account linking terverifikasi)',
                ];
            }
            $unlinkedGithub[$gid]['commits']++;
        }
    }

    return [
        'repository' => (string) $repoRow['full_name'],
        'since_iso' => $range['since_iso'],
        'until_iso' => $range['until_iso'],
        'page' => $pageResult['page'],
        'per_page' => $pageResult['per_page'],
        'has_more' => (bool) $pageResult['has_more'],
        'commits_in_page' => count($commits),
        'new_commits_count' => $newCommitsCount,
        'already_imported_count' => $alreadyImportedCount,
        'verified_linked' => array_values($verifiedLinked),
        'unlinked_github' => array_values($unlinkedGithub),
        'bots' => array_values($bots),
        'no_verified_author_count' => $noVerifiedAuthorCount,
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
}

function fs_github_handle_webhook_event(
    PDO $pdo,
    string $eventName,
    array $payload,
    ?string $deliveryId = null,
    ?callable $transport = null
): array {
    $eventName = strtolower(trim($eventName));
    $action = strtolower(trim((string) ($payload['action'] ?? '')));

    if ($eventName === 'ping') {
        return ['ok' => true, 'event' => 'ping'];
    }

    if ($eventName === 'installation') {
        $inst = is_array($payload['installation'] ?? null) ? $payload['installation'] : null;
        if ($inst === null) {
            throw new InvalidArgumentException('Payload installation tidak valid.');
        }
        $status = match ($action) {
            'deleted' => 'uninstalled',
            'suspend' => 'suspended',
            default => 'active',
        };
        $instUuid = fs_github_upsert_installation($pdo, $inst, $status);
        if ($status === 'uninstalled') {
            fs_github_mark_installation_repositories_access_lost($pdo, $instUuid, null);
        } elseif ($status === 'active' && is_array($payload['repositories'] ?? null)) {
            $repoStmt = $pdo->prepare("SELECT id::text FROM public.tasks WHERE task_type = 'github' AND LOWER(external_resource_id) = LOWER(:full_name) LIMIT 1");
            foreach ($payload['repositories'] as $repo) {
                if (!is_array($repo) || empty($repo['full_name'])) {
                    continue;
                }
                $repoStmt->execute(['full_name' => (string) $repo['full_name']]);
                $taskId = $repoStmt->fetchColumn();
                if (is_string($taskId) && valid_uuid($taskId)) {
                    $repo['owner'] = $repo['owner'] ?? ($inst['account'] ?? []);
                    fs_github_upsert_repository($pdo, $taskId, $instUuid, $repo, 'active');
                }
            }
        }
        return ['ok' => true, 'event' => 'installation', 'action' => $action, 'status' => $status];
    }

    if ($eventName === 'installation_repositories') {
        $inst = is_array($payload['installation'] ?? null) ? $payload['installation'] : null;
        if ($inst === null) {
            throw new InvalidArgumentException('Payload installation_repositories tidak valid.');
        }
        $instUuid = fs_github_upsert_installation($pdo, $inst, 'active');
        $addedCount = 0;
        $removedCount = 0;

        if (is_array($payload['repositories_added'] ?? null)) {
            $repoStmt = $pdo->prepare("SELECT id::text FROM public.tasks WHERE task_type = 'github' AND LOWER(external_resource_id) = LOWER(:full_name) LIMIT 1");
            foreach ($payload['repositories_added'] as $repo) {
                if (!is_array($repo) || empty($repo['full_name'])) {
                    continue;
                }
                $repoStmt->execute(['full_name' => (string) $repo['full_name']]);
                $taskId = $repoStmt->fetchColumn();
                if (is_string($taskId) && valid_uuid($taskId)) {
                    $repo['owner'] = $repo['owner'] ?? ($inst['account'] ?? []);
                    fs_github_upsert_repository($pdo, $taskId, $instUuid, $repo, 'active');
                    $addedCount++;
                }
            }
        }
        if (is_array($payload['repositories_removed'] ?? null)) {
            $removedIds = array_values(array_filter(array_map(
                static fn($r) => is_array($r) ? ($r['id'] ?? null) : null,
                $payload['repositories_removed']
            )));
            if ($removedIds !== []) {
                $removedCount = fs_github_mark_installation_repositories_access_lost($pdo, $instUuid, $removedIds);
            }
        }
        return ['ok' => true, 'event' => 'installation_repositories', 'added' => $addedCount, 'removed' => $removedCount];
    }

    if ($eventName === 'push') {
        $instId = (int) ($payload['installation']['id'] ?? 0);
        $repoPayload = is_array($payload['repository'] ?? null) ? $payload['repository'] : [];
        $githubRepoId = (int) ($repoPayload['id'] ?? 0);
        $fullName = trim((string) ($repoPayload['full_name'] ?? ''));
        if ($instId <= 0 || $githubRepoId <= 0 || $fullName === '') {
            throw new InvalidArgumentException('Payload push tidak memiliki installation atau repository yang valid.');
        }

        $repoStmt = $pdo->prepare(<<<'SQL'
            SELECT
                gr.task_id::text AS task_id,
                gr.full_name,
                gr.owner_login,
                gr.repository_name,
                gr.status AS repo_status,
                gai.status AS installation_status
            FROM public.github_repositories gr
            JOIN public.github_app_installations gai ON gai.id = gr.installation_id
            WHERE gr.github_repository_id = CAST(:repo_id AS BIGINT)
              AND gai.github_installation_id = CAST(:inst_id AS BIGINT)
            LIMIT 1
        SQL);
        $repoStmt->execute(['repo_id' => (string) $githubRepoId, 'inst_id' => (string) $instId]);
        $linked = $repoStmt->fetch(PDO::FETCH_ASSOC);
        if (!$linked
            || ($linked['installation_status'] ?? '') !== 'active'
            || ($linked['repo_status'] ?? '') !== 'active'
            || strcasecmp((string) $linked['full_name'], $fullName) !== 0) {
            return ['ok' => true, 'event' => 'push', 'ignored' => true, 'reason' => 'repository_not_linked_or_inactive'];
        }

        require_once FS_ROOT . '/includes/telemetry_validator.php';
        $taskContext = fs_fetch_task_validation_context((string) $linked['task_id'], $pdo);
        if (!$taskContext || ($taskContext['task_type'] ?? '') !== 'github') {
            return ['ok' => true, 'event' => 'push', 'ignored' => true, 'reason' => 'invalid_task_context'];
        }

        $commits = is_array($payload['commits'] ?? null) ? $payload['commits'] : [];
        if ($commits === []) {
            return ['ok' => true, 'event' => 'push', 'inserted' => 0, 'valid' => 0, 'unattributed' => 0, 'skipped_duplicates' => 0];
        }

        $token = null;
        $normalized = [];
        foreach ($commits as $c) {
            if (!is_array($c) || empty($c['id'])) {
                continue;
            }
            $sha = (string) $c['id'];
            $authorId = $c['author']['id'] ?? null;
            $prefetchedDetail = null;
            if (($authorId === null || $authorId === '') && $instId > 0) {
                try {
                    if ($token === null) {
                        $tokenInfo = fs_github_create_installation_token($instId, fs_github_app_config(), $transport);
                        $token = $tokenInfo['token'];
                    }
                    $prefetchedDetail = fs_github_fetch_commit_detail((string) $linked['owner_login'], (string) $linked['repository_name'], $sha, $token, $transport);
                    $authorId = $prefetchedDetail['author']['id'] ?? null;
                } catch (Throwable $e) {
                    $authorId = null;
                    $prefetchedDetail = null;
                }
            }
            $normalized[] = [
                'sha' => $sha,
                'timestamp' => (string) ($c['timestamp'] ?? ''),
                'author_github_id' => $authorId,
                'message' => fs_github_extract_commit_message($c),
                'detail' => $prefetchedDetail,
            ];
        }

        $detailFetcher = static function (string $sha) use (&$token, $instId, $linked, $transport): ?array {
            if ($instId <= 0) {
                return null;
            }
            if ($token === null) {
                $tokenInfo = fs_github_create_installation_token($instId, fs_github_app_config(), $transport);
                $token = $tokenInfo['token'];
            }
            return fs_github_fetch_commit_detail((string) $linked['owner_login'], (string) $linked['repository_name'], $sha, $token, $transport);
        };

        try {
            $stats = fs_github_ingest_commits(
                $normalized,
                $taskContext,
                static fn(string $gid): ?string => fs_github_resolve_verified_user_id($pdo, $gid),
                static fn(array $event, array $ctx): array => fs_validate_telemetry_event($event, $ctx, $pdo),
                static fn(array $row): int => fs_github_insert_telemetry_row($pdo, $row),
                (string) $linked['full_name'],
                $deliveryId,
                $detailFetcher
            );
        } finally {
            unset($token);
        }
        return ['ok' => true, 'event' => 'push'] + $stats;
    }

    return ['ok' => true, 'event' => $eventName, 'ignored' => true, 'reason' => 'unsupported_event'];
}

function fs_github_installation_selection(array|string|null $permissionsJson): ?string
{
    if (is_string($permissionsJson)) {
        $decoded = json_decode($permissionsJson, true);
        $permissions = is_array($decoded) ? $decoded : [];
    } elseif (is_array($permissionsJson)) {
        $permissions = $permissionsJson;
    } else {
        $permissions = [];
    }
    $sel = strtolower(trim((string) ($permissions['_fairshare']['repository_selection'] ?? ($permissions['repository_selection'] ?? ''))));
    return in_array($sel, ['all', 'selected'], true) ? $sel : null;
}

function fs_github_resolve_app_slug(?callable $transport = null): string
{
    $configuredSlug = trim(app_env('GITHUB_APP_SLUG'));
    if ($configuredSlug !== '' && preg_match('/^[a-zA-Z0-9-]+$/', $configuredSlug)) {
        return $configuredSlug;
    }
    $appConfig = fs_github_app_config();
    $jwt = fs_github_app_jwt((string) $appConfig['app_id'], (string) $appConfig['private_key']);
    try {
        $appInfo = fs_github_http_get_with_token('https://api.github.com/app', $jwt, $transport);
    } finally {
        unset($jwt);
    }
    $slug = trim((string) ($appInfo['slug'] ?? ''));
    if ($slug === '' || !preg_match('/^[a-zA-Z0-9-]+$/', $slug)) {
        throw new RuntimeException('Slug GitHub App tidak dapat ditentukan dari GitHub API.');
    }
    return $slug;
}

function fs_github_start_install(array &$session, string $userId, int $now, string $appSlug): array
{
    if (!valid_uuid($userId)) {
        throw new InvalidArgumentException('Pengguna FairShare tidak valid.');
    }
    $slug = trim($appSlug);
    if ($slug === '' || !preg_match('/^[a-zA-Z0-9-]+$/', $slug)) {
        throw new InvalidArgumentException('Slug GitHub App tidak valid.');
    }
    $state = bin2hex(random_bytes(32));
    $session['github_install_state'] = [
        'state' => $state,
        'started_at' => $now,
        'user_id' => strtolower($userId),
    ];
    return [
        'state' => $state,
        'installation_url' => 'https://github.com/apps/' . rawurlencode($slug) . '/installations/new?' . http_build_query([
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986),
    ];
}

function fs_github_consume_install_state(array $query, array &$session, string $userId, int $now, bool $requireState = true): bool
{
    $pending = $session['github_install_state'] ?? null;
    unset($session['github_install_state']); // Single-use even if validation fails.

    $returnedState = trim((string) ($query['state'] ?? ''));
    if (!$requireState && $returnedState === '' && $pending === null) {
        return false;
    }
    if (!is_array($pending)) {
        throw new RuntimeException('State instalasi GitHub tidak ditemukan atau sudah digunakan.');
    }
    if ($returnedState === '' || !hash_equals((string) ($pending['state'] ?? ''), $returnedState)) {
        throw new RuntimeException('Validasi state instalasi GitHub gagal.');
    }
    $started = (int) ($pending['started_at'] ?? 0);
    if ($started <= 0 || $started > $now || $started < $now - 900) {
        throw new RuntimeException('Sesi instalasi GitHub App telah kedaluwarsa. Ulangi dari halaman Koneksi.');
    }
    if (!hash_equals((string) ($pending['user_id'] ?? ''), strtolower($userId))) {
        throw new RuntimeException('Sesi instalasi GitHub App tidak cocok dengan akun FairShare.');
    }
    return true;
}

function fs_github_session_cipher_key(?string $overrideSecret = null): string
{
    $secret = trim($overrideSecret ?? app_env('APP_ENCRYPTION_KEY'));
    if ($secret === '') {
        throw new RuntimeException('APP_ENCRYPTION_KEY belum diatur untuk mengamankan sesi GitHub.');
    }
    if (strlen($secret) === 64 && ctype_xdigit($secret)) {
        $bin = hex2bin($secret);
        if ($bin !== false && strlen($bin) === 32) {
            return $bin;
        }
    }
    if (strlen($secret) < 32) {
        throw new RuntimeException('APP_ENCRYPTION_KEY terlalu pendek (minimal 32 karakter atau 64 karakter hex).');
    }
    return hash('sha256', $secret, true);
}

function fs_github_store_session_user_token(array &$session, string $userId, string $token, int $now, ?callable $encryptor = null): void
{
    if (!valid_uuid($userId)) {
        throw new InvalidArgumentException('Pengguna FairShare tidak valid.');
    }
    if (trim($token) === '') {
        throw new RuntimeException('Token otorisasi GitHub tidak boleh kosong.');
    }
    $key = fs_github_session_cipher_key();
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('Ekstensi OpenSSL tidak tersedia untuk mengenkripsi sesi GitHub.');
    }

    $nonce = random_bytes(12);
    $tag = '';
    if ($encryptor !== null) {
        $cipher = $encryptor($token, $key, $nonce, $tag);
    } else {
        $cipher = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    }
    if (!is_string($cipher) || $cipher === '' || !is_string($tag) || strlen($tag) !== 16) {
        throw new RuntimeException('Gagal mengenkripsi token sesi GitHub.');
    }

    $session['github_oauth_user_token'] = [
        'user_id' => strtolower($userId),
        'alg' => 'aes-256-gcm',
        'nonce' => base64_encode($nonce),
        'tag' => base64_encode($tag),
        'ciphertext' => base64_encode($cipher),
        'encrypted' => true,
        'expires_at' => $now + 1800,
    ];
}

function fs_github_get_session_user_token(array &$session, string $userId, int $now): string
{
    $entry = $session['github_oauth_user_token'] ?? null;
    if (!is_array($entry)) {
        throw new RuntimeException('Sesi otorisasi GitHub Anda tidak ditemukan. Hubungkan ulang akun GitHub terlebih dahulu.');
    }
    if (($entry['encrypted'] ?? false) !== true || ($entry['alg'] ?? '') !== 'aes-256-gcm' || array_key_exists('token', $entry)) {
        unset($session['github_oauth_user_token']);
        throw new RuntimeException('Format token sesi GitHub tidak aman atau sudah usang. Hubungkan ulang akun GitHub.');
    }
    if (!hash_equals((string) ($entry['user_id'] ?? ''), strtolower($userId))
        || (int) ($entry['expires_at'] ?? 0) < $now) {
        unset($session['github_oauth_user_token']);
        throw new RuntimeException('Sesi otorisasi GitHub Anda telah kedaluwarsa. Klik "Hubungkan / Verifikasi Ulang OAuth GitHub" terlebih dahulu.');
    }

    $nonce = base64_decode((string) ($entry['nonce'] ?? ''), true);
    $tag = base64_decode((string) ($entry['tag'] ?? ''), true);
    $cipher = base64_decode((string) ($entry['ciphertext'] ?? ''), true);
    if ($nonce === false || strlen($nonce) !== 12 || $tag === false || strlen($tag) !== 16 || $cipher === false || $cipher === '') {
        unset($session['github_oauth_user_token']);
        throw new RuntimeException('Token sesi GitHub tidak valid. Hubungkan ulang akun GitHub.');
    }

    $key = fs_github_session_cipher_key();
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '');
    if (!is_string($plain) || $plain === '') {
        unset($session['github_oauth_user_token']);
        throw new RuntimeException('Token sesi GitHub tidak dapat dibuka. Hubungkan ulang akun GitHub.');
    }
    return $plain;
}

function fs_github_fetch_user_installations(string $userAccessToken, ?callable $transport = null, int $maxPages = 20): array
{
    return fs_github_fetch_paginated_collection(
        'https://api.github.com/user/installations',
        'installations',
        $userAccessToken,
        $transport,
        $maxPages
    );
}

function fs_github_verify_installation_setup(
    PDO $pdo,
    array $query,
    array &$session,
    string $userId,
    string $userAccessToken,
    int $now,
    ?callable $transport = null
): array {
    if (!valid_uuid($userId)) {
        throw new InvalidArgumentException('Pengguna FairShare tidak valid.');
    }
    $setupAction = strtolower(trim((string) ($query['setup_action'] ?? 'install')));
    if (!in_array($setupAction, ['install', 'update'], true)) {
        throw new RuntimeException('Parameter setup_action GitHub tidak valid.');
    }

    $requireState = ($setupAction === 'install') || array_key_exists('state', $query);
    fs_github_consume_install_state($query, $session, $userId, $now, $requireState);

    $installationId = fs_github_normalize_user_id($query['installation_id'] ?? null);

    $accStmt = $pdo->prepare("SELECT github_user_id::text AS github_user_id, github_login FROM public.github_user_accounts WHERE user_id = CAST(:uid AS UUID) AND disconnected_at IS NULL LIMIT 1");
    $accStmt->execute(['uid' => $userId]);
    $verifiedAccount = $accStmt->fetch(PDO::FETCH_ASSOC);
    if (!$verifiedAccount) {
        throw new RuntimeException('Akun GitHub belum terverifikasi via OAuth. Selesaikan tahap 1 terlebih dahulu.');
    }

    $userInstallations = fs_github_fetch_user_installations($userAccessToken, $transport);
    $matched = null;
    foreach ($userInstallations as $inst) {
        if (!is_array($inst) || !isset($inst['id'])) {
            continue;
        }
        try {
            if (fs_github_normalize_user_id($inst['id']) === $installationId) {
                $matched = $inst;
                break;
            }
        } catch (Throwable) {
            continue;
        }
    }
    if ($matched === null) {
        throw new RuntimeException('Instalasi GitHub App #' . $installationId . ' tidak ditemukan pada akun GitHub Anda.');
    }

    $account = is_array($matched['account'] ?? null) ? $matched['account'] : [];
    $accountType = (string) ($account['type'] ?? 'User');
    $accountGithubId = fs_github_normalize_user_id($account['id'] ?? null);
    if ($accountType === 'User' && $accountGithubId !== (string) $verifiedAccount['github_user_id']) {
        throw new RuntimeException('Instalasi GitHub App bukan milik akun GitHub yang terhubung.');
    }
    if (!empty($matched['suspended_at'])) {
        throw new RuntimeException('Instalasi GitHub App sedang dalam status suspended.');
    }

    $appConfig = fs_github_app_config();
    $tokenInfo = fs_github_create_installation_token((int) $installationId, $appConfig, $transport, $now);
    $instToken = $tokenInfo['token'];
    try {
        $repos = fs_github_fetch_installation_repositories($instToken, $transport);
    } finally {
        unset($instToken);
    }

    $selection = strtolower(trim((string) ($matched['repository_selection'] ?? 'selected')));
    if (!in_array($selection, ['all', 'selected'], true)) {
        $selection = 'selected';
    }
    $matched['repository_selection'] = $selection;

    $installationUuid = fs_github_upsert_installation($pdo, $matched, 'active', $userId);

    return [
        'installation_uuid' => $installationUuid,
        'github_installation_id' => $installationId,
        'account_type' => $accountType,
        'account_login' => (string) ($account['login'] ?? ''),
        'repository_selection' => $selection,
        'has_full_access' => ($selection === 'all'),
        'accessible_repo_count' => count($repos),
        'setup_action' => $setupAction,
    ];
}

function fs_github_verify_task_repository_access(PDO $pdo, string $taskId, string $fullName, ?callable $transport = null): array
{
    if (!valid_uuid($taskId)) {
        throw new InvalidArgumentException('ID tugas tidak valid.');
    }
    $fullName = trim($fullName);
    if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $fullName)) {
        throw new InvalidArgumentException('Nama repository GitHub tidak valid.');
    }
    $appConfig = fs_github_app_config();
    $instStmt = $pdo->query("SELECT id::text AS id, github_installation_id FROM public.github_app_installations WHERE status = 'active' ORDER BY updated_at DESC");
    $installations = $instStmt ? $instStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($installations as $inst) {
        $tokenInfo = fs_github_create_installation_token((int) $inst['github_installation_id'], $appConfig, $transport);
        $token = $tokenInfo['token'];
        try {
            $repos = fs_github_fetch_installation_repositories($token, $transport);
        } finally {
            unset($token);
        }
        foreach ($repos as $repo) {
            if (!is_array($repo)) {
                continue;
            }
            if (strcasecmp((string) ($repo['full_name'] ?? ''), $fullName) === 0) {
                $repoUuid = fs_github_upsert_repository($pdo, $taskId, (string) $inst['id'], $repo, 'active');
                return [
                    'repository_id' => $repoUuid,
                    'installation_id' => (string) $inst['id'],
                    'github_repository_id' => fs_github_normalize_user_id($repo['id'] ?? null),
                    'owner_github_id' => fs_github_normalize_user_id($repo['owner']['id'] ?? null),
                    'full_name' => (string) $repo['full_name'],
                ];
            }
        }
    }

    throw new RuntimeException('Repository ' . $fullName . ' belum diizinkan pada instalasi GitHub App aktif. Pasang GitHub App dan pilih All repositories atau izinkan repository tersebut terlebih dahulu.');
}

function fs_github_onboarding_summary(PDO $pdo, string $userId): array
{
    $summary = [
        'oauth_verified' => false,
        'has_active_installation' => false,
        'has_all_repositories' => false,
        'repository_selection' => null,
        'installations' => [],
        'is_complete' => false,
    ];
    if (!valid_uuid($userId)) {
        return $summary;
    }

    $accStmt = $pdo->prepare("SELECT github_user_id::text AS github_user_id, github_login FROM public.github_user_accounts WHERE user_id = CAST(:uid AS UUID) AND disconnected_at IS NULL LIMIT 1");
    $accStmt->execute(['uid' => $userId]);
    $account = $accStmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        return $summary;
    }
    $summary['oauth_verified'] = true;

    $instStmt = $pdo->prepare(<<<'SQL'
        SELECT id::text AS id, github_installation_id::text AS github_installation_id,
               account_type, account_github_id::text AS account_github_id, account_login,
               installed_by_user_id::text AS installed_by_user_id, status, permissions
        FROM public.github_app_installations
        WHERE status = 'active'
          AND (
              installed_by_user_id = CAST(:uid AS UUID)
              OR (account_type = 'User' AND account_github_id = CAST(:gid AS BIGINT))
          )
        ORDER BY updated_at DESC
    SQL);
    $instStmt->execute([
        'uid' => $userId,
        'gid' => (string) $account['github_user_id'],
    ]);
    $rows = $instStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $row) {
        $sel = fs_github_installation_selection($row['permissions'] ?? null);
        $summary['installations'][] = [
            'id' => $row['id'],
            'github_installation_id' => $row['github_installation_id'],
            'account_type' => $row['account_type'],
            'account_login' => $row['account_login'],
            'repository_selection' => $sel,
        ];
        if ($sel === 'all') {
            $summary['has_all_repositories'] = true;
        }
    }
    $summary['has_active_installation'] = count($summary['installations']) > 0;
    if ($summary['has_all_repositories']) {
        $summary['repository_selection'] = 'all';
    } elseif ($summary['has_active_installation']) {
        $summary['repository_selection'] = $summary['installations'][0]['repository_selection'] ?? 'selected';
    }
    $summary['is_complete'] = $summary['oauth_verified'] && $summary['has_active_installation'] && $summary['has_all_repositories'];
    return $summary;
}
