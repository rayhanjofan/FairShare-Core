<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE && php_sapi_name() !== 'cli') {
    $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || $forwardedProto === 'https'
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    if ($isHttps && empty($_SERVER['HTTPS'])) {
        $_SERVER['HTTPS'] = 'on';
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/telemetry_validator.php';
require_once __DIR__ . '/contribution_engine.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/validation_v2.php';
require_once __DIR__ . '/shadow_v2_analytics.php';

define('APP_NAME', 'FairShare');
if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__));
}
if (!defined('BASE_PATH')) {
    define('BASE_PATH', FS_ROOT);
}
require_once FS_ROOT . '/config/environment.php';
define('CONFIG_PATH', FS_ROOT . '/config');
define('STORAGE_PATH', FS_ROOT . '/storage');
define('LOGS_PATH', STORAGE_PATH . '/logs');
define('DATA_PATH', BASE_PATH . '/data');

if (!is_dir(LOGS_PATH)) {
    mkdir(LOGS_PATH, 0775, true);
}
if (!is_dir(DATA_PATH)) {
    mkdir(DATA_PATH, 0775, true);
}

/** Keep page-level failures user-friendly; details go to PHP error log, never the browser. */
set_exception_handler(function (Throwable $e): void {
    error_log('FairShare uncaught error: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>FairShare — Gangguan Layanan</title><body style="font:16px system-ui;max-width:680px;margin:10vh auto;padding:24px;color:#172033">'
        . '<h1>Data FairShare belum dapat diakses</h1><p>Periksa koneksi PostgreSQL/Supabase dan konfigurasi <code>data/.env</code>. '
        . 'Jika masalah berlanjut, periksa error log PHP. Detail teknis tidak ditampilkan di browser demi keamanan.</p>'
        . '<p><a href="healthcheck.php">Buka pemeriksaan koneksi</a></p></body></html>';
    exit;
});

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/**
 * Resolve the application's URL base path (e.g. '' at root domain or '/fairshare' if mounted in a subpath).
 */
function fs_app_base_path(?array $server = null): string
{
    $server ??= $_SERVER;
    $root = defined('FS_ROOT') ? str_replace('\\', '/', rtrim((string) FS_ROOT, "\\/")) : str_replace('\\', '/', dirname(__DIR__));
    $scriptFilename = str_replace('\\', '/', (string) ($server['SCRIPT_FILENAME'] ?? ''));
    $scriptName = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? ''));

    if ($scriptFilename !== '' && $scriptName !== '' && str_starts_with(strtolower($scriptFilename), strtolower($root . '/'))) {
        $relativeScript = substr($scriptFilename, strlen($root));
        if ($relativeScript !== false && str_ends_with($scriptName, $relativeScript)) {
            $prefix = substr($scriptName, 0, strlen($scriptName) - strlen($relativeScript));
            return $prefix === '/' ? '' : rtrim((string) $prefix, '/');
        }
    }

    return '';
}

/**
 * Build an absolute root-relative application URL so redirects from nested directories
 * (e.g. /integrations/google/) never resolve relative to the subfolder.
 */
function fs_app_url(string $path, ?array $server = null): string
{
    $normalized = '/' . ltrim($path, '/');
    return fs_app_base_path($server) . $normalized;
}

/**
 * Validate a post-login redirect target, rejecting external URLs, protocol-relative URLs,
 * control characters, auth endpoints, and single-use OAuth callbacks.
 */
function fs_safe_local_redirect_path(?string $candidate, ?array $server = null): ?string
{
    if (!is_string($candidate)) {
        return null;
    }
    $trimmed = trim($candidate);
    if ($trimmed === '' || preg_match('/[\r\n\0]/', $trimmed) === 1) {
        return null;
    }
    if (!str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_contains($trimmed, '\\')) {
        return null;
    }
    $parts = parse_url($trimmed);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path === '' || !str_starts_with($path, '/')) {
        return null;
    }

    $blockedPaths = [
        fs_app_url('/login.php', $server),
        fs_app_url('/logout.php', $server),
        fs_app_url('/register.php', $server),
        fs_app_url('/reset_password.php', $server),
        fs_app_url('/verify_otp.php', $server),
        fs_app_url('/integrations/google/callback.php', $server),
        fs_app_url('/integrations/github/callback.php', $server),
    ];
    if (in_array($path, $blockedPaths, true)) {
        return null;
    }

    return $trimmed;
}

/**
 * Compute the login redirect target and optional safe post-login destination for unauthenticated requests.
 *
 * @return array{login_url: string, post_login_redirect: ?string, is_oauth_callback: bool}
 */
function fs_require_login_redirect_info(?array $server = null): array
{
    $server ??= $_SERVER;
    $requestUri = (string) ($server['REQUEST_URI'] ?? '');
    $requestPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?? '');
    $isOauthCallback = in_array($requestPath, [
        fs_app_url('/integrations/google/callback.php', $server),
        fs_app_url('/integrations/github/callback.php', $server),
    ], true);

    $postLoginRedirect = $isOauthCallback
        ? fs_app_url('/integrations.php', $server)
        : fs_safe_local_redirect_path($requestUri, $server);

    return [
        'login_url' => fs_app_url('/login.php', $server),
        'post_login_redirect' => $postLoginRedirect,
        'is_oauth_callback' => $isOauthCallback,
    ];
}

function read_data(string $file, array $fallback = []): array
{
    $base = basename($file);
    $candidates = [
        LOGS_PATH . '/' . $base,
        STORAGE_PATH . '/' . $base,
        DATA_PATH . '/' . $base,
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $raw = file_get_contents($path);
            $data = json_decode($raw ?: '', true);
            return is_array($data) ? $data : $fallback;
        }
    }
    return $fallback;
}

function write_data(string $file, array $data): bool
{
    $base = basename($file);
    $path = LOGS_PATH . '/' . $base;
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $res = file_put_contents($path, $json . PHP_EOL, LOCK_EX) !== false;
    if (is_dir(DATA_PATH)) {
        @file_put_contents(DATA_PATH . '/' . $base, $json . PHP_EOL, LOCK_EX);
    }
    return $res;
}

/** Shared application configuration accessor; the source is fixed to data/.env. */
function app_env(string $key, string $default = ''): string
{
    return fairshare_env($key, $default);
}

function fairshare_pdo(): ?PDO
{
    if (is_file(CONFIG_PATH . '/db.php')) {
        require_once CONFIG_PATH . '/db.php';
    } else {
        require_once BASE_PATH . '/data/db.php';
    }
    return fairshare_db();
}

function require_db(): PDO
{
    $pdo = fairshare_pdo();
    if (!$pdo) {
        throw new RuntimeException('Database belum dikonfigurasi. Salin data/.env.example menjadi data/.env dan isi kredensial Supabase.');
    }
    return $pdo;
}

function current_user(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        $info = fs_require_login_redirect_info();
        if ($info['post_login_redirect'] !== null && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['post_login_redirect'] = $info['post_login_redirect'];
        }
        if ($info['is_oauth_callback'] && session_status() === PHP_SESSION_ACTIVE) {
            flash('Sesi login Anda telah berakhir. Silakan masuk kembali lalu hubungkan ulang akun pada halaman Koneksi.', 'error');
        }
        redirect($info['login_url']);
    }
    return $user;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verify_csrf(): void
{
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    }
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Local UI audit notes only. Core FairShare entities are stored in PostgreSQL. */
function log_activity(string $title, string $detail, string $type = 'info'): void
{
    $logs = read_data('activity.json', []);
    array_unshift($logs, [
        'id' => bin2hex(random_bytes(5)),
        'title' => $title,
        'detail' => $detail,
        'type' => $type,
        'time' => date('Y-m-d H:i:s'),
        'user' => current_user()['name'] ?? 'Sistem'
    ]);
    write_data('activity.json', array_slice($logs, 0, 500));
}

/**
 * Mengirim notifikasi kepada pengguna tertentu.
 * $category: info, success, warning, task, atau system.
 */
