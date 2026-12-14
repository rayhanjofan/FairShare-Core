<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/bootstrap.php';

$user = require_login();
$teacher = is_teacher($user);
$teamId = trim((string) ($_GET['id'] ?? $_GET['team_id'] ?? ''));

if (!valid_uuid($teamId)) {
    flash('ID kelompok tidak valid.', 'error');
    redirect('teams.php');
}

// Pemeriksaan Otorisasi Server-Side
if (!fs_can_user_access_team($user, $teamId)) {
    http_response_code(403);
    layout_start('Akses Ditolak', 'teams');
    page_heading('403 FORBIDDEN', 'Akses Ditolak', 'Kamu tidak memiliki hak akses untuk melihat analitik tim ini.');
    echo '<section class="panel"><div class="empty-state"><b>Akses Terbatas</b><p>'
        . ($teacher
            ? 'Kelompok ini tidak berada di bawah kelas yang kamu kelola.'
            : 'Kamu hanya dapat mengakses kelompok tempat kamu terdaftar sebagai anggota.')
        . '</p><a class="btn primary" href="teams.php">Kembali ke Kelompok Saya</a></div></section>';
    layout_end();
    exit;
}

$analytics = fs_get_team_full_analytics($teamId);
if (!$analytics) {
    http_response_code(404);
    layout_start('Kelompok Tidak Ditemukan', 'teams');
    page_heading('WORKSPACE / TIM', 'Kelompok Tidak Ditemukan', 'Data kelompok tidak tersedia di database.');
    echo '<section class="panel"><div class="empty-state"><b>Kelompok Tidak Ditemukan</b><p>Periksa kembali tautan kelompok kamu.</p><a class="btn primary" href="teams.php">Kembali ke Kelompok Saya</a></div></section>';
    layout_end();
    exit;
}

$taskProgress = $analytics['task_progress'];
$tasks = fs_get_task_activity_summary($teamId);
$shadowV2 = fs_get_shadow_v2_dataset($user, require_db(), $teamId);

$pmMember = null;
foreach ($analytics['members'] as $m) {
    if (($m['role_in_group'] ?? '') === 'ketua') {
        $pmMember = $m;
        break;
    }
}
$pmName = $pmMember ? (string) ($pmMember['student_name'] ?? 'Belum ditetapkan') : 'Belum ditetapkan';
$semesterLabel = !empty($analytics['semester']) ? fs_format_semester_label($analytics['semester']) : '';
$academicYear = trim((string) ($analytics['academic_year'] ?? ''));

layout_start('Analitik Tim · ' . $analytics['team_name'], 'teams');

$headingAction = '<div class="team-detail-actions">'
    . '<a class="btn secondary" href="teams.php">← Kelompok</a>'
    . '<a class="btn primary" href="tasks.php?group=' . urlencode($teamId) . '">Kelola Tugas WBS →</a>'
    . ($teacher ? '<a class="btn secondary" href="reports.php?class_id=' . urlencode($analytics['class_id']) . '">Laporan Kelas ↗</a>' : '')
    . '</div>';

$headingDesc = $analytics['class_name']
    . ($semesterLabel !== '' ? ' · ' . $semesterLabel : '')
    . ($academicYear !== '' ? ' (' . $academicYear . ')' : '')
    . ' · PM: ' . $pmName
    . ' · ' . (int) $analytics['member_count'] . ' anggota'
    . ($analytics['lecturer_name'] ? ' · Dosen: ' . $analytics['lecturer_name'] : '');

page_heading(
    'ANALISIS / TEAM ANALYTICS',
    $analytics['team_name'],
    $headingDesc,
    $headingAction
);
?>

<!-- HEADER META & NAVIGASI BAGIAN -->
<nav class="monitoring-tabs team-detail-nav" aria-label="Navigasi bagian analitik tim">
    <a class="monitoring-tab active" href="#anggota-tim">Anggota Tim</a>
    <a class="monitoring-tab" href="#aktivitas-wbs">Aktivitas &amp; Tugas WBS</a>
    <a class="monitoring-tab" href="#wei-v1">WEI V1</a>
    <a class="monitoring-tab" href="#shadow-v2">Shadow V2</a>
</nav>

