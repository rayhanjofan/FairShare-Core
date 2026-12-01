<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}
require_once FS_ROOT . '/includes/bootstrap.php';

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

function fs_github_config(): array
{
    $config = [
        'client_id' => trim(app_env('GITHUB_APP_CLIENT_ID')),
        'client_secret' => trim(app_env('GITHUB_APP_CLIENT_SECRET')),
        'redirect_uri' => trim(app_env('GITHUB_APP_REDIRECT_URI')),
    ];
    $uri = parse_url($config['redirect_uri']);
    $validUri = $uri !== false
        && in_array(strtolower((string) ($uri['scheme'] ?? '')), ['https', 'http'], true)
        && !empty($uri['host'])
        && (strtolower((string) ($uri['scheme'] ?? '')) === 'https'
            || in_array(strtolower((string) ($uri['host'] ?? '')), ['localhost', '127.0.0.1'], true));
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
    callable $identityPersister
): array {
    $callback = fs_github_consume_callback($query, $session, $userId, $now);
    $config = $configLoader();
    $token = $codeExchanger($callback['code'], $callback['verifier'], $config);
    try {
        $identity = $identityFetcher($token);
        $identityPersister($userId, $identity);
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

function fs_github_http_json(string $method, string $url, array $payload, array $headers = [], ?callable $transport = null): array
{
    if ($transport !== null) {
        $response = $transport($method, $url, $payload, $headers);
        if (!is_array($response) || !isset($response['status'], $response['body'])) {
            throw new RuntimeException('Respons GitHub tidak valid.');
        }
        $status = (int) $response['status'];
        $data = is_array($response['body'])
            ? $response['body']
            : json_decode((string) $response['body'], true, 512, JSON_BIGINT_AS_STRING);
    } else {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('HTTP client GitHub tidak tersedia.');
        }
        $requestHeaders = array_merge(['Accept: application/vnd.github+json', 'User-Agent: FairShare'], $headers);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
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
        $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
    }
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException('GitHub API mengembalikan error HTTP ' . $status . '.');
    }
    return $data;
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
            $stmt = $pdo->prepare(<<<'SQL'
            INSERT INTO public.github_user_accounts (user_id, github_user_id, github_login, linked_at, disconnected_at)
            VALUES (CAST(:user_id AS UUID), CAST(:github_user_id AS BIGINT), :github_login, CURRENT_TIMESTAMP, NULL)
            ON CONFLICT (user_id) DO UPDATE
            SET github_login = EXCLUDED.github_login,
                linked_at = CURRENT_TIMESTAMP,
                disconnected_at = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE public.github_user_accounts.github_user_id = EXCLUDED.github_user_id
        SQL);
            $stmt->execute(['user_id' => $uid, 'github_user_id' => $githubId, 'github_login' => $login]);
            return $stmt->rowCount() === 1;
        },
        static function (string $uid, string $login) use ($pdo): void {
            $stmt = $pdo->prepare('UPDATE public.users SET github_username = :login, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:user_id AS UUID)');
            $stmt->execute(['login' => $login, 'user_id' => $uid]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Profil FairShare tidak ditemukan untuk akun aktif.');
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
