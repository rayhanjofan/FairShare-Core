<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}

require_once FS_ROOT . '/includes/bootstrap.php';
$user = require_login();
$userId = (string) $user['id'];
$groups = visible_groups($user);
$items = all_telemetry($userId);

// Hitung metrik validasi dan delta
$validCount = 0;
$pendingCount = 0;
$rejectedCount = 0;
$manualCount = 0;
$totalRawDelta = 0.0;
$totalFilteredDelta = 0.0;
$totalEvents = count($items);
$weiEligibleEvents = 0;
$weiFilteredDelta = 0.0;

// Ambil metrik teragregasi dari view resmi v_team_contribution_summary jika terdaftar di kelompok
$primaryGroup = $groups[0] ?? null;
$dbContrib = null;
if ($primaryGroup) {
    $primaryGid = (string) $primaryGroup['id'];
    $dbContrib = fs_get_user_team_contribution($primaryGid, $userId);
}

if ($dbContrib) {
    $validCount = (int) $dbContrib['valid_events'];
    $pendingCount = (int) $dbContrib['pending_events'];
    $rejectedCount = (int) $dbContrib['rejected_events'];
    $manualCount = (int) $dbContrib['manual_test_events'];
    $totalRawDelta = (float) $dbContrib['total_raw_delta'];
    $totalFilteredDelta = (float) $dbContrib['total_filtered_delta'];
    $totalEvents = (int) ($dbContrib['total_events'] ?? 0);
    $weiEligibleEvents = (int) ($dbContrib['wei_eligible_events'] ?? 0);
    $weiFilteredDelta = (float) ($dbContrib['wei_filtered_delta'] ?? 0.0);
} else {
    // Fallback: hitung dari log telemetri jika belum memiliki record di view
    foreach ($items as $item) {
        $meta = $item['metadata'] ?? [];
        $entryMode = (string) ($meta['entry_mode'] ?? '');
        $valStatus = strtolower(trim((string) ($meta['validation_status'] ?? '')));

        if ($entryMode === 'manual_test') {
            $manualCount++;
        } else {
            $totalRawDelta += (float) ($item['raw_delta'] ?? 1.0);
            if ($valStatus === 'valid' || $valStatus === 'terverifikasi') {
                $validCount++;
                $totalFilteredDelta += (float) ($item['filtered_delta'] ?? 0.0);
            } elseif ($valStatus === 'pending' || $valStatus === 'menunggu kalibrasi bobot') {
                $pendingCount++;
            } else {
                $rejectedCount++;
            }
        }
    }
}

// Hitung WEI overview pengguna
$weiOverview = fs_member_wei_overview($userId);

$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $items = array_values(array_filter($items, fn($l) => stripos(($l['title'] ?? '') . ' ' . ($l['source'] ?? ''), $q) !== false));
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fairshare-kontribusi-' . date('Ymd-His') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Aktivitas', 'Kelompok', 'Sumber', 'Tanggal', 'Raw Delta', 'Filtered Delta', 'Status Validasi', 'Detail']);
    foreach ($items as $i) {
        fputcsv($o, [
            $i['title'],
            $i['group_name'] ?? '',
            strtoupper((string) $i['source']),
            $i['date'],
            number_format((float) ($i['raw_delta'] ?? 0), 2),
            number_format((float) ($i['filtered_delta'] ?? 0), 2),
            $i['status'],
            $i['detail'] ?? '',
        ]);
    }
    fclose($o);
    exit;
}

layout_start('Kontribusi Saya', 'contributions');
page_heading(
    'FAIRSHARE / KONTRIBUSI',
    'Kontribusi & Indeks Usaha Saya',
    'Pantau validasi aktivitas pengerjaan, Raw Delta, Filtered Delta, dan Weighted Effort Index (WEI).',
    button('↓ Ekspor CSV', 'contributions.php?export=csv', 'secondary')
);
?>

<div class="stats-grid four-stats" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:16px; margin-bottom:24px;">
    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">WEIGHTED EFFORT INDEX</span>
            <span class="stat-icon violet">◈</span>
        </div>
        <div class="stat-number">
            <?php if ($weiOverview['has_sufficient_data']): ?>
                <?= number_format((float) $weiOverview['overall_wei'], 1) ?><small>%</small>
            <?php else: ?>
                <span style="font-size:18px; font-weight:700; color:#64748b;">Belum cukup data</span>
            <?php endif; ?>
        </div>
        <div class="stat-foot">
            <span class="pill <?= $weiOverview['has_sufficient_data'] ? 'purple' : 'waiting' ?>">
                <?= $weiOverview['has_sufficient_data'] ? 'Tervalidasi Resmi' : 'Menunggu Aktivitas' ?>
            </span>
            <span class="muted">Berdasarkan bobot tugas tim</span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">FILTERED DELTA</span>
            <span class="stat-icon green">✓</span>
        </div>
        <div class="stat-number">
            <?= number_format($totalFilteredDelta, 2) ?><small> delta</small>
        </div>
        <div class="stat-foot">
            <span class="pill green-pill">Lolos Validasi</span>
            <span class="muted"><?= $validCount ?> event tervalidasi</span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">RAW DELTA</span>
            <span class="stat-icon blue">⌁</span>
        </div>
        <div class="stat-number">
            <?= number_format($totalRawDelta, 2) ?><small> raw</small>
        </div>
        <div class="stat-foot">
            <span class="pill blue-pill">Total Terdeteksi</span>
            <span class="muted">Dari Google Docs / GitHub</span>
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-top">
            <span class="stat-label">STATUS AUDIT AKTIVITAS</span>
            <span class="stat-icon orange">⚖</span>
        </div>
        <div class="stat-number" style="font-size:16px; line-height:1.4; padding-top:4px;">
            <span style="color:#10b981; font-weight:800;">✓ <?= $validCount ?> Valid</span> · 
            <span style="color:#f59e0b; font-weight:800;">⏳ <?= $pendingCount ?> Pending</span><br>
            <span style="color:#ef4444; font-weight:800;">✕ <?= $rejectedCount ?> Ditolak</span> · 
            <span style="color:#64748b; font-weight:700;">⚙ <?= $manualCount ?> Uji</span>
        </div>
        <div class="stat-foot">
            <span class="muted">Rincian status audit transparan</span>
        </div>
    </article>