<!-- RINGKASAN KPI UTAMA -->
<div class="stats-grid four-stats team-detail-kpis">
    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">JUMLAH ANGGOTA</span>
            <span class="stat-icon blue">♧</span>
        </div>
        <div class="stat-number"><?= (int) $analytics['member_count'] ?><small> mahasiswa</small></div>
        <div class="stat-foot">
            <span class="pill blue-pill">PM: <?= e($pmName) ?></span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">TOTAL TUGAS WBS</span>
            <span class="stat-icon green">✓</span>
        </div>
        <div class="stat-number"><?= (int) ($taskProgress['total_tasks'] ?? 0) ?><small> tugas</small></div>
        <div class="stat-foot">
            <span class="pill green-pill"><?= number_format((float) ($taskProgress['completion_percentage'] ?? 0), 1) ?>% selesai</span>
            <span class="muted"><?= (int) ($taskProgress['completed_tasks'] ?? 0) ?> selesai</span>
        </div>
        <div class="mini-progress green-progress" style="margin-top:8px;">
            <span style="width:<?= min(100, (float) ($taskProgress['completion_percentage'] ?? 0)) ?>%"></span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">EVENT VALID WEI V1</span>
            <span class="stat-icon violet">◈</span>
        </div>
        <div class="stat-number"><?= (int) $analytics['wei_eligible_events'] ?><small> / <?= (int) $analytics['total_events'] ?></small></div>
        <div class="stat-foot">
            <span class="pill purple">WEI V1 Resmi</span>
            <span class="muted">Filtered: <?= number_format((float) $analytics['wei_filtered_delta'], 2) ?></span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">EVENT DIEVALUASI V2</span>
            <span class="stat-icon orange">⌁</span>
        </div>
        <div class="stat-number"><?= (int) ($shadowV2['evaluated_count'] ?? 0) ?><small> / <?= (int) ($shadowV2['total_events'] ?? 0) ?></small></div>
        <div class="stat-foot">
            <span class="pill orange-pill"><?= (int) ($shadowV2['v2_valid_count'] ?? 0) ?> V2 valid</span>
            <span class="muted"><?= (int) ($shadowV2['v2_consolidated_count'] ?? 0) ?> digabung</span>
        </div>
    </article>
</div>

<!-- ANGGOTA TIM -->
<section class="panel team-detail-section" id="anggota-tim">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Anggota Tim</div>
            <div class="panel-sub">Daftar anggota terdaftar, peran dalam kelompok, dan identitas akademik sesuai hak akses.</div>
        </div>
        <span class="counter"><?= count($analytics['members']) ?> anggota</span>
    </div>
    <?php if (empty($analytics['members'])): ?>
        <div class="empty-state">
            <b>Belum ada anggota terdaftar</b>
            <p>Undang anggota tim dengan membagikan kode undangan kelompok.</p>
        </div>
    <?php else: ?>
        <div class="team-detail-roster">
            <?php foreach ($analytics['members'] as $m): ?>
                <?php $isPm = ($m['role_in_group'] ?? '') === 'ketua'; ?>
                <div class="roster-chip <?= $isPm ? 'is-pm' : '' ?>">
                    <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) ($m['student_name'] ?? '?'), 0, 1))) ?></span>
                    <div class="roster-meta">
                        <div class="roster-name">
                            <strong><?= e($m['student_name']) ?></strong>
                            <span class="member-role-tag <?= $isPm ? 'is-pm' : '' ?>"><?= $isPm ? 'Project Manager' : 'Anggota' ?></span>
                        </div>
                        <small class="muted"><?= !empty($m['nim_nip']) ? 'NIM: ' . e($m['nim_nip']) : 'Identitas terverifikasi' ?></small>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<!-- TABEL KONTRIBUSI & WEI V1 -->
