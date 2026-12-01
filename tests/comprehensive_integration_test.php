<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = require_db();
$passed = 0;
$failed = 0;
$skipped = 0;

function report_check(string $description, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$description}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$description}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function report_skip(string $description, string $reason): void
{
    global $skipped;
    $skipped++;
    echo "  [SKIP] {$description} -> {$reason}\n";
}

function same_number(mixed $left, mixed $right, float $epsilon = 0.0001): bool
{
    return abs((float) $left - (float) $right) <= $epsilon;
}

echo "====================================================================\n";
echo "FAIRSHARE COMPREHENSIVE INTEGRATION & RECONCILIATION TEST SUITE\n";
echo "====================================================================\n\n";

// Discover a current class/team pair and a lecturer who owns that class.
$candidateStmt = $pdo->query(<<<'SQL'
    SELECT team.id::text AS team_id, class.id::text AS class_id,
           class.created_by::text AS lecturer_id
    FROM public.groups team
    JOIN public.groups class ON class.id = team.parent_group_id AND class.group_type = 'class'
    JOIN public.users lecturer ON lecturer.id = class.created_by AND lecturer.role = 'dosen'
    WHERE team.group_type = 'team'
      AND EXISTS (
          SELECT 1 FROM public.group_members gm
          JOIN public.users u ON u.id = gm.user_id
          WHERE gm.group_id = team.id AND u.role = 'mahasiswa'
      )
    ORDER BY team.created_at DESC
SQL);
$candidate = null;
$weiRows = [];
foreach ($candidateStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $rows = fs_get_group_wei_summary((string) $row['team_id'], $pdo);
    if ($rows !== []) {
        $candidate = $row;
        $weiRows = $rows;
        break;
    }
}

$teamId = $candidate['team_id'] ?? null;
$classId = $candidate['class_id'] ?? null;
$lecturerId = $candidate['lecturer_id'] ?? null;
$membersById = [];
foreach ($weiRows as $row) {
    $membersById[strtolower((string) $row['user_id'])] = $row;
}

echo "--- 1. WEI ANGGOTA DAN REKONSILIASI VIEW ---\n";
if ($candidate === null) {
    report_skip('WEI anggota dan rekonsiliasi view', 'Tidak ada tim terkait kelas/dosen dengan anggota mahasiswa yang dikembalikan fn_group_wei_summary.');
} else {
    report_check('fn_group_wei_summary mengembalikan minimal satu anggota mahasiswa', $weiRows !== []);
    $studentRoleStmt = $pdo->prepare(<<<'SQL'
        SELECT COUNT(*)
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        WHERE gm.group_id = CAST(:group_id AS UUID)
          AND gm.user_id = CAST(:user_id AS UUID)
          AND u.role = 'mahasiswa'
    SQL);
    foreach ($weiRows as $member) {
        $studentRoleStmt->execute(['group_id' => $teamId, 'user_id' => $member['user_id']]);
        $isStudent = (int) $studentRoleStmt->fetchColumn() > 0;
        report_check('Anggota function adalah mahasiswa (' . (string) $member['user_id'] . ')', $isStudent);
        report_check('valid_event_count tidak negatif (' . (string) $member['user_id'] . ')', (int) $member['valid_event_count'] >= 0);
        report_check('total_filtered_delta tidak negatif (' . (string) $member['user_id'] . ')', (float) $member['total_filtered_delta'] >= 0);
        $status = (string) ($member['data_status'] ?? '');
        $wei = $member['wei_percentage'] ?? null;
        if ($status === 'Tersedia') {
            report_check('WEI tersedia untuk anggota berstatus Tersedia (' . (string) $member['user_id'] . ')', $wei !== null);
        } elseif ($status === 'Belum cukup data') {
            report_check('WEI NULL untuk anggota berstatus Belum cukup data (' . (string) $member['user_id'] . ')', $wei === null);
        } else {
            report_check('data_status memiliki nilai yang dikenal (' . (string) $member['user_id'] . ')', false, $status);
        }
    }

    $viewStmt = $pdo->prepare(<<<'SQL'
        SELECT user_id::text AS user_id, wei_eligible_events, wei_filtered_delta
        FROM public.v_team_contribution_summary
        WHERE team_id = CAST(:team_id AS UUID)
    SQL);
    $viewStmt->execute(['team_id' => $teamId]);
    $viewById = [];
    foreach ($viewStmt->fetchAll(PDO::FETCH_ASSOC) as $viewRow) {
        $viewById[strtolower((string) $viewRow['user_id'])] = $viewRow;
    }
    foreach ($weiRows as $member) {
        $id = strtolower((string) $member['user_id']);
        $viewRow = $viewById[$id] ?? null;
        report_check('Anggota function memiliki pasangan view (' . $id . ')', $viewRow !== null);
        if ($viewRow !== null) {
            report_check('Jumlah event WEI function dan view sama (' . $id . ')', (int) $member['valid_event_count'] === (int) $viewRow['wei_eligible_events']);
            report_check('Filtered delta WEI function dan view sama (' . $id . ')', same_number($member['total_filtered_delta'], $viewRow['wei_filtered_delta']));
        }
    }
}