function send_notification(
    string $recipientId,
    string $title,
    string $message,
    string $category = 'info',
    ?string $senderId = null
): void {
    if (!valid_uuid($recipientId)) {
        throw new InvalidArgumentException('ID penerima notifikasi tidak valid.');
    }

    if ($senderId !== null && !valid_uuid($senderId)) {
        throw new InvalidArgumentException('ID pengirim notifikasi tidak valid.');
    }

    $allowedCategories = ['info', 'success', 'warning', 'task', 'system'];
    if (!in_array($category, $allowedCategories, true)) {
        $category = 'info';
    }

    $pdo = require_db();
    $stmt = $pdo->prepare("
        INSERT INTO public.notifications (
            recipient_id,
            sender_id,
            title,
            message,
            category
        ) VALUES (
            CAST(:recipient_id AS UUID),
            CAST(:sender_id AS UUID),
            :title,
            :message,
            :category
        )
    ");

    $stmt->execute([
        'recipient_id' => $recipientId,
        'sender_id' => $senderId,
        'title' => $title,
        'message' => $message,
        'category' => $category
    ]);
}

function valid_uuid(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($value));
}

function is_teacher(?array $user = null): bool
{
    $user = $user ?? current_user();
    return in_array(($user['role'] ?? 'mahasiswa'), ['dosen', 'admin'], true);
}

/**
 * Hasilkan kode undangan unik dan acak untuk kelas atau kelompok (contoh: PBO-A8K29X, TIM-W7D8Q2).
 */
function generate_unique_invite_code(PDO $pdo, string $prefix = 'CLS'): string
{
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $cleanPrefix = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $prefix));
    if (mb_strlen($cleanPrefix) > 4) {
        $cleanPrefix = mb_substr($cleanPrefix, 0, 4);
    }
    if ($cleanPrefix === '') {
        $cleanPrefix = 'FS';
    }

    for ($attempt = 0; $attempt < 100; $attempt++) {
        $random = '';
        for ($i = 0; $i < 6; $i++) {
            $random .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $code = $cleanPrefix . '-' . $random;
        $stmt = $pdo->prepare('SELECT 1 FROM public.groups WHERE UPPER(invite_code) = UPPER(:code) LIMIT 1');
        $stmt->execute(['code' => $code]);
        if (!$stmt->fetch()) {
            return $code;
        }
    }
    throw new RuntimeException('Gagal menghasilkan kode undangan unik.');
}

// ============================================================
// FUNGSI PENGELOLAAN KELAS (group_type = 'class')
// ============================================================

/**
 * Mengambil daftar kelas. Jika $dosenId diberikan, hanya kelas buatan dosen tersebut.
 */