<section class="panel team-detail-section" id="wei-v1">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Kontribusi &amp; Weighted Effort Index (WEI V1)</div>
            <div class="panel-sub">WEI V1 adalah perhitungan kontribusi resmi kelompok yang menjadi dasar penilaian akademik aktif.</div>
        </div>
        <div class="team-detail-heading-badges">
            <span class="status-pill success">WEI V1 — Perhitungan Resmi</span>
            <span class="counter"><?= count($analytics['members']) ?> anggota</span>
        </div>
    </div>

    <?php if (empty($analytics['members'])): ?>
        <div class="empty-state">
            <b>Belum ada anggota terdaftar</b>
            <p>Undang anggota tim dengan membagikan kode undangan kelompok.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table team-wei-table">
                <thead>
                    <tr>
                        <th class="sticky-col">Anggota</th>
                        <th>NIM</th>
                        <th>Jabatan</th>
                        <th>Google Docs &amp; GitHub</th>
                        <th class="num-col">Raw Delta</th>
                        <th class="num-col">Filtered (Total / WEI)</th>
                        <th class="num-col">Aktivitas Valid</th>
                        <th>Skor WEI V1</th>
                        <th>Status Aktivitas</th>
                        <th>Aktivitas Terakhir</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($analytics['members'] as $m): ?>
                        <?php $isPm = ($m['role_in_group'] ?? '') === 'ketua'; ?>
                        <tr>
                            <td class="sticky-col">
                                <div class="wei-member-cell">
                                    <strong><?= e($m['student_name']) ?></strong>
                                    <?php if ($isPm): ?>
                                        <span class="group-pm-badge">★ PM</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="nowrap-cell"><?= e($m['nim_nip'] ?: '—') ?></td>
                            <td class="nowrap-cell">
                                <span class="status-badge <?= $isPm ? 'good' : '' ?>">
                                    <?= $isPm ? 'Project Manager' : 'Anggota' ?>
                                </span>
                            </td>
                            <td>
                                <div class="source-summary-pills">
                                    <span class="pill blue-pill">Docs: <?= (int) $m['gdocs_events'] ?></span>
                                    <span class="pill purple">Git: <?= (int) $m['github_events'] ?></span>
                                    <span class="muted">Total: <?= (int) $m['total_events'] ?></span>
                                </div>
                            </td>
                            <td class="num-col nowrap-cell"><?= number_format((float) $m['total_raw_delta'], 2) ?></td>
                            <td class="num-col">
                                <div class="delta-group">
                                    <strong>WEI: <?= number_format((float) $m['wei_filtered_delta'], 2) ?></strong>
                                    <small class="muted">Total: <?= number_format((float) $m['total_filtered_delta'], 2) ?> · <?= (int) $m['wei_eligible_events'] ?> event</small>
                                </div>
                            </td>
                            <td class="num-col nowrap-cell">
                                <?php if ($m['valid_events'] > 0): ?>
                                    <span class="status-pill success">✓ <?= (int) $m['valid_events'] ?></span>
                                <?php else: ?>
                                    <span class="status-pill muted">0</span>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap-cell">
                                <?php if ($analytics['has_sufficient_data']): ?>
                                    <div class="wei-score-cell">
                                        <div class="mini-progress">
                                            <span style="width:<?= min(100, (float) $m['wei_percentage']) ?>%"></span>
                                        </div>
                                        <strong class="wei-score-val"><?= number_format((float) $m['wei_percentage'], 1) ?>%</strong>
                                    </div>
                                <?php else: ?>
                                    <span class="muted">Belum cukup data</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="status-badge <?= e($m['status_class']) ?>" title="<?= e($m['status_label']) ?>">
                                    <?= e($m['status_label']) ?>
                                </span>
                            </td>
                            <td class="nowrap-cell">
                                <small class="muted">
                                    <?= !empty($m['last_activity_at']) ? e(fs_format_utc_to_jakarta((string) $m['last_activity_at'], 'd M Y H:i')) . ' WIB' : '—' ?>
                                </small>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="wei-integrity-note">
            💡 <b>Catatan Integritas WEI V1:</b> Anggota yang belum mempunyai aktivitas valid tetap ditampilkan dengan status <i>Belum memiliki aktivitas tervalidasi</i>. WEI V1 merupakan indikator resmi distribusi aktivitas kolaboratif pada tugas terbobot kelompok, bukan penilaian mutlak atas usaha, durasi, maupun kualitas pengerjaan.
        </div>
    <?php endif; ?>
</section>