echo "\n--- 2. PROGRES TUGAS ---\n";
if ($teamId === null) {
    report_skip('fn_task_progress dibandingkan dengan public.tasks', 'Tim pengujian tidak tersedia.');
    $progress = null;
} else {
    $progress = fs_get_task_progress($teamId, $pdo);
    $directStmt = $pdo->prepare(<<<'SQL'
        SELECT COUNT(*)::int AS total_tasks,
               COUNT(*) FILTER (WHERE status = 'done')::int AS completed_tasks,
               COUNT(*) FILTER (WHERE status = 'in_progress')::int AS in_progress_tasks,
               COUNT(*) FILTER (WHERE status = 'review')::int AS review_tasks,
               COUNT(*) FILTER (WHERE status = 'todo')::int AS todo_tasks,
               COALESCE(ROUND(100.0 * COUNT(*) FILTER (WHERE status = 'done') / NULLIF(COUNT(*), 0), 2), 0)::numeric AS completion_percentage
        FROM public.tasks
        WHERE group_id = CAST(:group_id AS UUID)
    SQL);
    $directStmt->execute(['group_id' => $teamId]);
    $direct = $directStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($progress === null) {
        report_check('fn_task_progress mengembalikan ringkasan tim yang ada', false, 'Function tidak menghasilkan baris.');
    } else {
        foreach (['total_tasks', 'completed_tasks', 'in_progress_tasks', 'review_tasks', 'todo_tasks'] as $field) {
            report_check("fn_task_progress {$field} cocok dengan agregasi tasks", (int) ($progress[$field] ?? -1) === (int) ($direct[$field] ?? -2));
        }
        report_check('fn_task_progress completion_percentage cocok dengan agregasi tasks', same_number($progress['completion_percentage'] ?? -1, $direct['completion_percentage'] ?? -2, 0.01));
    }
}

echo "\n--- 3. AKTIVITAS TUGAS ---\n";
$teamTasks = $teamId !== null ? (fs_get_task_activity_summary($teamId, null, $pdo) ?? []) : [];
$eligibleTask = null;
if ($teamId !== null) {
        $taskStmt = $pdo->prepare(<<<'SQL'
        SELECT t.id::text AS task_id
        FROM public.tasks t
        WHERE t.group_id = CAST(:group_id AS UUID)
          AND EXISTS (SELECT 1 FROM public.v_task_activity_summary v WHERE v.task_id = t.id)
        ORDER BY t.created_at DESC
        LIMIT 1
    SQL);
    $taskStmt->execute(['group_id' => $teamId]);
    $eligibleTaskId = $taskStmt->fetchColumn();
    if ($eligibleTaskId !== false) {
        foreach ($teamTasks as $row) {
            if (strtolower((string) $row['task_id']) === strtolower((string) $eligibleTaskId)) {
                $eligibleTask = $row;
                break;
            }
        }
    }
}
if ($teamId === null || $eligibleTask === null) {
    report_skip('Task tersedia pada v_task_activity_summary', 'Tidak ada task/aktivitas yang memenuhi syarat pada tim pengujian.');
} else {
    $existsStmt = $pdo->prepare('SELECT COUNT(*) FROM public.v_task_activity_summary WHERE task_id = CAST(:task_id AS UUID) AND team_id = CAST(:team_id AS UUID)');
    $existsStmt->execute(['task_id' => $eligibleTask['task_id'], 'team_id' => $teamId]);
    report_check('Task dinamis ditemukan pada v_task_activity_summary', (int) $existsStmt->fetchColumn() === 1);
}