</div>

<!-- PANEL PERBANDINGAN KONTRIBUSI KELOMPOK -->
<?php if ($groups): ?>
    <section class="panel contrib-comparison-panel" style="margin-bottom:24px;">
        <div class="panel-heading">
            <div>
                <div class="panel-title">Perbandingan Kontribusi Anggota Kelompok</div>
                <div class="panel-sub">Distribusi kontribusi relatif seluruh anggota berdasarkan tugas berbobot kelompok.</div>
            </div>
            <span class="pill purple contrib-count-badge"><?= count($groups) ?> kelompok aktif</span>
        </div>

        <div class="contrib-groups-grid">
            <?php foreach ($groups as $grp): ?>
                <?php
                $gid = (string) $grp['id'];
                $gWei = fs_calculate_group_wei($gid);
                $hasData = $gWei['has_sufficient_data'];
                ?>
                <div class="contrib-group-box">
                    <div class="contrib-group-head">
                        <div>
                            <b class="contrib-group-name"><?= e($grp['name']) ?></b>
                            <div class="contrib-group-meta">
                                <?= $gWei['valid_tasks_count'] ?> tugas aktif dinilai (Total bobot: <?= $gWei['total_evaluated_weight'] ?>)
                            </div>
                        </div>
                        <span class="status-badge <?= $hasData ? 'good' : 'waiting' ?>" style="font-size:10px;">
                            <?= $hasData ? 'Data Cukup' : 'Belum Cukup Data' ?>
                        </span>
                    </div>

                    <?php if (!$hasData): ?>
                        <div class="contrib-empty-box">
                            Belum ada aktivitas Google Docs tervalidasi pada tugas kelompok ini.
                        </div>
                    <?php else: ?>
                        <div class="contrib-members-list">
                            <?php foreach ($gWei['members'] as $mUid => $mInfo): ?>
                                <?php
                                $isMe = ($mUid === $userId);
                                $weiPct = $mInfo['wei_percent'] !== null ? round((float) $mInfo['wei_percent'], 1) : 0.0;
                                ?>
                                <div class="contrib-member-row<?= $isMe ? ' is-me' : '' ?>">
                                    <div class="contrib-member-top">
                                        <div class="contrib-member-identity">
                                            <b class="contrib-member-name">
                                                <?= e($mInfo['name']) ?> <?= $isMe ? '(Saya)' : '' ?>
                                            </b>
                                            <span class="contrib-member-role">
                                                <?= $mInfo['role_in_group'] === 'ketua' ? '👑 PM' : 'Anggota' ?>
                                            </span>
                                        </div>
                                        <b class="contrib-member-wei">
                                            <?= number_format($weiPct, 1) ?>%
                                        </b>
                                    </div>
                                    <div class="mini-progress contrib-member-progress">
                                        <span style="width:<?= min(100, $weiPct) ?>%; background:<?= $isMe ? '#6366f1' : '#10b981' ?>;"></span>
                                    </div>
                                    <div class="contrib-member-metrics">
                                        <span>Filtered: <b><?= number_format($mInfo['filtered_delta_total'], 1) ?></b></span>
                                        <span>Raw: <b><?= number_format($mInfo['raw_delta_total'], 1) ?></b></span>
                                        <span>Valid: <b><?= $mInfo['valid_events_count'] ?></b> event</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<!-- RIWAYAT AKTIVITAS & AUDIT TELEMETRI -->
