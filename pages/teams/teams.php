<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/bootstrap.php';

$user = require_login();
$teacher = is_teacher($user);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        $pdo = require_db();

        // Refresh user identity from DB to ensure valid UUID
        $sessionEmail = trim((string) ($user['email'] ?? ''));
        if ($sessionEmail === '') {
            throw new RuntimeException('Sesi login tidak memiliki email. Silakan logout dan login kembali.');
        }

        $refreshUser = $pdo->prepare("
            SELECT id::text AS id, nim_nip, name, email, role
            FROM public.users
            WHERE LOWER(email) = LOWER(:email)
            LIMIT 1
        ");
        $refreshUser->execute(['email' => $sessionEmail]);
        $dbUser = $refreshUser->fetch(PDO::FETCH_ASSOC);

        if (!$dbUser) {
            throw new RuntimeException('Akun aktif tidak ditemukan pada database.');
        }

        $user = array_merge($user, $dbUser);
        $teacher = is_teacher($user);

        if ($action === 'create' && !$teacher) {
            $name = trim((string) ($_POST['name'] ?? ''));
            $classId = trim((string) ($_POST['class_id'] ?? ''));
            $desc = trim((string) ($_POST['description'] ?? ''));

            if ($name === '') {
                $error = 'Nama kelompok wajib diisi.';
            } elseif (mb_strlen($name) > 150) {
                $error = 'Nama kelompok maksimal 150 karakter.';
            } elseif (!valid_uuid($classId)) {
                $error = 'Pilih kelas yang valid untuk kelompok ini.';
            } else {
                // Pastikan mahasiswa sudah menjadi anggota kelas tersebut
                $classCheck = $pdo->prepare("
                    SELECT g.id::text AS id, g.name, g.duration_weeks, g.semester, g.academic_year
                    FROM public.groups g
                    JOIN public.group_members gm ON gm.group_id = g.id
                    WHERE g.id = CAST(:cid AS uuid)
                      AND g.group_type = 'class'
                      AND gm.user_id = CAST(:uid AS uuid)
                    LIMIT 1
                ");
                $classCheck->execute(['cid' => $classId, 'uid' => (string) $user['id']]);
                $parentClass = $classCheck->fetch(PDO::FETCH_ASSOC);

                if (!$parentClass) {
                    $error = 'Kamu belum terdaftar di kelas yang dipilih. Silakan bergabung ke kelas terlebih dahulu di halaman Kelas Saya.';
                } else {
                    // Pastikan mahasiswa belum terdaftar di kelompok lain di kelas ini
                    $teamCheck = $pdo->prepare("
                        SELECT tm.name FROM public.group_members gm
                        JOIN public.groups tm ON tm.id = gm.group_id
                        WHERE tm.parent_group_id = CAST(:cid AS uuid)
                          AND tm.group_type = 'team'
                          AND gm.user_id = CAST(:uid AS uuid)
                        LIMIT 1
                    ");
                    $teamCheck->execute(['cid' => $classId, 'uid' => (string) $user['id']]);
                    $existingTeam = $teamCheck->fetch(PDO::FETCH_ASSOC);

                    if ($existingTeam) {
                        $error = "Kamu sudah terdaftar di kelompok '{$existingTeam['name']}' pada kelas ini. Satu mahasiswa hanya boleh memiliki satu kelompok per kelas.";
                    } else {
                        // Generate kode unik kelompok
                        $prefix = 'TIM';
                        $words = preg_split('/\s+/', $name) ?: [];
                        if (count($words) >= 2) {
                            $prefix = strtoupper(mb_substr($words[0], 0, 2) . mb_substr($words[1], 0, 2));
                        } else {
                            $prefix = strtoupper(mb_substr($name, 0, 3));
                        }
                        $teamInviteCode = generate_unique_invite_code($pdo, $prefix ?: 'TIM');

                        $pdo->beginTransaction();

                        $stmt = $pdo->prepare("
                            INSERT INTO public.groups (
                                id,
                                created_by,
                                name,
                                class_name,
                                duration_weeks,
                                github_repo_url,
                                gdocs_file_id,
                                created_at,
                                updated_at,
                                group_type,
                                parent_group_id,
                                invite_code,
                                description,
                                semester,
                                academic_year
                            ) VALUES (
                                gen_random_uuid(),
                                CAST(:creator AS uuid),
                                :name,
                                :class_name,
                                :duration_weeks,
                                NULL,
                                NULL,
                                CURRENT_TIMESTAMP,
                                CURRENT_TIMESTAMP,
                                'team',
                                CAST(:parent_id AS uuid),
                                :invite_code,
                                :description,
                                :semester,
                                :academic_year
                            )
                            RETURNING id::text
                        ");

                        $stmt->execute([
                            'creator'        => (string) $user['id'],
                            'name'           => $name,
                            'class_name'     => $parentClass['name'],
                            'duration_weeks' => (int) ($parentClass['duration_weeks'] ?? 16),
                            'parent_id'      => $classId,
                            'invite_code'    => $teamInviteCode,
                            'description'    => $desc !== '' ? $desc : null,
                            'semester'       => $parentClass['semester'] ?? null,
                            'academic_year'  => $parentClass['academic_year'] ?? null,
                        ]);

                        $gid = (string) $stmt->fetchColumn();

                        // Pembuat kelompok otomatis menjadi ketua / Project Manager
                        $member = $pdo->prepare("
                            INSERT INTO public.group_members (
                                id,
                                group_id,
                                user_id,
                                role_in_group,
                                peer_approval,
                                joined_at
                            ) VALUES (
                                gen_random_uuid(),
                                CAST(:gid AS uuid),
                                CAST(:uid AS uuid),
                                'ketua',
                                FALSE,
                                CURRENT_TIMESTAMP
                            )
                        ");
                        $member->execute(['gid' => $gid, 'uid' => (string) $user['id']]);

                        $pdo->commit();

                        log_activity('Kelompok dibuat', $name, 'success');
                        flash("Kelompok <b>" . e($name) . "</b> berhasil dibuat di kelas <b>" . e($parentClass['name']) . "</b>! Bagikan kode undangan: <b>" . e($teamInviteCode) . "</b>");
                        redirect('teams.php');
                    }
                }
            }
        } elseif ($action === 'join' && !$teacher) {
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));

            if ($code === '') {
                $error = 'Kode undangan kelompok wajib diisi.';
            } else {
                // Cari kelompok berdasarkan invite_code (atau UUID jika kompatibilitas lama)
                $find = $pdo->prepare("
                    SELECT g.id::text AS id, g.name, g.group_type, g.parent_group_id::text AS parent_group_id, p.name AS parent_class_name
                    FROM public.groups g
                    LEFT JOIN public.groups p ON p.id = g.parent_group_id
                    WHERE (UPPER(g.invite_code) = :code OR g.id::text = :code_uuid)
                      AND g.group_type = 'team'
                    LIMIT 1
                ");
                $find->execute([
                    'code'      => $code,
                    'code_uuid' => strtolower($code),
                ]);
                $targetTeam = $find->fetch(PDO::FETCH_ASSOC);

                if (!$targetTeam) {
                    $error = 'Kelompok dengan kode undangan tersebut tidak ditemukan.';
                } else {
                    $teamId = (string) $targetTeam['id'];
                    $parentClassId = (string) ($targetTeam['parent_group_id'] ?? '');

                    if ($parentClassId === '' || !valid_uuid($parentClassId)) {
                        $error = 'Kelompok ini tidak terhubung ke kelas yang valid.';
                    } else {
                        // 1. Verifikasi mahasiswa terdaftar di kelas induk
                        $checkClass = $pdo->prepare("
                            SELECT 1 FROM public.group_members
                            WHERE group_id = CAST(:cid AS uuid) AND user_id = CAST(:uid AS uuid)
                            LIMIT 1
                        ");
                        $checkClass->execute(['cid' => $parentClassId, 'uid' => (string) $user['id']]);
                        if (!$checkClass->fetch()) {
                            $className = $targetTeam['parent_class_name'] ?: 'kelas induk';
                            $error = "Kamu belum bergabung ke $className. Gabung ke kelas tersebut terlebih dahulu di menu Kelas Saya sebelum bergabung ke kelompok ini.";
                        } else {
                            // 2. Verifikasi mahasiswa belum terdaftar di kelompok ini
                            $checkThisTeam = $pdo->prepare("
                                SELECT 1 FROM public.group_members
                                WHERE group_id = CAST(:tid AS uuid) AND user_id = CAST(:uid AS uuid)
                                LIMIT 1
                            ");
                            $checkThisTeam->execute(['tid' => $teamId, 'uid' => (string) $user['id']]);
                            if ($checkThisTeam->fetch()) {
                                $error = 'Kamu sudah menjadi anggota kelompok ' . $targetTeam['name'] . '.';
                            } else {
                                // 3. Verifikasi mahasiswa belum terdaftar di kelompok lain di kelas yang sama
                                $checkOtherTeam = $pdo->prepare("
                                    SELECT tm.name FROM public.group_members gm
                                    JOIN public.groups tm ON tm.id = gm.group_id
                                    WHERE tm.parent_group_id = CAST(:cid AS uuid)
                                      AND tm.group_type = 'team'
                                      AND gm.user_id = CAST(:uid AS uuid)
                                    LIMIT 1
                                ");
                                $checkOtherTeam->execute(['cid' => $parentClassId, 'uid' => (string) $user['id']]);
                                $otherTeam = $checkOtherTeam->fetch(PDO::FETCH_ASSOC);

                                if ($otherTeam) {
                                    $error = "Kamu sudah menjadi anggota kelompok '{$otherTeam['name']}' di kelas yang sama. Satu mahasiswa hanya boleh memiliki satu kelompok aktif per kelas.";
                                } else {
                                    // Daftarkan sebagai anggota kelompok
                                    $stmt = $pdo->prepare("
                                        INSERT INTO public.group_members (
                                            id,
                                            group_id,
                                            user_id,
                                            role_in_group,
                                            peer_approval,
                                            joined_at
                                        ) VALUES (
                                            gen_random_uuid(),
                                            CAST(:gid AS uuid),
                                            CAST(:uid AS uuid),
                                            'anggota',
                                            FALSE,
                                            CURRENT_TIMESTAMP
                                        )
                                    ");
                                    $stmt->execute(['gid' => $teamId, 'uid' => (string) $user['id']]);

                                    log_activity('Bergabung ke kelompok', "Bergabung ke {$targetTeam['name']}", 'success');
                                    flash("Berhasil bergabung ke kelompok <b>" . e($targetTeam['name']) . "</b>.");
                                    redirect('teams.php');
                                }
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'leave_team') {
            if ($teacher) {
                http_response_code(403);
                throw new RuntimeException('Akun dosen tidak tergabung sebagai anggota kelompok.');
            }
            $targetTeamId = trim((string) ($_POST['team_id'] ?? ''));
            if (!valid_uuid($targetTeamId)) {
                throw new InvalidArgumentException('ID kelompok tidak valid.');
            }

            $pdo->beginTransaction();
            $checkMember = $pdo->prepare("
                SELECT gm.role_in_group, g.name AS team_name
                FROM public.group_members gm
                JOIN public.groups g ON g.id = gm.group_id
                WHERE gm.group_id = CAST(:tid AS uuid)
                  AND gm.user_id = CAST(:uid AS uuid)
                  AND g.group_type = 'team'
                LIMIT 1
                FOR UPDATE
            ");
            $checkMember->execute(['tid' => $targetTeamId, 'uid' => (string) $user['id']]);
            $membership = $checkMember->fetch(PDO::FETCH_ASSOC);

            if (!$membership) {
                $pdo->rollBack();
                throw new RuntimeException('Kamu tidak terdaftar sebagai anggota kelompok tersebut.');
            }
            if (($membership['role_in_group'] ?? '') === 'ketua') {
                $pdo->rollBack();
                throw new RuntimeException('Kamu masih menjabat sebagai Project Manager (PM). Serahkan peran PM terlebih dahulu sebelum keluar dari kelompok.');
            }

            $del = $pdo->prepare("
                DELETE FROM public.group_members
                WHERE group_id = CAST(:tid AS uuid) AND user_id = CAST(:uid AS uuid)
            ");
            $del->execute(['tid' => $targetTeamId, 'uid' => (string) $user['id']]);
            $pdo->commit();

            $teamName = (string) ($membership['team_name'] ?? 'kelompok');
            log_activity('Keluar dari kelompok', "Keluar dari {$teamName}", 'warning');
            flash("Kamu telah keluar dari kelompok <b>" . e($teamName) . "</b>. Riwayat kontribusi sebelumnya tetap tersimpan.");
            redirect('teams.php');
        } elseif ($action === 'remove_team_member') {
            $targetTeamId = trim((string) ($_POST['team_id'] ?? ''));
            $memberUid = trim((string) ($_POST['user_id'] ?? ''));
            if (!valid_uuid($targetTeamId) || !valid_uuid($memberUid)) {
                throw new InvalidArgumentException('Parameter kelompok atau anggota tidak valid.');
            }

            $teamStmt = $pdo->prepare("
                SELECT g.id::text AS id, g.name AS team_name, g.parent_group_id::text AS parent_group_id,
                       p.created_by::text AS class_owner_id
                FROM public.groups g
                LEFT JOIN public.groups p ON p.id = g.parent_group_id
                WHERE g.id = CAST(:tid AS uuid) AND g.group_type = 'team'
                LIMIT 1
            ");
            $teamStmt->execute(['tid' => $targetTeamId]);
            $targetTeam = $teamStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetTeam) {
                throw new RuntimeException('Kelompok tidak ditemukan.');
            }

            $isClassOwner = $teacher && strtolower((string) ($targetTeam['class_owner_id'] ?? '')) === strtolower((string) $user['id']);
            $actorRoleStmt = $pdo->prepare("
                SELECT role_in_group
                FROM public.group_members
                WHERE group_id = CAST(:tid AS uuid) AND user_id = CAST(:uid AS uuid)
                LIMIT 1
            ");
            $actorRoleStmt->execute(['tid' => $targetTeamId, 'uid' => (string) $user['id']]);
            $isActorPm = ((string) $actorRoleStmt->fetchColumn()) === 'ketua';

            if (!$isClassOwner && !$isActorPm) {
                http_response_code(403);
                throw new RuntimeException('Hanya Project Manager kelompok atau Dosen pengampu kelas yang dapat mengeluarkan anggota.');
            }

            $targetStmt = $pdo->prepare("
                SELECT gm.role_in_group, u.name
                FROM public.group_members gm
                JOIN public.users u ON u.id = gm.user_id
                WHERE gm.group_id = CAST(:tid AS uuid) AND gm.user_id = CAST(:uid AS uuid)
                LIMIT 1
            ");
            $targetStmt->execute(['tid' => $targetTeamId, 'uid' => $memberUid]);
            $targetMember = $targetStmt->fetch(PDO::FETCH_ASSOC);

            if (!$targetMember) {
                throw new RuntimeException('Anggota tidak ditemukan dalam kelompok tersebut.');
            }
            if (($targetMember['role_in_group'] ?? '') === 'ketua') {
                throw new RuntimeException('Tidak dapat mengeluarkan Project Manager aktif. Alihkan peran PM terlebih dahulu.');
            }

            $del = $pdo->prepare("
                DELETE FROM public.group_members
                WHERE group_id = CAST(:tid AS uuid) AND user_id = CAST(:uid AS uuid)
            ");
            $del->execute(['tid' => $targetTeamId, 'uid' => $memberUid]);

            $memberName = (string) ($targetMember['name'] ?? 'Anggota');
            $teamName = (string) ($targetTeam['team_name'] ?? 'kelompok');
            log_activity('Anggota dikeluarkan', "{$memberName} dikeluarkan dari {$teamName}", 'warning');
            flash("<b>" . e($memberName) . "</b> telah dikeluarkan dari kelompok <b>" . e($teamName) . "</b>. Riwayat kontribusi tetap tersimpan.");
            redirect('teams.php');
        }
    } catch (PDOException $e) {
        error_log('FairShare teams SQLSTATE ' . $e->getCode() . ': ' . $e->getMessage());
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = 'Gagal memproses kelompok: ' . $e->getMessage();
    } catch (Throwable $e) {
        error_log('FairShare teams error: ' . $e->getMessage());
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}

$groups = visible_groups($user);
$myClasses = visible_classes($user);

// Hitung kelas yang sudah memiliki kelompok oleh mahasiswa (aturan 1 kelompok per kelas)
$joinedClassIds = [];
foreach ($groups as $grp) {
    $pid = strtolower(trim((string) ($grp['parent_group_id'] ?? '')));
    if ($pid !== '') {
        $joinedClassIds[$pid] = true;
    }
}
$joinableClasses = array_values(array_filter(
    $myClasses,
    static fn(array $c): bool => !isset($joinedClassIds[strtolower((string) ($c['id'] ?? ''))])
));

$canCreateGroup = !$teacher && count($joinableClasses) > 0;
$canJoinGroup = false;
$createDisabledReason = '';
$joinDisabledReason = '';

if (!$teacher) {
    if (count($myClasses) === 0) {
        $createDisabledReason = 'Gabung ke kelas terlebih dahulu di menu Kelas Saya.';
        $joinDisabledReason = 'Kamu belum tergabung ke kelas mana pun.';
    } elseif (count($joinableClasses) === 0) {
        $createDisabledReason = 'Seluruh kelasmu sudah memiliki kelompok aktif.';
        $joinDisabledReason = 'Aturan 1 kelompok per kelas: tidak ada kelas tersisa untuk bergabung.';
    } else {
        // Periksa apakah terdapat kelompok yang dapat diikuti di kelas yang belum memiliki tim
        $eligibleClassIds = array_values(array_filter(
            array_map(static fn(array $c): string => (string) ($c['id'] ?? ''), $joinableClasses),
            static fn(string $cid): bool => valid_uuid($cid)
        ));
        if ($eligibleClassIds !== []) {
            try {
                $pdo = require_db();
                $placeholders = [];
                $params = [];
                foreach ($eligibleClassIds as $idx => $cid) {
                    $key = ':cid_' . $idx;
                    $placeholders[] = $key;
                    $params[$key] = $cid;
                }
                $joinCheckSql = "
                    SELECT 1
                    FROM public.groups g
                    WHERE g.group_type = 'team'
                      AND g.parent_group_id IN (" . implode(', ', array_map(static fn(string $p): string => "CAST($p AS uuid)", $placeholders)) . ")
                      AND g.invite_code IS NOT NULL
                      AND TRIM(g.invite_code) <> ''
                    LIMIT 1
                ";
                $joinCheckStmt = $pdo->prepare($joinCheckSql);
                $joinCheckStmt->execute($params);
                $canJoinGroup = (bool) $joinCheckStmt->fetchColumn();
            } catch (Throwable $e) {
                // Jika pemeriksaan opsional gagal, tetap izinkan modal kode undangan dibuka untuk kelas eligible
                $canJoinGroup = true;
            }
        }
        if (!$canJoinGroup) {
            $joinDisabledReason = 'Belum ada kelompok dengan kode undangan di kelas yang tersedia.';
        }
    }
}

$canStudentAct = $canCreateGroup || $canJoinGroup;

$teamIcon = static function (string $name, int $size = 15): string {
    $attrs = 'viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'copy' => '<svg ' . $attrs . '><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>',
        'user-minus' => '<svg ' . $attrs . '><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="22" x2="16" y1="11" y2="11"/></svg>',
        'log-out' => '<svg ' . $attrs . '><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>',
        'users' => '<svg ' . $attrs . '><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'star' => '<svg ' . $attrs . '><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
        'lock' => '<svg ' . $attrs . '><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
        'x' => '<svg ' . $attrs . '><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>',
        'info' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
};

layout_start($teacher ? 'Seluruh Kelompok' : 'Kelompok Saya', 'teams');

if (!$teacher) {
    $headingAction = '<div class="team-action-wrap" data-team-action-root>'
        . '<button class="btn primary team-action-trigger" type="button" data-team-action-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="teamActionMenu" id="teamActionBtn">'
        . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>'
        . '<span>Kelompok</span>'
        . '<svg class="team-action-chevron" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>'
        . '</button>'
        . '<div class="team-action-menu" id="teamActionMenu" data-team-action-menu role="menu" aria-label="Menu Aksi Kelompok" hidden>'
        . '<div class="team-action-header">Aksi Kelompok</div>';

    if ($canCreateGroup) {
        $headingAction .= '<button type="button" class="team-action-item" role="menuitem" data-team-modal-open="createGroupModal">'
            . '<div class="team-action-icon violet" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>'
            . '</div>'
            . '<div class="team-action-text"><strong>Buat Kelompok</strong><span>Bentuk kelompok baru di kelas yang tersedia.</span></div>'
            . '</button>';
    } else {
        $headingAction .= '<button type="button" class="team-action-item is-disabled" role="menuitem" aria-disabled="true" disabled>'
            . '<div class="team-action-icon muted" aria-hidden="true">' . $teamIcon('lock', 16) . '</div>'
            . '<div class="team-action-text"><strong>Buat Kelompok</strong><span>' . e($createDisabledReason) . '</span></div>'
            . '</button>';
    }

    if ($canJoinGroup) {
        $headingAction .= '<button type="button" class="team-action-item" role="menuitem" data-team-modal-open="joinGroupModal">'
            . '<div class="team-action-icon green" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>'
            . '</div>'
            . '<div class="team-action-text"><strong>Gabung Kelompok</strong><span>Masukkan kode undangan kelompok.</span></div>'
            . '</button>';
    } else {
        $headingAction .= '<button type="button" class="team-action-item is-disabled" role="menuitem" aria-disabled="true" disabled>'
            . '<div class="team-action-icon muted" aria-hidden="true">' . $teamIcon('lock', 16) . '</div>'
            . '<div class="team-action-text"><strong>Gabung Kelompok</strong><span>' . e($joinDisabledReason) . '</span></div>'
            . '</button>';
    }

    $headingAction .= '</div></div>';
} else {
    $headingAction = '<a class="btn secondary" href="classroom.php">Monitor kelas ↗</a>';
}

page_heading(
    $teacher ? 'MONITORING AKADEMIK' : 'WORKSPACE / KELOMPOK SAYA',
    $teacher ? 'Seluruh Kelompok' : 'Kelompok Saya',
    $teacher ? 'Pantau kelompok mahasiswa dan Project Manager yang berada dalam kelas pengajaranmu.' : 'Kelola kelompok kolaborasi, lihat daftar anggota, dan pantau progres WBS tim.',
    $headingAction
);

if ($error) {
    echo '<div class="flash error">' . e($error) . '</div>';
}
?>

<div class="stats-grid three-stats teams-stats">
    <article class="stat-card">
        <div class="stat-label"><?= $teacher ? 'TOTAL KELOMPOK TERPANTAU' : 'KELOMPOK SAYA' ?></div>
        <div class="stat-number"><?= count($groups) ?></div>
        <div class="stat-foot"><?= $teacher ? 'Kelompok dalam kelas milikmu' : 'Kelompok aktif yang kamu ikuti' ?></div>
    </article>
    <article class="stat-card">
        <div class="stat-label">TOTAL ANGGOTA</div>
        <div class="stat-number"><?= array_sum(array_map(fn($g) => count($g['members'] ?? []), $groups)) ?></div>
        <div class="stat-foot">Keanggotaan terverifikasi</div>
    </article>
    <article class="stat-card stat-card--access">
        <div class="stat-label">PERAN AKSES</div>
        <div class="stat-number stat-number--role"><?= $teacher ? 'DOSEN PENGAMPU' : 'MAHASISWA' ?></div>
        <div class="stat-foot">Data dibatasi sesuai hak akses</div>
    </article>
</div>

<div class="team-layout team-layout--single">
    <section class="panel teams-list-panel">
        <div class="panel-heading">
            <div>
                <div class="panel-title"><?= $teacher ? 'Kelompok dalam Pemantauan' : 'Daftar Kelompok Saya' ?></div>
                <div class="panel-sub"><?= $teacher ? 'Kelompok mahasiswa dari kelas yang kamu ajar' : 'Kelompok yang kamu ikuti di setiap kelas' ?></div>
            </div>
            <span class="pill purple class-count-badge teams-count-badge"><?= count($groups) ?> total</span>
        </div>

        <?php if (!$groups): ?>
            <div class="empty-state team-empty-state">
                <span class="empty-illustration" aria-hidden="true"><?= $teamIcon('users', 28) ?></span>
                <b><?= $teacher ? 'Belum ada kelompok di kelasmu' : 'Kamu belum tergabung ke kelompok' ?></b>
                <p>
                    <?= $teacher
                        ? 'Kelompok yang dibentuk di kelas pengajaranmu akan muncul di sini. Kamu juga dapat membentuk kelompok melalui halaman Detail Kelas.'
                        : ($canStudentAct
                            ? 'Klik dropdown "Kelompok" di kanan atas untuk bergabung menggunakan kode undangan atau membuat kelompok baru.'
                            : e($createDisabledReason !== '' ? $createDisabledReason : $joinDisabledReason))
                    ?>
                </p>
                <div class="team-empty-actions">
                    <?php if ($teacher): ?>
                        <a class="btn primary" href="classes.php">Buka Kelas Saya →</a>
                    <?php elseif ($canStudentAct): ?>
                        <?php if ($canCreateGroup): ?>
                            <button class="btn primary" type="button" data-team-modal-open="createGroupModal">＋ Buat Kelompok</button>
                        <?php endif; ?>
                        <?php if ($canJoinGroup): ?>
                            <button class="btn secondary" type="button" data-team-modal-open="joinGroupModal">Gabung Kelompok</button>
                        <?php endif; ?>
                    <?php else: ?>
                        <a class="btn primary" href="classes.php">Buka Kelas Saya →</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <div class="team-cards-grid">
            <?php foreach ($groups as $g): ?>
                <?php
                    $members = $g['members'] ?? [];
                    $code = group_invite_code($g);
                    $pm = $g['project_manager'] ?? null;
                    $isPm = $pm && strtolower((string) ($pm['user_id'] ?? '')) === strtolower((string) $user['id']);
                    $className = $g['parent_class_name'] ?: ($g['course'] ?: 'Kelas Perkuliahan');
                    $semesterLabel = fs_format_semester_label($g['semester'] ?? null);
                    $academicYear = trim((string) ($g['academic_year'] ?? ''));
                    $canSeeCode = $teacher || in_array(strtolower((string) $user['id']), array_map('strtolower', $g['member_ids'] ?? []), true);
                ?>
                <article class="group-card">
                    <div class="group-card-head">
                        <div class="group-symbol" aria-hidden="true"><?= $teamIcon('users', 18) ?></div>
                        <div class="group-main">
                            <div class="group-title-row">
                                <h3><?= e($g['name']) ?></h3>
                                <div class="group-status-badges">
                                    <span class="status-badge good">Aktif</span>
                                    <?php if ($isPm): ?>
                                        <span class="pill purple">PM</span>
                                    <?php elseif (!$teacher): ?>
                                        <span class="pill blue-pill">Anggota</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="group-class-meta">
                                <span class="group-class-name"><?= e($className) ?></span>
                                <span class="group-class-sep" aria-hidden="true">·</span>
                                <span class="group-class-term"><?= e($semesterLabel) ?><?= $academicYear !== '' ? ' (' . e($academicYear) . ')' : '' ?></span>
                            </div>
                        </div>
                    </div>

                    <div class="group-meta-grid">
                        <div class="group-pm-card">
                            <div class="group-section-label">PROJECT MANAGER</div>
                            <div class="group-pm-row">
                                <strong class="group-pm-name"><?= e($pm ? $pm['name'] : 'Belum ditetapkan') ?></strong>
                                <span class="group-pm-badge"><?= $teamIcon('star', 12) ?> <span><?= $pm ? 'Project Manager' : 'Belum ada PM' ?></span></span>
                            </div>
                            <?php if ($pm && !empty($pm['nim_nip']) && $canSeeCode): ?>
                                <div class="group-pm-nim">NIM: <?= e($pm['nim_nip']) ?></div>
                            <?php endif; ?>
                        </div>

                        <?php if ($canSeeCode): ?>
                            <div class="group-invite-card">
                                <div class="group-section-label">KODE UNDANGAN</div>
                                <div class="group-invite-row">
                                    <code class="group-invite-val"><?= e($code) ?></code>
                                    <button
                                        class="btn secondary small group-copy-btn"
                                        type="button"
                                        data-copy="<?= e($code) ?>"
                                        data-copy-message="Kode berhasil disalin"
                                        data-copy-feedback="Tersalin"
                                        aria-label="Salin kode undangan <?= e($code) ?>"
                                        title="Salin kode undangan">
                                        <?= $teamIcon('copy', 14) ?>
                                        <span data-copy-label>Salin Kode</span>
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="group-members-section">
                        <div class="group-members-head">
                            <span>ANGGOTA KELOMPOK</span>
                            <span class="group-members-count"><?= count($members) ?> anggota</span>
                        </div>
                        <?php if (!$members): ?>
                            <p class="group-members-empty">Belum ada anggota terdaftar.</p>
                        <?php else: ?>
                            <div class="group-member-list">
                                <?php foreach ($members as $m): ?>
                                    <?php
                                    $mIsPm = ($m['role_in_group'] ?? '') === 'ketua';
                                    $mUid = (string) ($m['user_id'] ?? '');
                                    $mName = (string) ($m['name'] ?? 'Anggota');
                                    $canRemoveMember = ($teacher || $isPm) && !$mIsPm && valid_uuid($mUid);
                                    ?>
                                    <span class="member-chip <?= $mIsPm ? 'chip-pm' : '' ?>">
                                        <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($mName !== '' ? $mName : '?', 0, 1))) ?></span>
                                        <span class="chip-label">
                                            <span class="chip-name"><?= e($mName) ?></span>
                                            <span class="member-role-tag <?= $mIsPm ? 'is-pm' : '' ?>"><?= $mIsPm ? 'PM' : 'Anggota' ?></span>
                                        </span>
                                        <?php if ($canRemoveMember): ?>
                                            <button
                                                type="button"
                                                class="chip-remove"
                                                data-remove-member-open
                                                data-team-id="<?= e($g['id']) ?>"
                                                data-team-name="<?= e($g['name']) ?>"
                                                data-member-id="<?= e($mUid) ?>"
                                                data-member-name="<?= e($mName) ?>"
                                                aria-label="Keluarkan <?= e($mName) ?> dari <?= e($g['name']) ?>"
                                                title="Keluarkan <?= e($mName) ?>">
                                                <?= $teamIcon('user-minus', 13) ?>
                                            </button>
                                        <?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="group-card-foot team-card-footer">
                        <div class="group-foot-links">
                            <?php if (!empty($g['parent_group_id'])): ?>
                                <a class="text-link" href="class_detail.php?id=<?= urlencode((string) $g['parent_group_id']) ?>">
                                    Detail Kelas →
                                </a>
                                <?php if ($teacher || $isPm): ?>
                                    <a class="text-link" href="class_detail.php?id=<?= urlencode((string) $g['parent_group_id']) ?>#teams">
                                        Kelola Anggota ↗
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($isPm): ?>
                                <span class="team-pm-leave-hint" title="Project Manager tidak dapat keluar sebelum peran PM dialihkan oleh Dosen">
                                    <?= $teamIcon('info', 13) ?>
                                    <span>Peran PM aktif — alihkan PM lewat Dosen sebelum keluar</span>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="group-foot-actions">
                            <?php if (!$teacher && !$isPm): ?>
                                <button
                                    class="btn danger-outline small team-foot-btn"
                                    type="button"
                                    data-leave-team-open
                                    data-team-id="<?= e($g['id']) ?>"
                                    data-team-name="<?= e($g['name']) ?>">
                                    <?= $teamIcon('log-out', 14) ?>
                                    <span>Keluar dari Kelompok</span>
                                </button>
                            <?php endif; ?>
                            <a class="btn secondary small" href="team_detail.php?id=<?= urlencode($g['id']) ?>">
                                Detail Kelompok ↗
                            </a>
                            <a class="btn primary small" href="tasks.php?group=<?= urlencode($g['id']) ?>">
                                Tugas WBS →
                            </a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if (!$teacher): ?>
    <!-- MODAL GABUNG KELOMPOK -->
    <div class="modal-overlay" id="joinGroupModal" hidden>
        <div class="modal-box">
            <div class="modal-head">
                <div>
                    <h3>Gabung Kelompok</h3>
                    <small>Masukkan kode undangan kelompok dari teman sekelasmu.</small>
                </div>
                <button class="modal-close" type="button" data-modal-close="joinGroupModal" aria-label="Tutup">✕</button>
            </div>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="join">
                <div class="modal-body">
                    <div class="form-group">
                        <label for="joinGroupCode">Kode Undangan Kelompok <span class="text-danger">*</span></label>
                        <input id="joinGroupCode" name="code" required maxlength="25" style="text-transform:uppercase; font-weight:700; letter-spacing:0.05em;" placeholder="Contoh: TIM-A8K29X">
                        <small class="muted" style="display:block; margin-top:6px;">
                            Pastikan kamu sudah bergabung ke kelas yang sama. Satu mahasiswa maksimal satu kelompok per kelas.
                        </small>
                    </div>
                </div>
                <div class="modal-foot">
                    <button class="btn secondary" type="button" data-modal-close="joinGroupModal">Batal</button>
                    <button class="btn primary" type="submit">Gabung Kelompok →</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL BUAT KELOMPOK BARU -->
    <div class="modal-overlay" id="createGroupModal" hidden>
        <div class="modal-box">
            <div class="modal-head">
                <div>
                    <h3>Buat Kelompok Baru</h3>
                    <small>Bentuk kelompok baru dalam kelas yang kamu ikuti.</small>
                </div>
                <button class="modal-close" type="button" data-modal-close="createGroupModal" aria-label="Tutup">✕</button>
            </div>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="create">
                <div class="modal-body">
                    <div class="form-group">
                        <label for="create-group-class">Pilih Kelas Perkuliahan <span class="text-danger">*</span></label>
                        <?php $preselectedClassId = trim((string) ($_GET['class_id'] ?? '')); ?>
                        <select id="create-group-class" name="class_id" required>
                            <option value="">-- Pilih Kelas --</option>
                            <?php foreach ($myClasses as $mc): ?>
                                <?php $alreadyInClass = isset($joinedClassIds[strtolower((string) ($mc['id'] ?? ''))]); ?>
                                <option value="<?= e($mc['id']) ?>" <?= $alreadyInClass ? 'disabled' : '' ?> <?= (!$alreadyInClass && ($preselectedClassId === (string) $mc['id'] || count($joinableClasses) === 1)) ? 'selected' : '' ?>>
                                    <?= e($mc['name']) ?><?= $alreadyInClass ? ' (Sudah memiliki kelompok)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="create-group-name">Nama Kelompok <span class="text-danger">*</span></label>
                        <input id="create-group-name" name="name" required maxlength="150" placeholder="Contoh: Kelompok 01 - Smart App">
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="create-group-desc">Deskripsi Proyek (Opsional)</label>
                        <textarea id="create-group-desc" name="description" rows="3" placeholder="Topik atau gambaran proyek kelompok..."></textarea>
                        <small class="muted" style="display:block; margin-top:6px;">
                            Kamu otomatis menjadi anggota dan Project Manager (ketua) kelompok ini.
                        </small>
                    </div>
                </div>
                <div class="modal-foot">
                    <button class="btn secondary" type="button" data-modal-close="createGroupModal">Batal</button>
                    <button class="btn primary" type="submit" <?= !$canCreateGroup ? 'disabled' : '' ?>>＋ Buat Kelompok</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php if (!$teacher): ?>
    <!-- MODAL KONFIRMASI KELUAR KELOMPOK -->
    <div class="modal-overlay" id="leaveTeamModal" hidden>
        <div class="modal-box">
            <div class="modal-head">
                <div>
                    <h3>Keluar dari Kelompok</h3>
                    <small>Konfirmasi keluar dari keanggotaan kelompok kolaborasi.</small>
                </div>
                <button class="modal-close" type="button" data-modal-close="leaveTeamModal" aria-label="Tutup">
                    <?= $teamIcon('x', 15) ?>
                </button>
            </div>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="leave_team">
                <input type="hidden" name="team_id" id="leaveTeamId" value="">
                <div class="modal-body">
                    <div class="modal-confirm-card">
                        <div class="modal-confirm-row">
                            <span>Kelompok</span>
                            <strong id="leaveTeamName">-</strong>
                        </div>
                    </div>
                    <p class="modal-confirm-note">
                        Kamu akan keluar dari daftar anggota aktif kelompok ini. Seluruh riwayat kontribusi (WEI V1, Shadow V2, dan telemetry) tetap tersimpan untuk kebutuhan audit.
                    </p>
                </div>
                <div class="modal-foot">
                    <button class="btn secondary" type="button" data-modal-close="leaveTeamModal">Batal</button>
                    <button class="btn danger" type="submit">Keluar dari Kelompok</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<!-- MODAL KONFIRMASI KELUARKAN ANGGOTA (PM & DOSEN) -->
<div class="modal-overlay" id="removeMemberModal" hidden>
    <div class="modal-box">
        <div class="modal-head">
            <div>
                <h3>Keluarkan Anggota Kelompok</h3>
                <small>Konfirmasi penghapusan keanggotaan dari kelompok.</small>
            </div>
            <button class="modal-close" type="button" data-modal-close="removeMemberModal" aria-label="Tutup">
                <?= $teamIcon('x', 15) ?>
            </button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="remove_team_member">
            <input type="hidden" name="team_id" id="removeMemberTeamId" value="">
            <input type="hidden" name="user_id" id="removeMemberUserId" value="">
            <div class="modal-body">
                <div class="modal-confirm-card">
                    <div class="modal-confirm-row">
                        <span>Kelompok</span>
                        <strong id="removeMemberTeamName">-</strong>
                    </div>
                    <div class="modal-confirm-row">
                        <span>Anggota</span>
                        <strong id="removeMemberUserName">-</strong>
                    </div>
                </div>
                <p class="modal-confirm-note">
                    Anggota yang dikeluarkan tidak lagi tergabung di kelompok ini, namun riwayat kontribusi dan log aktivitas sebelumnya tetap dipertahankan secara utuh.
                </p>
            </div>
            <div class="modal-foot">
                <button class="btn secondary" type="button" data-modal-close="removeMemberModal">Batal</button>
                <button class="btn danger" type="submit">Keluarkan Anggota</button>
            </div>
        </form>
    </div>
</div>

<?php layout_end(); ?>