echo "\n--- 4. RINGKASAN KELAS ---\n";
if ($classId === null) {
    report_skip('v_class_overview konsisten dengan kelas tim pengujian', 'Tim/kelas pengujian tidak tersedia.');
} else {
    $classOverview = fs_get_class_overview(null, $classId, $pdo);
    if ($classOverview === []) {
        report_check('v_class_overview mengembalikan kelas induk tim', false);
    } else {
        $classCountsStmt = $pdo->prepare(<<<'SQL'
            SELECT (SELECT COUNT(DISTINCT members.user_id)::int
                    FROM (
                        SELECT gm.user_id
                        FROM public.group_members gm
                        JOIN public.users u ON u.id = gm.user_id AND u.role = 'mahasiswa'
                        WHERE gm.group_id = c.id
                        UNION
                        SELECT gm.user_id
                        FROM public.groups team
                        JOIN public.group_members gm ON gm.group_id = team.id
                        JOIN public.users u ON u.id = gm.user_id AND u.role = 'mahasiswa'
                        WHERE team.parent_group_id = c.id AND team.group_type = 'team'
                    ) AS members) AS total_students,
                   (SELECT COUNT(*) FROM public.groups team
                    WHERE team.parent_group_id = c.id AND team.group_type = 'team')::int AS total_teams,
                   (SELECT COUNT(*) FROM public.tasks t JOIN public.groups team ON team.id = t.group_id
                    WHERE team.parent_group_id = c.id AND team.group_type = 'team')::int AS total_tasks
            FROM public.groups c WHERE c.id = CAST(:class_id AS UUID)
        SQL);
        $classCountsStmt->execute(['class_id' => $classId]);
        $counts = $classCountsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['total_students', 'total_teams', 'total_tasks'] as $field) {
            report_check("v_class_overview {$field} cocok dengan agregasi kelas", (int) ($classOverview[$field] ?? -1) === (int) ($counts[$field] ?? -2));
        }
    }
}

echo "\n--- 5. AKSES KONTROL SERVER-SIDE ---\n";
if ($teamId === null || $classId === null || $lecturerId === null || $weiRows === []) {
    report_skip('Seluruh pemeriksaan akses kontrol', 'Tidak tersedia tim, kelas, dosen pemilik, dan mahasiswa anggota yang memenuhi prasyarat.');
} else {
    $studentId = (string) $weiRows[0]['user_id'];
    $ownerStmt = $pdo->prepare("SELECT name FROM public.users WHERE id = CAST(:id AS UUID)");
    $ownerStmt->execute(['id' => $lecturerId]);
    $lecturerUser = ['id' => $lecturerId, 'role' => 'dosen', 'name' => (string) $ownerStmt->fetchColumn()];
    $studentStmt = $pdo->prepare("SELECT name FROM public.users WHERE id = CAST(:id AS UUID)");
    $studentStmt->execute(['id' => $studentId]);
    $elsaUser = ['id' => $studentId, 'role' => 'mahasiswa', 'name' => (string) $studentStmt->fetchColumn()];
    $otherStudentUser = ['id' => '00000000-0000-4000-8000-000000000001', 'role' => 'mahasiswa', 'name' => 'Mahasiswa Luar'];
    $otherTeacherUser = ['id' => '00000000-0000-4000-8000-000000000002', 'role' => 'dosen', 'name' => 'Dosen Luar'];

    report_check('Dosen pemilik berhak akses kelas miliknya', fs_can_user_access_class($lecturerUser, $classId, $pdo) === true);
    report_check('Dosen pemilik berhak akses tim di kelasnya', fs_can_user_access_team($lecturerUser, $teamId, $pdo) === true);
    report_check('Dosen luar ditolak akses kelas bukan miliknya', fs_can_user_access_class($otherTeacherUser, $classId, $pdo) === false);
    report_check('Dosen luar ditolak akses tim di kelas bukan miliknya', fs_can_user_access_team($otherTeacherUser, $teamId, $pdo) === false);
    report_check('Mahasiswa anggota berhak akses kelasnya', fs_can_user_access_class($elsaUser, $classId, $pdo) === true);
    report_check('Mahasiswa anggota berhak akses timnya', fs_can_user_access_team($elsaUser, $teamId, $pdo) === true);
    report_check('Mahasiswa luar ditolak akses tim bukan anggotanya', fs_can_user_access_team($otherStudentUser, $teamId, $pdo) === false);
    report_check('Mahasiswa luar ditolak akses kelas bukan anggotanya', fs_can_user_access_class($otherStudentUser, $classId, $pdo) === false);
    report_check('Akses dengan UUID invalid ditolak secara aman', fs_can_user_access_team($elsaUser, 'invalid-uuid-string', $pdo) === false);
    if ($eligibleTask !== null) {
        report_check('Dosen berhak akses tugas di kelasnya', fs_can_user_access_task($lecturerUser, (string) $eligibleTask['task_id'], $pdo) === true);
        report_check('Anggota berhak akses tugas timnya', fs_can_user_access_task($elsaUser, (string) $eligibleTask['task_id'], $pdo) === true);
        report_check('Mahasiswa luar ditolak akses tugas tim lain', fs_can_user_access_task($otherStudentUser, (string) $eligibleTask['task_id'], $pdo) === false);
    } else {
        report_skip('Pemeriksaan akses task', 'Tidak ada task yang tersedia pada v_task_activity_summary.');
    }
}