<section class="panel">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Riwayat Kontribusi & Validasi Telemetri</div>
            <div class="panel-sub">Aktivitas keseluruhan: <?= $totalEvents ?> event, <?= number_format($totalFilteredDelta, 2) ?> filtered delta. Memenuhi syarat WEI: <?= $weiEligibleEvents ?> event, <?= number_format($weiFilteredDelta, 2) ?> filtered delta.</div>
        </div>
        <form class="search-form" method="get">
            <input name="q" value="<?= e($q) ?>" placeholder="Cari aktivitas atau sumber...">
            <button class="btn secondary">Cari</button>
        </form>
    </div>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Aktivitas</th>
                    <th>Kelompok</th>
                    <th>Sumber</th>
                    <th>Waktu</th>
                    <th>Raw Delta</th>
                    <th>Filtered Delta</th>
                    <th>Status Validasi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$items): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <span class="empty-illustration">◈</span>
                                <b>Belum ada telemetri tercatat</b>
                                <p>Aktivitas Google Docs akan muncul setelah dokumen dihubungkan ke tugas dan disinkronkan.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $i): ?>
                        <?php
                        $valStatus = $i['validation_status'] ?? '';
                        $badgeClass = 'waiting';
                        if ($valStatus === 'valid' || $valStatus === 'terverifikasi') {
                            $badgeClass = 'good';
                        } elseif ($valStatus === 'rejected' || $valStatus === 'duplicate') {
                            $badgeClass = 'danger';
                        } elseif (($i['metadata']['entry_mode'] ?? '') === 'manual_test') {
                            $badgeClass = '';
                        }
                        ?>
                        <tr>
                            <td>
                                <div class="table-main">
                                    <span class="table-icon">◈</span>
                                    <div class="telemetry-activity-text">
                                        <b class="telemetry-activity-title"><?= e($i['title']) ?></b>
                                        <?php if (!empty($i['detail'])): ?>
                                            <div class="telemetry-activity-desc"><?= e($i['detail']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td><?= e($i['group_name'] ?? '—') ?></td>
                            <td>
                                <span class="source-label" style="text-transform:uppercase; font-size:10px;">
                                    <?= e($i['source']) ?>
                                </span>
                            </td>
                            <td><small><?= e(!empty($i['activity_timestamp']) ? fs_format_utc_to_jakarta((string) $i['activity_timestamp'], 'd M Y') : format_date($i['date'])) ?></small></td>
                            <td><?= number_format((float) ($i['raw_delta'] ?? 1.0), 2) ?></td>
                            <td><b><?= number_format((float) ($i['filtered_delta'] ?? 0.0), 2) ?></b></td>
                            <td>
                                <span class="status-badge <?= $badgeClass ?>" style="font-size:11px;">
                                    <?= e($i['status']) ?>
                                </span>
                                <?php if (!empty($i['validation_reason'])): ?>
                                    <div style="font-size:10px; color:#ef4444; margin-top:2px;">
                                        <?= e(fs_validation_reason_text($i['validation_reason'])) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- PANEL SIMULASI UJI MANUAL (TIDAK MEMENGARUHI WEI RESMI) -->
<section class="panel task-create-panel" style="margin-top:24px;">
    <div class="panel-heading">
        <div>
            <div class="panel-title">Catatan Telemetri Uji (Simulasi Manual)</div>
            <div class="panel-sub">Gunakan hanya untuk menguji penyimpanan database Supabase. Catatan manual ini diberi tanda khusus dan <b>tidak diperhitungkan dalam evaluasi skor WEI resmi</b>.</div>
        </div>
        <span class="status-badge waiting">Uji Mandiri</span>
    </div>

    <?php if (!$groups): ?>
        <div class="flash error">Buat atau gabung kelompok sebelum mencatat aktivitas uji.</div>
    <?php else: ?>
        <form method="post" action="actions/add_telemetry.php" class="form-grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <div class="field-wide">
                <label>Deskripsi aktivitas uji <span class="text-danger">*</span></label>
                <input name="title" maxlength="50" required placeholder="Contoh: Pengujian koneksi Supabase">
            </div>
            <div>
                <label>Kelompok <span class="text-danger">*</span></label>
                <select name="group_id" required>
                    <?php foreach ($groups as $g): ?>
                        <option value="<?= e($g['id']) ?>"><?= e($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Jenis sumber yang disimulasikan</label>
                <select name="source">
                    <option value="gdocs">Google Docs</option>
                    <option value="github">GitHub</option>
                </select>
            </div>
            <div>
                <label>Delta uji (0–100)</label>
                <input type="number" name="points" min="0" max="100" step="0.01" value="1" required>
            </div>
            <div class="field-actions">
                <button class="btn secondary" type="submit">Simpan Catatan Uji Manual →</button>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php
$shadowV2 = fs_get_shadow_v2_dataset(
    $user,
    require_db(),
    $primaryGroup ? (string) $primaryGroup['id'] : null,
    $userId
);
echo fs_render_shadow_v2_panel($shadowV2, [
    'show_comparison' => true,
    'show_detail' => true,
    'max_detail_rows' => 25,
]);
?>

<div class="factor-callout wei-disclaimer-callout">
    <span class="wei-disclaimer-icon" aria-hidden="true">⚖</span>
    <p><b>Batasan Penilaian FairShare:</b> Weighted Effort Index (WEI) adalah indikator proporsi kontribusi aktivitas kolaboratif yang berhasil dikumpulkan dan divalidasi FairShare, bukan ukuran mutlak kualitas pekerjaan maupun nilai akademik otomatis mahasiswa.</p>
</div>

<?php layout_end(); ?>
