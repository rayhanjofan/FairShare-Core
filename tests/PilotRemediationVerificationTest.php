<?php
declare(strict_types=1);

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

$root = dirname(__DIR__);
$taskDetail = (string) file_get_contents($root . '/pages/tasks/task_detail.php');
$tasksPage = (string) file_get_contents($root . '/pages/tasks/tasks.php');
$classDetail = (string) file_get_contents($root . '/pages/classroom/class_detail.php');
$settingsPage = (string) file_get_contents($root . '/pages/settings/settings.php');
$healthcheckPage = (string) file_get_contents($root . '/healthcheck.php');
$healthPage = (string) file_get_contents($root . '/health.php');

// 1. P0: Task deletion authorization in task_detail.php & tasks.php
$authCheckPos = strpos($taskDetail, 'if (!$canManageResource)');
$deleteTaskPos = strpos($taskDetail, "if (\$action === 'delete_task')");
$check(
    'task_detail.php enforces !$canManageResource before delete_task handler',
    $authCheckPos !== false && $deleteTaskPos !== false && $authCheckPos < $deleteTaskPos
);
$check(
    'task_detail.php returns HTTP 403 on unauthorized task management',
    str_contains($taskDetail, 'http_response_code(403);')
);
$check(
    'task_detail.php hides Hapus Tugas form when !$canManageResource',
    preg_match('/if\s*\(\$canManageResource\)\s*\{[^}]*delete_task/s', $taskDetail) === 1
);

$check(
    'tasks.php checks can_manage_group($taskGroup, $user) before deleting task',
    preg_match('/\$action === \'delete\'.*?can_manage_group\(\$taskGroup,\s*\$user\)/s', $tasksPage) === 1
);
$check(
    'tasks.php gates delete dropdown button behind $canManageGroupMap',
    preg_match(
        '/if\s*\(\s*!empty\(\$canManageGroupMap\[.*?\]\)\)\s*:\s*\?>.*?name="action"\s+value="delete"/s',
        $tasksPage
    ) === 1
);

// 2. P1: Stored XSS in class_detail.php
$check(
    'class_detail.php escapes data-members with e() and JSON_HEX_APOS/QUOT/TAG/AMP',
    str_contains($classDetail, 'data-members="<?= e((string) json_encode(')
    && str_contains($classDetail, 'JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP')
);
$check(
    'class_detail.php uses data-confirm-message instead of inline PHP string inside JS confirm()',
    str_contains($classDetail, 'data-confirm-message="<?= e(')
    && str_contains($classDetail, 'onsubmit="return confirm(this.getAttribute(\'data-confirm-message\'));"')
    && !str_contains($classDetail, "confirm('Keluarkan <?= e(")
);

// Simulate XSS payload escaping
$xssPayloadName = "Budi'\"<script>alert(1)</script>";
$escapedAttr = htmlspecialchars(
    (string) json_encode([['id' => '1', 'name' => $xssPayloadName, 'role' => 'anggota']], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE),
    ENT_QUOTES,
    'UTF-8'
);
$check(
    'XSS payload in data-members contains no raw quotes or angle brackets',
    !str_contains($escapedAttr, "'") && !str_contains($escapedAttr, '"') && !str_contains($escapedAttr, '<') && !str_contains($escapedAttr, '>')
);

// 3. P1: Account settings migrated from users.json to PostgreSQL public.users
$check(
    'settings.php no longer reads or writes users.json',
    !str_contains($settingsPage, 'users.json')
);
$check(
    'settings.php validates UUID and updates public.users for profile and password',
    str_contains($settingsPage, 'valid_uuid($userId)')
    && str_contains($settingsPage, 'UPDATE public.users SET name = :name, email = :email')
    && str_contains($settingsPage, 'SELECT password_hash FROM public.users WHERE id = CAST(:id AS uuid)')
    && str_contains($settingsPage, 'UPDATE public.users SET password_hash = :hash')
);
$check(
    'settings.php verifies old password with password_verify and regenerates session ID',
    str_contains($settingsPage, 'password_verify($old,')
    && str_contains($settingsPage, 'password_hash($new, PASSWORD_DEFAULT)')
    && str_contains($settingsPage, 'session_regenerate_id(true);')
);

// 4. P1: Healthcheck sanitized without breaking Railway health.php
$check(
    'healthcheck.php does not expose PHP_VERSION, pdo_pgsql status, or current_database()',
    !str_contains($healthcheckPage, 'PHP_VERSION')
    && !str_contains($healthcheckPage, 'current_database()')
    && !str_contains($healthcheckPage, 'pdo_pgsql')
    && str_contains($healthcheckPage, 'SELECT 1 AS ok')
);
$check(
    'health.php remains intact for Railway JSON health probe',
    str_contains($healthPage, '{"status":"ok"}')
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