function all_classes(?string $dosenId = null): array
{
    $pdo = require_db();
    $sql = "
        SELECT
            g.id::text AS id,
            g.created_by::text AS created_by,
            g.name,
            g.description,
            g.semester,
            g.academic_year,
            g.duration_weeks,
            g.invite_code,
            g.created_at::text AS created_at,
            g.updated_at::text AS updated_at,
            u.name AS lecturer_name,
            u.email AS lecturer_email,
            (SELECT COUNT(*) FROM public.group_members gm WHERE gm.group_id = g.id) AS student_count,
            (SELECT COUNT(*) FROM public.groups teams WHERE teams.parent_group_id = g.id AND teams.group_type = 'team') AS team_count,
            (SELECT COUNT(*) FROM public.tasks t JOIN public.groups tm ON tm.id = t.group_id WHERE tm.parent_group_id = g.id AND tm.group_type = 'team') AS task_count
        FROM public.groups g
        LEFT JOIN public.users u ON u.id = g.created_by
        WHERE g.group_type = 'class'
    ";
    $params = [];
    if ($dosenId !== null) {
        if (!valid_uuid($dosenId)) {
            return [];
        }
        $sql .= " AND g.created_by = CAST(:dosen_id AS uuid)";
        $params['dosen_id'] = $dosenId;
    }
    $sql .= " ORDER BY g.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Mengambil daftar kelas yang diikuti mahasiswa.
 */
function user_classes(string $userId): array
{
    if (!valid_uuid($userId)) {
        return [];
    }
    $pdo = require_db();
    $stmt = $pdo->prepare("
        SELECT
            g.id::text AS id,
            g.created_by::text AS created_by,
            g.name,
            g.description,
            g.semester,
            g.academic_year,
            g.duration_weeks,
            g.invite_code,
            g.created_at::text AS created_at,
            g.updated_at::text AS updated_at,
            u.name AS lecturer_name,
            u.email AS lecturer_email,
            gm.joined_at::text AS joined_at,
            (SELECT COUNT(*) FROM public.group_members m WHERE m.group_id = g.id) AS student_count,
            (SELECT COUNT(*) FROM public.groups teams WHERE teams.parent_group_id = g.id AND teams.group_type = 'team') AS team_count,
            (SELECT COUNT(*) FROM public.tasks t JOIN public.groups tm ON tm.id = t.group_id WHERE tm.parent_group_id = g.id AND tm.group_type = 'team') AS task_count
        FROM public.groups g
        JOIN public.group_members gm ON gm.group_id = g.id
        LEFT JOIN public.users u ON u.id = g.created_by
        WHERE g.group_type = 'class' AND gm.user_id = CAST(:uid AS uuid)
        ORDER BY g.created_at DESC
    ");
    $stmt->execute(['uid' => $userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Kelas yang dapat dilihat pengguna sesuai rolenya.
 */
function visible_classes(array $user): array
{
    $uid = (string) ($user['id'] ?? '');
    if (is_teacher($user)) {
        return all_classes($uid);
    }
    return user_classes($uid);
}

/**
 * Ambil satu kelas berdasarkan ID UUID.
 */
function class_by_id(string $classId): ?array
{
    if (!valid_uuid($classId)) {
        return null;
    }
    $pdo = require_db();
    $stmt = $pdo->prepare("
        SELECT
            g.id::text AS id,
            g.created_by::text AS created_by,
            g.name,
            g.description,
            g.semester,
            g.academic_year,
            g.duration_weeks,
            g.invite_code,
            g.created_at::text AS created_at,
            g.updated_at::text AS updated_at,
            u.name AS lecturer_name,
            u.email AS lecturer_email,
            (SELECT COUNT(*) FROM public.group_members gm WHERE gm.group_id = g.id) AS student_count,
            (SELECT COUNT(*) FROM public.groups teams WHERE teams.parent_group_id = g.id AND teams.group_type = 'team') AS team_count,
            (SELECT COUNT(*) FROM public.tasks t JOIN public.groups tm ON tm.id = t.group_id WHERE tm.parent_group_id = g.id AND tm.group_type = 'team') AS task_count
        FROM public.groups g
        LEFT JOIN public.users u ON u.id = g.created_by
        WHERE g.id = CAST(:id AS uuid) AND g.group_type = 'class'
        LIMIT 1
    ");
    $stmt->execute(['id' => $classId]);
    $res = $stmt->fetch(PDO::FETCH_ASSOC);
    return $res ?: null;
}

/**
 * Cari kelas berdasarkan kode undangan.
 */
function class_by_invite_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    $pdo = require_db();
    $stmt = $pdo->prepare("
        SELECT
            g.id::text AS id,
            g.created_by::text AS created_by,
            g.name,
            g.description,
            g.semester,
            g.academic_year,
            g.invite_code,
            u.name AS lecturer_name
        FROM public.groups g
        LEFT JOIN public.users u ON u.id = g.created_by
        WHERE UPPER(g.invite_code) = :code AND g.group_type = 'class'
        LIMIT 1
    ");
    $stmt->execute(['code' => $code]);
    $res = $stmt->fetch(PDO::FETCH_ASSOC);
    return $res ?: null;
}

/**
 * Ambil daftar mahasiswa terdaftar di suatu kelas beserta nama kelompoknya (jika sudah ada).
 */
function class_members(string $classId): array
{
    if (!valid_uuid($classId)) {
        return [];
    }
    $pdo = require_db();
    $stmt = $pdo->prepare("
        SELECT
            u.id::text AS user_id,
            u.nim_nip,
            u.name,
            u.email,
            gm.joined_at::text AS joined_at,
            tm.id::text AS team_id,
            tm.name AS team_name,
            tm_member.role_in_group AS role_in_team
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        LEFT JOIN LATERAL (
            SELECT t.id, t.name, m.role_in_group
            FROM public.group_members m
            JOIN public.groups t ON t.id = m.group_id
            WHERE t.parent_group_id = CAST(:class_id AS uuid)
              AND t.group_type = 'team'
              AND m.user_id = u.id
            LIMIT 1
        ) tm_member ON true
        LEFT JOIN public.groups tm ON tm.id = tm_member.id
        WHERE gm.group_id = CAST(:class_id2 AS uuid)
        ORDER BY u.name ASC
    ");
    $stmt->execute(['class_id' => $classId, 'class_id2' => $classId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Ambil daftar kelompok dalam suatu kelas.
 */
function class_teams(string $classId): array
{
    if (!valid_uuid($classId)) {
        return [];
    }
    $all = all_groups();
    return array_values(array_filter($all, fn($g) => ($g['parent_group_id'] ?? '') === $classId));
}

/**
 * Ambil seluruh tugas kelompok dalam suatu kelas.
 */
function class_tasks(string $classId): array
{
    if (!valid_uuid($classId)) {
        return [];
    }
    $pdo = require_db();
    $stmt = $pdo->prepare("
        SELECT
            t.id::text AS id,
            t.group_id::text AS group_id,
            t.assigned_user_id::text AS assigned_user_id,
            t.title,
            t.description,
            t.weight,
            t.status,
            t.target_week,
            t.completed_at::text AS completed_at,
            t.task_type,
            t.due_at::text AS due_at,
            t.assignment_batch_id::text AS assignment_batch_id,
            t.resource_url,
            t.external_resource_id,
            t.resource_title,
            t.sync_status,
            t.last_synced_at::text AS last_synced_at,
            t.sync_error,
            t.created_at::text AS created_at,
            t.updated_at::text AS updated_at,
            g.name AS group_name,
            u.name AS assigned_user_name
        FROM public.tasks t
        JOIN public.groups g ON g.id = t.group_id
        LEFT JOIN public.users u ON u.id = t.assigned_user_id
        WHERE g.parent_group_id = CAST(:class_id AS uuid) AND g.group_type = 'team'
        ORDER BY t.created_at DESC
    ");
    $stmt->execute(['class_id' => $classId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['status_db'] = $r['status'];
        $r['status'] = ui_task_status((string) $r['status']);
        $r['due_date'] = 'Minggu target ' . (int) $r['target_week'];
    }
    unset($r);
    return $rows;
}

// ============================================================
// FUNGSI PENGELOLAAN KELOMPOK (group_type = 'team')
// ============================================================

/**
 * Mengambil semua kelompok (team). Tidak termasuk kelas (class).
 */
function all_groups(): array
{
    $pdo = require_db();
    $rows = $pdo->query("
        SELECT
            g.id::text AS id,
            g.created_by::text AS created_by,
            g.name,
            g.class_name,
            g.duration_weeks,
            g.github_repo_url,
            g.gdocs_file_id,
            g.created_at::text AS created_at,
            g.updated_at::text AS updated_at,
            g.group_type,
            g.parent_group_id::text AS parent_group_id,
            g.invite_code,
            g.description,
            g.semester,
            g.academic_year,
            u.name AS creator_name,
            p.name AS parent_class_name
        FROM public.groups g
        LEFT JOIN public.users u ON u.id = g.created_by
        LEFT JOIN public.groups p ON p.id = g.parent_group_id
        WHERE g.group_type = 'team'
        ORDER BY g.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $byId = [];
    foreach ($rows as $r) {
        $r['course'] = $r['parent_class_name'] ?: ($r['class_name'] ?: 'PBL');
        $r['member_ids'] = [];
        $r['members'] = [];
        $r['project_manager'] = null;
        $byId[strtolower($r['id'])] = $r;
    }
    if (!$byId) {
        return [];
    }

    $memberRows = $pdo->query("
        SELECT
            gm.group_id::text AS group_id,
            gm.user_id::text AS user_id,
            gm.role_in_group,
            gm.peer_approval,
            gm.joined_at::text AS joined_at,
            u.name,
            u.email,
            u.nim_nip
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        JOIN public.groups g ON g.id = gm.group_id
        WHERE g.group_type = 'team'
        ORDER BY CASE WHEN gm.role_in_group = 'ketua' THEN 0 ELSE 1 END, gm.joined_at ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($memberRows as $m) {
        $key = strtolower($m['group_id']);
        if (!isset($byId[$key])) {
            continue;
        }
        $byId[$key]['member_ids'][] = (string) $m['user_id'];
        $memberInfo = [
            'user_id' => (string) $m['user_id'],
            'name' => $m['name'],
            'email' => $m['email'],
            'nim_nip' => $m['nim_nip'] ?? '',
            'role_in_group' => $m['role_in_group'],
            'role' => $m['role_in_group'] === 'ketua' ? 'Project Manager' : 'Anggota',
            'peer_approval' => (bool) $m['peer_approval'],
            'joined_at' => $m['joined_at']
        ];
        $byId[$key]['members'][] = $memberInfo;
        if ($m['role_in_group'] === 'ketua' && $byId[$key]['project_manager'] === null) {
            $byId[$key]['project_manager'] = $memberInfo;
        }
    }
    return array_values($byId);
}

/**
 * Mengambil kelompok yang diikuti oleh mahasiswa.
 */
function user_groups(string $userId): array
{
    $uid = strtolower($userId);
    return array_values(array_filter(all_groups(), function ($g) use ($uid) {
        if (strtolower((string) $g['created_by']) === $uid) {
            return true;
        }
        foreach (($g['member_ids'] ?? []) as $id) {
            if (strtolower((string) $id) === $uid) {
                return true;
            }
        }
        return false;
    }));
}

/**
 * Kelompok yang terlihat oleh pengguna.
 * Jika Dosen: hanya kelompok dari kelas yang dimiliki dosen tersebut.
 * Jika Mahasiswa: hanya kelompok yang diikuti mahasiswa tersebut.
 */
function visible_groups(array $user): array
{
    $uid = strtolower((string) ($user['id'] ?? ''));
    if (is_teacher($user)) {
        // Ambil ID semua kelas buatan dosen ini
        $myClassIds = array_map('strtolower', array_column(all_classes((string) $user['id']), 'id'));
        return array_values(array_filter(all_groups(), function ($g) use ($myClassIds, $uid) {
            $parent = strtolower((string) ($g['parent_group_id'] ?? ''));
            return in_array($parent, $myClassIds, true) || strtolower((string) $g['created_by']) === $uid;
        }));
    }
    return user_groups($uid);
}

function group_invite_code(array $group): string
{
    return (string) ($group['invite_code'] ?? $group['id'] ?? '');
}

/**
 * Memeriksa apakah pengguna memiliki hak mengelola kelompok (Dosen pemilik kelas atau Ketua/PM kelompok).
 */
function can_manage_group(array $group, array $user): bool
{
    $uid = strtolower((string) ($user['id'] ?? ''));
    if (is_teacher($user)) {
        // Dosen pemilik kelas induk atau pembuat kelompok
        $classId = (string) ($group['parent_group_id'] ?? '');
        if ($classId !== '') {
            $parent = class_by_id($classId);
            if ($parent && strtolower((string) $parent['created_by']) === $uid) {
                return true;
            }
        }
        return strtolower((string) ($group['created_by'] ?? '')) === $uid;
    }
    foreach (($group['members'] ?? []) as $m) {
        if (strtolower((string) ($m['user_id'] ?? '')) === $uid && ($m['role_in_group'] ?? '') === 'ketua') {
            return true;
        }
    }
    return false;
}

function group_by_id(string $id): ?array
{
    if (!valid_uuid($id)) {
        return null;
    }
    $key = strtolower($id);
    foreach (all_groups() as $g) {
        if (strtolower((string) $g['id']) === $key) {
            return $g;
        }
    }
    return null;
}

/**
 * Cari kelompok berdasarkan kode undangan.
 */
function team_by_invite_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    foreach (all_groups() as $g) {
        if (strtoupper((string) ($g['invite_code'] ?? '')) === $code) {
            return $g;
        }
    }
    return null;
}

// ============================================================
// FUNGSI TUGAS & TELEMETRY
// ============================================================

function db_task_status(string $label): string
{
    return match ($label) {
        'Belum dikerjakan', 'todo' => 'todo',
        'Dikerjakan', 'in_progress' => 'in_progress',
        'Review', 'review' => 'review',
        'Selesai', 'done' => 'done',
        default => 'todo'
    };
}

function ui_task_status(string $status): string
{
    return match ($status) {
        'todo' => 'Belum dikerjakan',
        'in_progress' => 'Dikerjakan',
        'review' => 'Review',
        'done' => 'Selesai',
        default => $status
    };
}

/**
 * Format label semester kelas agar konsisten antara format lama (Ganjil/Genap) dan numerik (1, 2, 3...).
 */
function fs_format_semester_label(?string $semester): string
{
    $raw = trim((string) $semester);
    if ($raw === '') {
        return 'Semester';
    }
    $lower = strtolower($raw);
    if ($lower === 'ganjil') {
        return 'Semester Ganjil';
    }
    if ($lower === 'genap') {
        return 'Semester Genap';
    }
    if ($lower === 'pendek' || $lower === 'antara') {
        return 'Semester Pendek';
    }
    if (ctype_digit($raw)) {
        return 'Semester ' . $raw;
    }
    if (stripos($raw, 'semester ') === 0) {
        return 'Semester ' . trim(substr($raw, 9));
    }
    return $raw;
}

/**
 * Hitung progres WBS aktual untuk satu kelompok berdasarkan status tugas miliknya.
 * Rumus: completed_tasks / total_tasks * 100.
 */
function fs_compute_team_wbs_progress(array $tasks, string $teamId): array
{
    $teamTasks = array_values(array_filter(
        $tasks,
        static fn(array $tk): bool => strtolower((string) ($tk['group_id'] ?? '')) === strtolower($teamId)
    ));
    $total = count($teamTasks);
    $done = count(array_filter($teamTasks, static fn(array $tk): bool => ($tk['status_db'] ?? '') === 'done'));
    $inProgress = count(array_filter($teamTasks, static fn(array $tk): bool => ($tk['status_db'] ?? '') === 'in_progress'));
    $review = count(array_filter($teamTasks, static fn(array $tk): bool => ($tk['status_db'] ?? '') === 'review'));
    $todo = count(array_filter($teamTasks, static fn(array $tk): bool => ($tk['status_db'] ?? '') === 'todo'));
    $rate = $total > 0 ? (int) round(($done / $total) * 100) : 0;

    return [
        'total'       => $total,
        'done'        => $done,
        'in_progress' => $inProgress,
        'review'      => $review,
        'todo'        => $todo,
        'rate'        => $rate,
    ];
}

/**
 * Hitung seluruh dependency turunan dari suatu kelas sebelum penghapusan.
 */
function fs_get_class_dependencies(PDO $pdo, string $classId): array
{
    if (!valid_uuid($classId)) {
        return [
            'student_count'     => 0,
            'team_count'        => 0,
            'task_count'        => 0,
            'telemetry_count'   => 0,
            'integration_count' => 0,
        ];
    }

    $stmt = $pdo->prepare("
        SELECT
            (SELECT COUNT(*) FROM public.group_members gm WHERE gm.group_id = CAST(:cid1 AS uuid)) AS student_count,
            (SELECT COUNT(*) FROM public.groups tm WHERE tm.parent_group_id = CAST(:cid2 AS uuid) AND tm.group_type = 'team') AS team_count,
            (SELECT COUNT(*) FROM public.tasks t LEFT JOIN public.groups tm ON tm.id = t.group_id WHERE t.group_id = CAST(:cid3 AS uuid) OR tm.parent_group_id = CAST(:cid4 AS uuid)) AS task_count,
            (SELECT COUNT(*) FROM public.telemetry_logs tl LEFT JOIN public.groups tm ON tm.id = tl.group_id WHERE tl.group_id = CAST(:cid5 AS uuid) OR tm.parent_group_id = CAST(:cid6 AS uuid)) AS telemetry_count,
            (SELECT COUNT(*) FROM public.groups g WHERE (g.id = CAST(:cid7 AS uuid) OR g.parent_group_id = CAST(:cid8 AS uuid)) AND (NULLIF(TRIM(COALESCE(g.github_repo_url, '')), '') IS NOT NULL OR NULLIF(TRIM(COALESCE(g.gdocs_file_id, '')), '') IS NOT NULL)) AS integration_count
    ");
    $stmt->execute([
        'cid1' => $classId,
        'cid2' => $classId,
        'cid3' => $classId,
        'cid4' => $classId,
        'cid5' => $classId,
        'cid6' => $classId,
        'cid7' => $classId,
        'cid8' => $classId,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'student_count'     => (int) ($row['student_count'] ?? 0),
        'team_count'        => (int) ($row['team_count'] ?? 0),
        'task_count'        => (int) ($row['task_count'] ?? 0),
        'telemetry_count'   => (int) ($row['telemetry_count'] ?? 0),
        'integration_count' => (int) ($row['integration_count'] ?? 0),
    ];
}

/**
 * Mekanisme konsisten bagi mahasiswa untuk keluar dari kelas yang diikutinya.
 * Tidak menghapus telemetry historis, WEI, maupun akun mahasiswa.
 *
 * @return array{ok:bool, status:int, message:string, class_name?:string}
 */
function fs_leave_class(PDO $pdo, array $user, string $classId): array
{
    if (is_teacher($user)) {
        return ['ok' => false, 'status' => 403, 'message' => 'Hanya mahasiswa yang dapat keluar dari kelas.'];
    }
    if (!valid_uuid($classId)) {
        return ['ok' => false, 'status' => 400, 'message' => 'ID kelas tidak valid.'];
    }

    $userId = (string) ($user['id'] ?? '');
    if (!valid_uuid($userId)) {
        return ['ok' => false, 'status' => 403, 'message' => 'Identitas pengguna tidak valid.'];
    }

    $startedTx = !$pdo->inTransaction();
    try {
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        $classStmt = $pdo->prepare("
            SELECT id::text AS id, name
            FROM public.groups
            WHERE id = CAST(:cid AS uuid) AND group_type = 'class'
            LIMIT 1
        ");
        $classStmt->execute(['cid' => $classId]);
        $classRow = $classStmt->fetch(PDO::FETCH_ASSOC);
        if (!$classRow) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 404, 'message' => 'Kelas tidak ditemukan.'];
        }

        $memberStmt = $pdo->prepare("
            SELECT id::text AS id
            FROM public.group_members
            WHERE group_id = CAST(:cid AS uuid) AND user_id = CAST(:uid AS uuid)
            LIMIT 1
            FOR UPDATE
        ");
        $memberStmt->execute(['cid' => $classId, 'uid' => $userId]);
        if (!$memberStmt->fetch()) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 403, 'message' => 'Kamu tidak terdaftar sebagai anggota kelas ini.'];
        }

        // Cegah orphan team membership: periksa keanggotaan kelompok di kelas ini
        $teamStmt = $pdo->prepare("
            SELECT tm.name, gm.role_in_group
            FROM public.group_members gm
            JOIN public.groups tm ON tm.id = gm.group_id
            WHERE tm.parent_group_id = CAST(:cid AS uuid)
              AND tm.group_type = 'team'
              AND gm.user_id = CAST(:uid AS uuid)
            LIMIT 1
        ");
        $teamStmt->execute(['cid' => $classId, 'uid' => $userId]);
        $teamRow = $teamStmt->fetch(PDO::FETCH_ASSOC);

        if ($teamRow) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $teamName = (string) ($teamRow['name'] ?? 'kelompok');
            if (($teamRow['role_in_group'] ?? '') === 'ketua') {
                return [
                    'ok' => false,
                    'status' => 409,
                    'message' => "Kamu masih menjadi Project Manager (ketua) di kelompok \"$teamName\". Minta dosen pengampu mengalihkan peran Project Manager terlebih dahulu sebelum keluar dari kelas.",
                ];
            }
            return [
                'ok' => false,
                'status' => 409,
                'message' => "Kamu masih tergabung dalam kelompok \"$teamName\" di kelas ini. Selesaikan/keluar dari keanggotaan kelompok terlebih dahulu sebelum keluar dari kelas.",
            ];
        }

        $delStmt = $pdo->prepare("
            DELETE FROM public.group_members
            WHERE group_id = CAST(:cid AS uuid) AND user_id = CAST(:uid AS uuid)
        ");
        $delStmt->execute(['cid' => $classId, 'uid' => $userId]);

        if ($delStmt->rowCount() < 1) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 409, 'message' => 'Keanggotaan kelas sudah tidak aktif.'];
        }

        if ($startedTx) {
            $pdo->commit();
        }

        $className = (string) $classRow['name'];
        log_activity('Keluar dari kelas', "Keluar dari kelas $className", 'warning');
        return [
            'ok'         => true,
            'status'     => 200,
            'message'    => 'Kamu telah keluar dari kelas ' . $className . '.',
            'class_name' => $className,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('FairShare fs_leave_class error: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'message' => 'Gagal memproses keluar kelas: ' . $e->getMessage()];
    }
}

/**
 * Mekanisme konsisten bagi dosen pemilik untuk menghapus kelas kosong (tanpa data turunan).
 * Memblokir penghapusan jika masih ada mahasiswa, kelompok, tugas, telemetry, atau integrasi.
 *
 * @return array{ok:bool, status:int, message:string, class_name?:string}
 */
function fs_delete_empty_class(PDO $pdo, array $user, string $classId, string $confirmName): array
{
    if (!is_teacher($user)) {
        return ['ok' => false, 'status' => 403, 'message' => 'Hanya dosen pemilik kelas yang dapat menghapus kelas.'];
    }
    if (!valid_uuid($classId)) {
        return ['ok' => false, 'status' => 400, 'message' => 'ID kelas tidak valid.'];
    }

    $userId = (string) ($user['id'] ?? '');
    if (!valid_uuid($userId)) {
        return ['ok' => false, 'status' => 403, 'message' => 'Identitas pengguna tidak valid.'];
    }

    $startedTx = !$pdo->inTransaction();
    try {
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        $classStmt = $pdo->prepare("
            SELECT id::text AS id, name, created_by::text AS created_by, invite_code
            FROM public.groups
            WHERE id = CAST(:cid AS uuid) AND group_type = 'class'
            LIMIT 1
            FOR UPDATE
        ");
        $classStmt->execute(['cid' => $classId]);
        $classRow = $classStmt->fetch(PDO::FETCH_ASSOC);

        if (!$classRow) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 404, 'message' => 'Kelas tidak ditemukan.'];
        }

        if (strtolower((string) $classRow['created_by']) !== strtolower($userId)) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 403, 'message' => 'Akses ditolak: kamu bukan dosen pemilik kelas ini.'];
        }

        $className = (string) $classRow['name'];
        if (trim($confirmName) !== trim($className)) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 422, 'message' => 'Konfirmasi nama kelas tidak cocok. Ketik nama kelas persis seperti yang ditampilkan.'];
        }

        $deps = fs_get_class_dependencies($pdo, $classId);
        $blockers = [];
        if ($deps['student_count'] > 0) {
            $blockers[] = $deps['student_count'] . ' mahasiswa';
        }
        if ($deps['team_count'] > 0) {
            $blockers[] = $deps['team_count'] . ' kelompok';
        }
        if ($deps['task_count'] > 0) {
            $blockers[] = $deps['task_count'] . ' tugas WBS';
        }
        if ($deps['telemetry_count'] > 0) {
            $blockers[] = $deps['telemetry_count'] . ' log telemetri';
        }
        if ($deps['integration_count'] > 0) {
            $blockers[] = $deps['integration_count'] . ' integrasi terhubung';
        }

        if ($blockers !== []) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'ok' => false,
                'status' => 409,
                'message' => 'Kelas tidak dapat dihapus karena masih memiliki data turunan (' . implode(', ', $blockers) . '). Data aktivitas dan kontribusi historis harus tetap terjaga.',
            ];
        }

        $delStmt = $pdo->prepare("
            DELETE FROM public.groups
            WHERE id = CAST(:cid AS uuid)
              AND group_type = 'class'
              AND created_by = CAST(:uid AS uuid)
        ");
        $delStmt->execute(['cid' => $classId, 'uid' => $userId]);

        if ($delStmt->rowCount() < 1) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'status' => 409, 'message' => 'Kelas gagal dihapus atau sudah dihapus sebelumnya.'];
        }

        if ($startedTx) {
            $pdo->commit();
        }

        log_activity('Kelas dihapus', "Kelas $className ({$classRow['invite_code']}) dihapus", 'warning');
        return [
            'ok'         => true,
            'status'     => 200,
            'message'    => 'Kelas ' . $className . ' berhasil dihapus.',
            'class_name' => $className,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('FairShare fs_delete_empty_class error: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'message' => 'Gagal menghapus kelas: ' . $e->getMessage()];
    }
}

/**
 * Daftar deskripsi 5 status filter WBS.
 * Saat $filterStatus kosong ('Semua'), mengembalikan seluruh 5 deskripsi.
 * Saat satu status dipilih, mengembalikan hanya deskripsi status tersebut.
 *
 * @return array<string, array{key:string, label:string, desc:string}>
 */
function fs_wbs_status_descriptions(string $filterStatus = ''): array
{
    $all = [
        'Semua' => [
            'key'   => 'all',
            'label' => 'Semua',
            'desc'  => 'Menampilkan seluruh tugas WBS dari semua tahapan pengerjaan kelompok.',
        ],
        'Belum dikerjakan' => [
            'key'   => 'todo',
            'label' => 'Belum dikerjakan',
            'desc'  => 'Tugas sudah direncanakan pada WBS dan menunggu untuk mulai dikerjakan.',
        ],
        'Dikerjakan' => [
            'key'   => 'doing',
            'label' => 'Dikerjakan',
            'desc'  => 'Tugas sedang aktif dikerjakan oleh anggota kelompok.',
        ],
        'Review' => [
            'key'   => 'review',
            'label' => 'Review',
            'desc'  => 'Hasil pengerjaan telah disiapkan dan sedang ditinjau tim atau dosen.',
        ],
        'Selesai' => [
            'key'   => 'done',
            'label' => 'Selesai',
            'desc'  => 'Tugas telah tuntas dan memenuhi target WBS kelompok.',
        ],
    ];

    $selected = trim($filterStatus);
    if ($selected !== '' && isset($all[$selected])) {
        return [$selected => $all[$selected]];
    }
    return $all;
}

/**
 * Filter daftar tugas WBS secara konsisten menggunakan kombinasi status, pencarian, kelas, kelompok, resource, dan target minggu.
 *
 * @param array<int, array<string, mixed>> $tasks
 * @param array<string, mixed> $criteria
 * @return array<int, array<string, mixed>>
 */
function fs_filter_wbs_tasks(array $tasks, array $criteria): array
{
    $status = trim((string) ($criteria['status'] ?? ''));
    $query = mb_strtolower(trim((string) ($criteria['q'] ?? '')));
    $classId = strtolower(trim((string) ($criteria['class_id'] ?? '')));
    $groupId = strtolower(trim((string) ($criteria['group'] ?? '')));
    $taskType = strtolower(trim((string) ($criteria['task_type'] ?? '')));
    $week = isset($criteria['week']) && $criteria['week'] !== '' ? (int) $criteria['week'] : 0;

    return array_values(array_filter($tasks, static function (array $t) use ($status, $query, $classId, $groupId, $taskType, $week): bool {
        if ($status !== '' && ($t['status'] ?? '') !== $status) {
            return false;
        }
        if ($classId !== '' && strtolower((string) ($t['class_id'] ?? '')) !== $classId) {
            return false;
        }
        if ($groupId !== '' && strtolower((string) ($t['group_id'] ?? '')) !== $groupId) {
            return false;
        }
        if ($taskType !== '' && strtolower((string) ($t['task_type'] ?? 'manual')) !== $taskType) {
            return false;
        }
        if ($week > 0 && (int) ($t['target_week'] ?? 0) !== $week) {
            return false;
        }
        if ($query !== '') {
            $haystack = mb_strtolower(
                (string) ($t['title'] ?? '') . ' ' .
                (string) ($t['description'] ?? '') . ' ' .
                (string) ($t['group_name'] ?? '') . ' ' .
                (string) ($t['class_name'] ?? '')
            );
            if (!str_contains($haystack, $query)) {
                return false;
            }
        }
        return true;
    }));
}

/**
 * Hitung ringkasan KPI & distribusi kontributor khusus mode Shadow V2 dari daftar event V2.
 * Tidak pernah mencampur nilai WEI V1 (filtered_delta).
 *
 * @param array<int, array<string, mixed>> $v2Events
 * @return array<string, mixed>
 */
function fs_compute_v2_task_summary(array $v2Events): array
{
    $counts = ['valid' => 0, 'consolidated' => 0, 'rejected' => 0, 'pending' => 0, 'legacy' => 0];
    $unattributed = 0;
    $totalWeight = 0.0;
    $byMember = [];

    foreach ($v2Events as $ev) {
        $st = strtolower(trim((string) ($ev['v2_status'] ?? 'legacy')));
        if (isset($counts[$st])) {
            $counts[$st]++;
        } else {
            $counts['legacy']++;
        }
        if (!empty($ev['is_unattributed'])) {
            $unattributed++;
        }
        if ($st === 'valid') {
            $w = (float) ($ev['v2_weight'] ?? 0.0);
            $totalWeight += $w;
            $key = !empty($ev['is_unattributed'])
                ? '__unattributed__'
                : strtolower(trim((string) ($ev['user_id'] ?? $ev['contributor_name'] ?? 'unknown')));
            if (!isset($byMember[$key])) {
                $byMember[$key] = [
                    'name'         => (string) ($ev['contributor_name'] ?? 'Anggota'),
                    'valid_events' => 0,
                    'total_weight' => 0.0,
                    'share_pct'    => 0.0,
                ];
            }
            $byMember[$key]['valid_events']++;
            $byMember[$key]['total_weight'] += $w;
        }
    }

    foreach ($byMember as &$m) {
        $m['share_pct'] = $totalWeight > 0.0 ? round(($m['total_weight'] / $totalWeight) * 100.0, 1) : 0.0;
    }
    unset($m);

    usort($byMember, static fn(array $a, array $b): int => $b['total_weight'] <=> $a['total_weight']);

    return [
        'total_events' => count($v2Events),
        'counts'       => $counts,
        'unattributed' => $unattributed,
        'total_weight' => round($totalWeight, 4),
        'members'      => $byMember,
    ];
}

function all_tasks(): array
{
    $sql = "
        SELECT
            t.id::text AS id,
            t.group_id::text AS group_id,
            t.assigned_user_id::text AS assigned_user_id,
            t.title,
            t.description,
            t.weight,
            t.status,
            t.target_week,
            t.completed_at::text AS completed_at,
            t.created_at::text AS created_at,
            t.updated_at::text AS updated_at,
            g.name AS group_name,
            g.parent_group_id::text AS parent_group_id,
            u.name AS assigned_user_name
        FROM public.tasks t
        JOIN public.groups g ON g.id = t.group_id
        LEFT JOIN public.users u ON u.id = t.assigned_user_id
        WHERE g.group_type = 'team'
        ORDER BY t.created_at DESC
    ";
    $rows = require_db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['status_db'] = $r['status'];
        $r['status'] = ui_task_status((string) $r['status']);
        $r['due_date'] = 'Minggu target ' . (int) $r['target_week'];
    }
    unset($r);
    return $rows;
}

function user_tasks(string $userId): array
{
    $groupIds = array_column(user_groups($userId), 'id');
    return array_values(array_filter(all_tasks(), fn($t) => in_array((string) ($t['group_id'] ?? ''), $groupIds, true)));
}

function all_telemetry(?string $userId = null, ?array $groupIds = null): array
{
    $sql = "
        SELECT
            tl.id::text AS id,
            tl.task_id::text AS task_id,
            tl.group_id::text AS group_id,
            tl.user_id::text AS user_id,
            tl.source,
            COALESCE(
                NULLIF(tl.metadata->>'event_type',''),
                NULLIF(tl.metadata->>'title',''),
                CASE WHEN tl.source='github' THEN 'Aktivitas GitHub' WHEN tl.source='gdocs' THEN 'Aktivitas Google Docs' ELSE 'Aktivitas' END
            ) AS event_type,
            tl.external_id,
            tl.raw_delta,
            tl.filtered_delta,
            tl.activity_timestamp::text AS activity_timestamp,
            tl.created_at::text AS created_at,
            tl.metadata,
            u.name AS user_name,
            g.name AS group_name
        FROM public.telemetry_logs tl
        LEFT JOIN public.users u ON u.id = tl.user_id
        JOIN public.groups g ON g.id = tl.group_id
        WHERE g.group_type = 'team'
        ORDER BY tl.activity_timestamp DESC
    ";
    $rows = require_db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if ($userId !== null && strtolower((string) $r['user_id']) !== strtolower($userId)) {
            continue;
        }
        if ($groupIds !== null && !in_array((string) $r['group_id'], $groupIds, true)) {
            continue;
        }
        $metadata = $r['metadata'];
        if (is_string($metadata)) {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($metadata)) {
            $metadata = [];
        }
        $date = fs_format_utc_to_jakarta((string) $r['activity_timestamp'], 'Y-m-d', '');
        if ($date === '') {
            $date = substr((string) $r['activity_timestamp'], 0, 10);
        }
        $valStatus = strtolower(trim((string) ($metadata['validation_status'] ?? '')));
        $entryMode = (string) ($metadata['entry_mode'] ?? '');
        $valReason = $metadata['validation_reason'] ?? null;

        if ($entryMode === 'manual_test') {
            $status = 'Catatan manual (belum diverifikasi)';
        } elseif ($valStatus === 'valid' || $valStatus === 'terverifikasi') {
            $status = 'Valid (Terverifikasi)';
        } elseif ($valStatus === 'rejected') {
            $status = 'Ditolak: ' . fs_validation_reason_text($valReason);
        } elseif ($valStatus === 'pending' || $valStatus === 'menunggu kalibrasi bobot') {
            $status = 'Menunggu Validasi';
        } elseif ($valStatus === 'duplicate') {
            $status = 'Duplikat (Ditolak)';
        } elseif ($valStatus === 'unattributed') {
            $status = 'Aktor Belum Teridentifikasi';
        } else {
            $status = $metadata['validation_status'] ?? 'Tercatat';
        }

        $r['metadata'] = $metadata;
        $r['title'] = $r['event_type'];
        $r['date'] = $date;
        $r['raw_delta'] = (float) $r['raw_delta'];
        $r['filtered_delta'] = (float) $r['filtered_delta'];
        $r['points'] = (float) $r['filtered_delta'];
        $r['status'] = $status;
        $r['validation_status'] = $valStatus !== '' ? $valStatus : ($r['filtered_delta'] > 0 ? 'valid' : 'pending');
        $r['validation_reason'] = $valReason;
        $r['is_valid'] = in_array($valStatus, ['valid', 'terverifikasi'], true) && $r['filtered_delta'] > 0;
        $r['user'] = $r['user_name'] ?? 'Tidak diketahui';
        $r['detail'] = $metadata['description'] ?? '';
        $out[] = $r;
    }
    return $out;
}

function score_for_user(string $userId, ?string $groupId = null): float
{
    if (!valid_uuid($userId)) {
        return 0.0;
    }

    if ($groupId !== null && valid_uuid($groupId)) {
        $wei = fs_calculate_group_wei($groupId);
        if ($wei['has_sufficient_data'] && isset($wei['members'][$userId])) {
            $memberWei = $wei['members'][$userId]['wei_percent'];
            return $memberWei !== null ? round((float) $memberWei, 1) : 0.0;
        }
        return 0.0;
    }

    $overview = fs_member_wei_overview($userId);
    return round((float) ($overview['overall_wei'] ?? 0.0), 1);
}

// ============================================================
// STATUS INTEGRASI API (GOOGLE / GITHUB / DLL)
// ============================================================

/**
 * Memvalidasi apakah rekaman user_integrations memenuhi syarat koneksi API aktif.
 *
 * @param array $integ Baris dari public.user_integrations
 * @param int|null $now Timestamp acuan waktu saat ini (opsional, default: time())
 * @return bool
 */
function fs_is_integration_active(array $integ, ?int $now = null): bool
{
    $now = $now ?? time();
    $provider = strtolower(trim((string) ($integ['provider'] ?? '')));
    $accessToken = trim((string) ($integ['access_token_encrypted'] ?? ''));
    $refreshToken = trim((string) ($integ['refresh_token_encrypted'] ?? ''));
    $tokenExpiresAt = trim((string) ($integ['token_expires_at'] ?? ''));
    $scopes = (string) ($integ['scopes'] ?? '');

    // Token akses tidak boleh kosong
    if ($accessToken === '') {
        return false;
    }

    // Evaluasi kedaluwarsa token:
    // Jika token sudah kedaluwarsa, wajib memiliki refresh token agar dapat diperbarui/tetap terhubung.
    // Jika kedaluwarsa tanpa refresh token, koneksi dianggap tidak aktif.
    if ($tokenExpiresAt !== '') {
        $expiresTs = strtotime($tokenExpiresAt . (str_ends_with($tokenExpiresAt, 'Z') ? '' : ' UTC'));
        if ($expiresTs !== false && $expiresTs <= $now) {
            if ($refreshToken === '') {
                return false;
            }
        }
    }

    // Provider Google: wajib memiliki token_status active dan scope drive.activity
    if ($provider === 'google') {
        $tokenStatus = strtolower(trim((string) ($integ['token_status'] ?? 'active')));
        if ($tokenStatus !== '' && $tokenStatus !== 'active') {
            return false;
        }
        if (!function_exists('fs_google_has_activity_scope')) {
            $googleServicePath = dirname(__DIR__) . '/integrations/google/google_service.php';
            if (file_exists($googleServicePath)) {
                require_once $googleServicePath;
            }
        }
        if (function_exists('fs_google_has_activity_scope')) {
            return fs_google_has_activity_scope($scopes);
        }
        return (strpos($scopes, 'drive.activity.readonly') !== false || strpos($scopes, 'drive.activity') !== false);
    }

    // GitHub: aktif hanya bila konfigurasi GitHub App & webhook lengkap serta instalasi + akun terverifikasi.
    if ($provider === 'github') {
        $githubServicePath = dirname(__DIR__) . '/integrations/github/github_service.php';
        if (file_exists($githubServicePath)) {
            require_once $githubServicePath;
        }
        $appReady = function_exists('fs_github_app_configured') && fs_github_app_configured();
        $webhookReady = function_exists('fs_github_webhook_configured') && fs_github_webhook_configured();
        return $appReady
            && $webhookReady
            && !empty($integ['account_linked'])
            && !empty($integ['app_installed']);
    }

    return false;
}

/**
 * Menghasilkan ringkasan status sumber API terhubung untuk kartu indikator pada audit.php.
 *
 * @param array $user Data pengguna login
 * @param PDO|null $pdo Instance PDO opsional
 * @param int|null $now Timestamp waktu acuan opsional (default: time())
 * @return array{
 *     active_provider_count: int,
 *     connected_account_count: int,
 *     providers: array<string>,
 *     stat_number_html: string,
 *     foot_text: string,
 *     card_tooltip: string,
 *     details_by_provider: array<string, int>
 * }
 */
function fs_get_api_integrations_summary(array $user, ?PDO $pdo = null, ?int $now = null): array
{
    $userId = (string) ($user['id'] ?? '');
    $teacher = is_teacher($user);
    $tooltip = $teacher
        ? 'Integrasi dari mahasiswa pada kelas yang Anda kelola.'
        : 'Integrasi API yang terhubung pada akun Anda.';

    if (!valid_uuid($userId)) {
        return [
            'active_provider_count' => 0,
            'connected_account_count' => 0,
            'providers' => [],
            'stat_number_html' => '0<small> aktif</small>',
            'foot_text' => 'Belum ada sumber API yang terhubung.',
            'card_tooltip' => $tooltip,
            'details_by_provider' => [],
        ];
    }

    $pdo = $pdo ?? require_db();
    $hasTokenStatusCol = false;
    try {
        $colStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_integrations' AND column_name = 'token_status'");
        $hasTokenStatusCol = $colStmt !== false && (int) $colStmt->fetchColumn() === 1;
    } catch (Throwable) {
        $hasTokenStatusCol = false;
    }
    $tokenStatusSelect = $hasTokenStatusCol ? ",\n                ui.token_status" : '';

    if ($teacher) {
        $stmt = $pdo->prepare("
            SELECT
                ui.user_id::text AS user_id,
                ui.provider,
                ui.provider_email,
                ui.access_token_encrypted,
                ui.refresh_token_encrypted,
                ui.token_expires_at::text AS token_expires_at,
                ui.scopes" . $tokenStatusSelect . "
            FROM public.user_integrations ui
            WHERE ui.user_id IN (
                SELECT DISTINCT gm.user_id
                FROM public.group_members gm
                JOIN public.groups g ON g.id = gm.group_id
                JOIN public.users u ON u.id = gm.user_id
                WHERE u.role = 'mahasiswa'
                  AND (
                    (g.group_type = 'class' AND g.created_by = CAST(:dosen_id AS uuid))
                    OR (g.group_type = 'team' AND (
                        g.created_by = CAST(:dosen_id AS uuid)
                        OR g.parent_group_id IN (
                            SELECT p.id FROM public.groups p WHERE p.group_type = 'class' AND p.created_by = CAST(:dosen_id AS uuid)
                        )
                    ))
                  )
            )
        ");
        $stmt->execute(['dosen_id' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->prepare("
            SELECT
                ui.user_id::text AS user_id,
                ui.provider,
                ui.provider_email,
                ui.access_token_encrypted,
                ui.refresh_token_encrypted,
                ui.token_expires_at::text AS token_expires_at,
                ui.scopes" . $tokenStatusSelect . "
            FROM public.user_integrations ui
            WHERE ui.user_id = CAST(:user_id AS uuid)
        ");
        $stmt->execute(['user_id' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $activeProviders = [];
    $detailsByProvider = [];
    $activeAccountUserIds = [];

    foreach ($rows as $row) {
        if (!fs_is_integration_active($row, $now)) {
            continue;
        }
        $prov = strtolower(trim((string) ($row['provider'] ?? '')));
        if (!in_array($prov, $activeProviders, true)) {
            $activeProviders[] = $prov;
        }
        $detailsByProvider[$prov] = ($detailsByProvider[$prov] ?? 0) + 1;
        $activeAccountUserIds[$row['user_id']] = true;
    }

    $providerCount = count($activeProviders);
    $connectedAccountCount = count($activeAccountUserIds);

    // Format nama tampilan provider
    $providerLabels = [];
    foreach ($activeProviders as $p) {
        if ($p === 'google') {
            $providerLabels[] = 'Google Drive Activity API';
        } else {
            $providerLabels[] = ucfirst($p) . ' API';
        }
    }

    if ($providerCount === 0) {
        $footText = 'Belum ada sumber API yang terhubung.';
    } else {
        if ($teacher) {
            $footText = implode(', ', $providerLabels) . ' terhubung (' . $connectedAccountCount . ' akun terhubung).';
        } else {
            $footText = implode(', ', $providerLabels) . ' terhubung.';
        }
    }

    return [
        'active_provider_count' => $providerCount,
        'connected_account_count' => $connectedAccountCount,
        'providers' => $activeProviders,
        'stat_number_html' => $providerCount . '<small> aktif</small>',
        'foot_text' => $footText,
        'card_tooltip' => $tooltip,
        'details_by_provider' => $detailsByProvider,
    ];
}

// ============================================================
// TAMPILAN / LAYOUT
// ============================================================

function fs_sidebar_icon_svg(string $name): string
{
    $attrs = 'viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'layout-dashboard' => '<svg ' . $attrs . '><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        'school' => '<svg ' . $attrs . '><path d="M14 22v-4a2 2 0 1 0-4 0v4"/><path d="m18 10 4 2v8a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-8l4-2"/><path d="M18 5v17"/><path d="m4 6 8-4 8 4"/><path d="M6 5v17"/><circle cx="12" cy="9" r="2"/></svg>',
        'users' => '<svg ' . $attrs . '><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'clipboard-list' => '<svg ' . $attrs . '><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/></svg>',
        'chart-no-axes-combined' => '<svg ' . $attrs . '><path d="M12 16v5"/><path d="M16 14v7"/><path d="M20 10v11"/><path d="m22 3-8.646 8.646a.5.5 0 0 1-.708 0L9.354 8.354a.5.5 0 0 0-.707 0L2 15"/><path d="M4 18v3"/><path d="M8 14v7"/></svg>',
        'shield-check' => '<svg ' . $attrs . '><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
}

function layout_start(string $title, string $active = 'dashboard'): void
{
    $user = require_login();
    $flash = take_flash();
    $teacher = is_teacher($user);

    if ($teacher) {
        $workspaceNav = [
            'dashboard' => [fs_sidebar_icon_svg('layout-dashboard'), 'Dashboard', 'dashboard.php'],
            'classes'   => [fs_sidebar_icon_svg('school'), 'Kelas Saya', 'classes.php'],
            'teams'     => [fs_sidebar_icon_svg('users'), 'Tim & Kelompok', 'teams.php'],
            'tasks'     => [fs_sidebar_icon_svg('clipboard-list'), 'WBS & Tugas', 'tasks.php'],
        ];
        $secondaryCaption = 'MONITORING';
        $secondaryNav = [
            'monitoring' => [fs_sidebar_icon_svg('shield-check'), 'Monitoring & Audit', 'classroom.php'],
        ];
    } else {
        $workspaceNav = [
            'dashboard'     => [fs_sidebar_icon_svg('layout-dashboard'), 'Dashboard', 'dashboard.php'],
            'classes'       => [fs_sidebar_icon_svg('school'), 'Kelas Saya', 'classes.php'],
            'teams'         => [fs_sidebar_icon_svg('users'), 'Tim & Kelompok', 'teams.php'],
            'tasks'         => [fs_sidebar_icon_svg('clipboard-list'), 'WBS & Tugas', 'tasks.php'],
            'contributions' => [fs_sidebar_icon_svg('chart-no-axes-combined'), 'Kontribusi Saya', 'contributions.php'],
        ];
        $secondaryCaption = 'ANALISIS';
        $secondaryNav = [
            'audit' => [fs_sidebar_icon_svg('shield-check'), 'Audit & Kontribusi', 'audit.php'],
        ];
    }

    $isItemActive = static function (string $key) use ($active, $teacher): bool {
        if ($active === $key) {
            return true;
        }
        if ($teacher && $key === 'monitoring' && in_array($active, ['classroom', 'audit', 'reports', 'monitoring'], true)) {
            return true;
        }
        return false;
    };

    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . ' · FairShare</title><script>(function(){try{var t=localStorage.getItem("fairshare-theme");if(t)document.documentElement.dataset.theme=t;}catch(e){}})();</script><link rel="stylesheet" href="assets/style.css?v=22"><script defer src="assets/app.js?v=18"></script></head><body>';
    echo '<aside class="sidebar" id="sidebar"><a class="brand" href="dashboard.php"><span class="brand-mark brand-logo"><img src="assets/fairshare-logo.svg" alt=""></span><span>FairShare<small>COLLABORATION INTELLIGENCE</small></span></a><div class="nav-caption">WORKSPACE</div><nav class="nav">';
    foreach ($workspaceNav as $key => $item) {
        $activeClass = $isItemActive($key) ? 'active' : '';
        echo '<a class="' . $activeClass . '" href="' . $item[2] . '"><span class="nav-icon">' . $item[0] . '</span><span>' . $item[1] . '</span>' . ($activeClass !== '' ? '<i></i>' : '') . '</a>';
    }
    echo '</nav>';
    if (!empty($secondaryNav)) {
        echo '<div class="nav-caption" style="margin-top:16px;">' . e($secondaryCaption) . '</div><nav class="nav">';
        foreach ($secondaryNav as $key => $item) {
            $activeClass = $isItemActive($key) ? 'active' : '';
            echo '<a class="' . $activeClass . '" href="' . $item[2] . '"><span class="nav-icon">' . $item[0] . '</span><span>' . $item[1] . '</span>' . ($activeClass !== '' ? '<i></i>' : '') . '</a>';
        }
        echo '</nav>';
    }
    echo '<div class="sidebar-bottom"><div class="workspace-card"><span class="workspace-icon">✦</span><div><b>FairShare Academic</b><small>' . ($teacher ? 'Portal Dosen' : 'Portal Mahasiswa') . '</small></div><span class="online-dot"></span></div></div></aside>';
    echo '<div class="app-shell"><header class="topbar"><div class="topbar-left"><button class="mobile-menu" data-menu-toggle aria-label="Buka menu">☰</button><div><div class="breadcrumb">FAIRSHARE <span>/</span> ' . e(strtoupper($title)) . '</div><div class="topbar-sub">' . ($teacher ? 'Portal Dosen Pengampu & Monitoring Kolaborasi' : 'Workspace kontribusi dan transparansi kolaborasi mahasiswa') . '</div></div></div><div class="topbar-actions"><span class="system-status"><i></i> Sistem aktif</span>
    <div class="notification-wrap" data-notification-root data-csrf="' . e(csrf_token()) . '">
    <button class="icon-btn notification-trigger" type="button" data-notification-toggle aria-label="Buka notifikasi" aria-expanded="false" aria-controls="notificationPanel">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
        </svg>
        <span class="notification-badge" data-notification-count hidden>0</span>
    </button>
    <section class="notification-panel" id="notificationPanel" data-notification-panel aria-label="Daftar notifikasi" hidden>
        <div class="notification-head">
            <div>
                <strong>Notifikasi</strong>
                <small>Pesan terbaru untuk kamu</small>
            </div>
            <button type="button" class="notification-read-all" data-notification-read-all>
                Tandai semua dibaca
            </button>
        </div>
        <div class="notification-list" data-notification-list>
            <div class="notification-loading">Memuat notifikasi...</div>
        </div>
        <div class="notification-footer">Notifikasi akun FairShare</div>
    </section>
</div>
    <div class="profile-menu" data-profile-menu>
        <button class="profile-trigger"
                type="button"
                data-profile-toggle
                aria-haspopup="menu"
                aria-expanded="false"
                aria-controls="profilePanel"
                title="Menu profil">
            <span class="avatar avatar-top">' . e(mb_strtoupper(mb_substr($user['name'], 0, 1))) . '</span>
            <span class="top-user">
                <b>' . e($user['name']) . '</b>
                <small>' . ($teacher ? 'Dosen' : 'Mahasiswa') . '</small>
            </span>
            <span class="profile-caret" aria-hidden="true">▾</span>
        </button>
        <div class="profile-dropdown"
             id="profilePanel"
             data-profile-panel
             role="menu"
             aria-label="Menu akun"
             hidden>
            <div class="profile-head">
                <span class="avatar avatar-popup">' . e(mb_strtoupper(mb_substr($user['name'], 0, 1))) . '</span>
                <div class="profile-meta">
                    <strong class="profile-name">' . e($user['name']) . '</strong>
                    ' . (!empty($user['email']) ? '<span class="profile-email">' . e($user['email']) . '</span>' : '') . '
                    <span class="profile-role-badge">' . ($teacher ? 'Dosen' : 'Mahasiswa') . '</span>
                </div>
            </div>
            <div class="profile-divider"></div>
            <nav class="profile-nav">
                <a class="profile-item" role="menuitem" href="account.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                            <circle cx="12" cy="7" r="4"/>
                        </svg>
                    </span>
                    <span>Kelola Akun</span>
                </a>
                ' . ($teacher ? '
                <a class="profile-item" role="menuitem" href="audit.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                        </svg>
                    </span>
                    <span>Aktivitas</span>
                </a>' : '
                <a class="profile-item" role="menuitem" href="contributions.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                        </svg>
                    </span>
                    <span>Aktivitas</span>
                </a>') . '
                <a class="profile-item" role="menuitem" href="settings.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="3"/>
                            <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>
                        </svg>
                    </span>
                    <span>Pengaturan</span>
                </a>
                <a class="profile-item" role="menuitem" href="integrations.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/>
                            <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>
                        </svg>
                    </span>
                    <span>Koneksi</span>
                </a>
                <button type="button" class="profile-item profile-theme-toggle" data-theme-toggle role="menuitem" aria-label="Ganti tema">
                    <span class="profile-icon theme-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                        </svg>
                    </span>
                    <span class="theme-label">Mode gelap</span>
                    <span class="theme-switch" aria-hidden="true"><span class="theme-switch-thumb"></span></span>
                </button>
            </nav>
            <div class="profile-divider"></div>
            <div class="profile-foot">
                <a class="profile-item danger" role="menuitem" href="logout.php">
                    <span class="profile-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                            <polyline points="16 17 21 12 16 7"/>
                            <line x1="21" y1="12" x2="9" y2="12"/>
                        </svg>
                    </span>
                    <span>Keluar</span>
                </a>
            </div>
        </div>
    </div>
    </div></header><main class="main-content">';
    if ($flash) {
        echo '<div class="flash ' . e($flash['type']) . '" data-flash>' . e($flash['message']) . '</div>';
    }
}

function layout_end(): void
{
    echo '</main><footer class="footer"><span>© ' . date('Y') . ' FairShare · Built for transparent collaboration</span><span>Privasi terjaga <b>·</b> Aktivitas berbasis bukti</span></footer></div></body></html>';
}

function page_heading(string $eyebrow, string $title, string $desc, string $action = ''): void
{
    echo '<div class="page-heading"><div><div class="eyebrow">' . e($eyebrow) . '</div><h1>' . e($title) . '</h1><p>' . e($desc) . '</p></div>' . $action . '</div>';
}

function button(string $label, string $href, string $kind = 'secondary'): string
{
    return '<a class="btn ' . $kind . '" href="' . e($href) . '">' . $label . '</a>';
}

function format_date(string $date): string
{
    $ts = strtotime($date);
    return $ts ? date('d M Y', $ts) : $date;
}

function monitoring_tabs(string $activeTab = 'classroom'): string
{
    $tabs = [
        'classroom' => ['🗓️', 'Monitoring Kelas', 'classroom.php'],
        'audit'     => ['⚖️', 'Audit & Telemetry', 'audit.php'],
        'reports'   => ['📄', 'Laporan Audit', 'reports.php'],
    ];

    $html = '<div class="monitoring-tabs" role="tablist">';
    foreach ($tabs as $key => $tab) {
        $isActive = ($key === $activeTab);
        $html .= '<a href="' . $tab[2] . '" class="monitoring-tab' . ($isActive ? ' active' : '') . '" role="tab" aria-selected="' . ($isActive ? 'true' : 'false') . '">';
        $html .= '<span class="tab-icon">' . $tab[0] . '</span> <span>' . e($tab[1]) . '</span>';
        $html .= '</a>';
    }
    $html .= '</div>';
    return $html;
}