<!-- AKTIVITAS & TUGAS WBS KELOMPOK -->
<section class="panel team-detail-section" id="aktivitas-wbs">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Aktivitas &amp; Tugas WBS Kelompok</div>
            <div class="panel-sub">Ringkasan progres tugas WBS, tautan dokumen atau repositori, dan aktivitas kontribusi yang tercatat pada setiap tugas.</div>
        </div>
        <span class="counter"><?= count($tasks) ?> tugas</span>
    </div>

    <div class="stats-grid four-stats wbs-status-strip">
        <article class="stat-card wbs-mini-card">
            <span class="stat-label">BELUM DIKERJAKAN (TODO)</span>
            <div class="stat-number" style="color:#64748b;"><?= (int) ($taskProgress['todo_tasks'] ?? 0) ?> <small>tugas</small></div>
        </article>
        <article class="stat-card wbs-mini-card">
            <span class="stat-label">SEDANG DIKERJAKAN</span>
            <div class="stat-number" style="color:#3b82f6;"><?= (int) ($taskProgress['in_progress_tasks'] ?? 0) ?> <small>tugas</small></div>
        </article>
        <article class="stat-card wbs-mini-card">
            <span class="stat-label">DALAM REVIEW</span>
            <div class="stat-number" style="color:#8b5cf6;"><?= (int) ($taskProgress['review_tasks'] ?? 0) ?> <small>tugas</small></div>
        </article>
        <article class="stat-card wbs-mini-card">
            <span class="stat-label">SELESAI (DONE)</span>
            <div class="stat-number" style="color:#10b981;"><?= (int) ($taskProgress['completed_tasks'] ?? 0) ?> <small>tugas</small></div>
        </article>
    </div>

    <?php if (empty($tasks)): ?>
        <div class="empty-state">
            <b>Belum ada tugas WBS</b>
            <p>Kelompok ini belum memiliki tugas. Buat tugas di halaman WBS Tugas.</p>
            <a class="btn primary" href="tasks.php?group=<?= urlencode($teamId) ?>#new-task">Buat Tugas Pertama</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table team-wbs-table">
                <thead>
                    <tr>
                        <th class="sticky-col">Judul Tugas</th>
                        <th>Jenis</th>
                        <th class="num-col">Bobot</th>
                        <th>Status</th>
                        <th class="nowrap-cell">Target Minggu</th>
                        <th class="num-col">Total Event</th>
                        <th>Docs / Git</th>
                        <th class="num-col">Valid</th>
                        <th class="num-col">Raw / Filtered Delta</th>
                        <th class="num-col">Kontributor</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tasks as $t): ?>
                        <tr>
                            <td class="sticky-col wbs-title-cell">
                                <strong><?= e($t['task_title']) ?></strong>
                                <?php if (!empty($t['resource_title'])): ?>
                                    <small class="wbs-resource-text" title="<?= e((string) ($t['resource_url'] ?? $t['resource_title'])) ?>">
                                        Resource: <?= e($t['resource_title']) ?>
                                    </small>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap-cell">
                                <span class="pill <?= $t['task_type'] === 'gdocs' ? 'blue-pill' : ($t['task_type'] === 'github' ? 'purple' : '') ?>">
                                    <?= e(strtoupper((string) $t['task_type'])) ?>
                                </span>
                            </td>
                            <td class="num-col nowrap-cell"><strong><?= (int) $t['weight'] ?>×</strong></td>
                            <td class="nowrap-cell">
                                <span class="status-badge <?= $t['task_status'] === 'done' ? 'good' : ($t['task_status'] === 'in_progress' ? 'waiting' : '') ?>">
                                    <?= e(ui_task_status((string) $t['task_status'])) ?>
                                </span>
                            </td>
                            <td class="nowrap-cell">Minggu <?= (int) $t['target_week'] ?></td>
                            <td class="num-col nowrap-cell"><strong><?= (int) $t['total_events'] ?></strong></td>
                            <td class="nowrap-cell">
                                <div class="source-summary-pills">
                                    <span class="pill blue-pill">Docs: <?= (int) $t['gdocs_events'] ?></span>
                                    <span class="pill purple">Git: <?= (int) $t['github_events'] ?></span>
                                </div>
                            </td>
                            <td class="num-col nowrap-cell">
                                <span class="status-pill <?= (int) $t['valid_events'] > 0 ? 'success' : 'muted' ?>">✓ <?= (int) $t['valid_events'] ?></span>
                            </td>
                            <td class="num-col nowrap-cell">
                                <?= number_format((float) $t['total_raw_delta'], 1) ?> / <strong><?= number_format((float) $t['total_filtered_delta'], 1) ?></strong>
                            </td>
                            <td class="num-col nowrap-cell"><?= (int) $t['identified_members'] ?> orang</td>
                            <td class="nowrap-cell">
                                <a class="btn secondary small" href="task_detail.php?id=<?= urlencode((string) $t['task_id']) ?>">
                                    Detail Tugas →
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
echo fs_render_shadow_v2_panel($shadowV2, [
    'show_comparison' => true,
    'show_detail' => true,
    'max_detail_rows' => 25,
]);
layout_end();
?>