echo "\n--- 6. FULL ANALYTICS HELPER ---\n";
if ($teamId === null) {
    report_skip('fs_get_team_full_analytics', 'Tim pengujian tidak tersedia.');
} else {
    $fullAnalytics = fs_get_team_full_analytics($teamId, $pdo);
    if ($fullAnalytics === null) {
        report_check('fs_get_team_full_analytics mengembalikan tim yang dipilih', false);
    } else {
        $contribRows = fs_get_team_contribution_summary($teamId, $pdo);
        $allEvents = (int) array_sum(array_map(static fn(array $r): int => (int) $r['total_events'], $contribRows));
        $allFiltered = (float) array_sum(array_map(static fn(array $r): float => (float) $r['total_filtered_delta'], $contribRows));
        $weiEvents = (int) array_sum(array_map(static fn(array $r): int => (int) ($r['wei_eligible_events'] ?? 0), $contribRows));
        $weiFiltered = (float) array_sum(array_map(static fn(array $r): float => (float) ($r['wei_filtered_delta'] ?? 0), $contribRows));
        report_check('Full analytics total_events cocok dengan ringkasan keseluruhan', (int) ($fullAnalytics['total_events'] ?? -1) === $allEvents);
        report_check('Full analytics total_filtered_delta cocok dengan ringkasan keseluruhan', same_number($fullAnalytics['total_filtered_delta'] ?? -1, $allFiltered));
        report_check('Full analytics menyediakan wei_eligible_events', array_key_exists('wei_eligible_events', $fullAnalytics));
        report_check('Full analytics wei_eligible_events cocok dengan ringkasan WEI', (int) ($fullAnalytics['wei_eligible_events'] ?? -1) === $weiEvents);
        report_check('Full analytics menyediakan wei_filtered_delta', array_key_exists('wei_filtered_delta', $fullAnalytics));
        report_check('Full analytics wei_filtered_delta cocok dengan ringkasan WEI', same_number($fullAnalytics['wei_filtered_delta'] ?? -1, $weiFiltered));
        $expectedSufficient = $weiEvents > 0;
        report_check('has_sufficient_data mencerminkan ketersediaan data WEI', (bool) ($fullAnalytics['has_sufficient_data'] ?? false) === $expectedSufficient,
            'Helper saat ini menentukan nilai ini dari total_valid_events legacy; assertion ini mengungkap mismatch tanpa mengubah helper.');
    }
}

echo "\n====================================================================\n";
echo "HASIL AKHIR: PASS: {$passed}, FAIL: {$failed}, SKIP: {$skipped}\n";
echo "====================================================================\n";
