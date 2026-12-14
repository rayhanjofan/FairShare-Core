<?php
declare(strict_types=1);

/**
 * FairShare Shadow Validation V2 — Read-Only Analytics & UI Helper
 *
 * ATURAN KETAT:
 * - Read-only terhadap telemetry_logs, WEI V1, dan algoritma validation_v2.php.
 * - TIDAK pernah mengubah nilai WEI V1 resmi.
 * - TIDAK menghitung event tanpa metadata `_fairshare_validation_v2` sebagai event yang sudah dievaluasi V2.
 * - Role-based visibility mengikuti kelompok yang diizinkan oleh visible_groups($user).
 */

require_once __DIR__ . '/validation_v2.php';
require_once __DIR__ . '/v2_event_monitor.php';

/**
 * Muat dataset Shadow Validation V2 secara aman berdasarkan hak akses role pengguna.
 *
 * @param array<string, mixed> $user
 * @param PDO $pdo
 * @param string|null $scopedTeamId Jika diisi, batasi hanya pada satu tim yang sudah terotorisasi
 * @param string|null $scopedUserId Jika diisi (misal halaman kontribusi pribadi), batasi detail event ke user ini
 * @return array<string, mixed>
 */
function fs_get_shadow_v2_dataset(
    array $user,
    PDO $pdo,
    ?string $scopedTeamId = null,
    ?string $scopedUserId = null,
    ?array $scopedGroupIds = null
): array {
    $groups = visible_groups($user);
    $allowedGroupIds = [];
    $groupNames = [];
    foreach ($groups as $g) {
        $gid = strtolower((string) ($g['id'] ?? ''));
        if ($gid !== '' && valid_uuid($gid)) {
            $allowedGroupIds[] = $gid;
            $groupNames[$gid] = (string) ($g['name'] ?? 'Kelompok');
        }
    }

    if ($scopedTeamId !== null) {
        $scopedNorm = strtolower(trim($scopedTeamId));
        if (!valid_uuid($scopedNorm) || !in_array($scopedNorm, $allowedGroupIds, true)) {
            $allowedGroupIds = [];
        } else {
            $allowedGroupIds = [$scopedNorm];
        }
    } elseif ($scopedGroupIds !== null) {
        $requested = array_map(static fn($id): string => strtolower(trim((string) $id)), $scopedGroupIds);
        $allowedGroupIds = array_values(array_intersect($allowedGroupIds, $requested));
    }

    $empty = [
        'total_events' => 0,
        'evaluated_count' => 0,
        'unevaluated_count' => 0,
        'status_counts' => [
            'valid' => 0,
            'consolidated' => 0,
            'rejected' => 0,
            'pending' => 0,
            'other' => 0,
        ],
        'v1_valid_count' => 0,
        'v2_valid_count' => 0,
        'v2_consolidated_count' => 0,
        'eligibility_changed_count' => 0,
        'wei_comparison' => [],
        'audit_rows' => [],
        'by_group' => [],
    ];

    if ($allowedGroupIds === []) {
        return $empty;
    }

    $placeholders = [];
    $params = [];
    foreach ($allowedGroupIds as $idx => $gid) {
        $ph = ':gid_' . $idx;
        $placeholders[] = $ph;
        $params['gid_' . $idx] = $gid;
    }
    $inClause = implode(', ', $placeholders);

    // Ambil tugas untuk bobot simulasi WEI V2
    $taskStmt = $pdo->prepare("
        SELECT id::text AS id, group_id::text AS group_id, title, COALESCE(weight, 1) AS weight
        FROM public.tasks
        WHERE group_id IN (" . implode(', ', array_map(static fn(string $p): string => "CAST({$p} AS UUID)", $placeholders)) . ")
    ");
    $taskStmt->execute($params);
    $tasks = $taskStmt->fetchAll(PDO::FETCH_ASSOC);
    $taskTitleMap = [];
    foreach ($tasks as $t) {
        $taskTitleMap[strtolower((string) $t['id'])] = (string) ($t['title'] ?? 'Tugas');
    }

    // Ambil anggota kelompok yang diizinkan untuk simulasi WEI V1 vs V2
    $memberStmt = $pdo->prepare("
        SELECT DISTINCT gm.user_id::text AS user_id, u.name
        FROM public.group_members gm
        JOIN public.users u ON u.id = gm.user_id
        WHERE u.role = 'mahasiswa'
          AND gm.group_id IN (" . implode(', ', array_map(static fn(string $p): string => "CAST({$p} AS UUID)", $placeholders)) . ")
        ORDER BY u.name ASC
    ");
    $memberStmt->execute($params);
    $members = $memberStmt->fetchAll(PDO::FETCH_ASSOC);

    // Ambil telemetry_logs pada kelompok yang diizinkan
    $telStmt = $pdo->prepare("
        SELECT
            tl.id::text AS id,
            tl.task_id::text AS task_id,
            tl.group_id::text AS group_id,
            tl.user_id::text AS user_id,
            tl.source,
            tl.external_id,
            tl.activity_timestamp::text AS activity_timestamp,
            tl.raw_delta,
            tl.filtered_delta,
            tl.metadata::text AS metadata_json,
            u.name AS user_name
        FROM public.telemetry_logs tl
        LEFT JOIN public.users u ON u.id = tl.user_id
        WHERE tl.group_id IN (" . implode(', ', array_map(static fn(string $p): string => "CAST({$p} AS UUID)", $placeholders)) . ")
        ORDER BY tl.activity_timestamp DESC, tl.created_at DESC
        LIMIT 500
    ");
    $telStmt->execute($params);
    $rawRows = $telStmt->fetchAll(PDO::FETCH_ASSOC);

    $evaluatedRowsForReport = [];
    $evaluatedCount = 0;
    $unevaluatedCount = 0;
    $statusCounts = [
        'valid' => 0,
        'consolidated' => 0,
        'rejected' => 0,
        'pending' => 0,
        'other' => 0,
    ];
    $v1ValidCount = 0;
    $v2ValidCount = 0;
    $v2ConsolidatedCount = 0;
    $eligibilityChangedCount = 0;
    $auditRows = [];

    $scopedUidNorm = ($scopedUserId !== null && valid_uuid($scopedUserId)) ? strtolower($scopedUserId) : null;

    foreach ($rawRows as $row) {
        $meta = json_decode((string) ($row['metadata_json'] ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }

        $rowUid = strtolower((string) ($row['user_id'] ?? ''));
        $rowGid = strtolower((string) ($row['group_id'] ?? ''));
        $rowTid = strtolower((string) ($row['task_id'] ?? ''));

        $v1StatusRaw = strtolower(trim((string) ($meta['validation_status'] ?? '')));
        $entryMode = (string) ($meta['entry_mode'] ?? '');
        $v1Filt = (float) ($row['filtered_delta'] ?? 0.0);
        $isV1Valid = $entryMode !== 'manual_test'
            && in_array($v1StatusRaw, ['valid', 'verified', 'terverifikasi'], true)
            && $v1Filt > 0;
        if ($isV1Valid) {
            $v1ValidCount++;
        }

        $v2 = is_array($meta['_fairshare_validation_v2'] ?? null) ? $meta['_fairshare_validation_v2'] : null;
        if ($v2 === null) {
            $unevaluatedCount++;
            continue;
        }

        $evaluatedCount++;
        $shadowStatus = strtolower(trim((string) ($v2['shadow_status'] ?? 'pending')));
        if (array_key_exists($shadowStatus, $statusCounts)) {
            $statusCounts[$shadowStatus]++;
        } else {
            $statusCounts['other']++;
        }

        if ($shadowStatus === 'valid') {
            $v2ValidCount++;
        } elseif ($shadowStatus === 'consolidated') {
            $v2ConsolidatedCount++;
        }

        $isV2Valid = $shadowStatus === 'valid' && ((float) ($v2['shadow_weight'] ?? 0.0)) > 0;
        if ($isV1Valid !== $isV2Valid) {
            $eligibilityChangedCount++;
        }

        $row['metadata'] = $meta;
        $evaluatedRowsForReport[] = $row;

        // Untuk detail audit pribadi (jika scopedUserId diset), filter hanya milik user tersebut
        if ($scopedUidNorm !== null && $rowUid !== $scopedUidNorm) {
            continue;
        }

        $flags = is_array($v2['behavioral_flags'] ?? null) ? $v2['behavioral_flags'] : [];
        $consolidationNote = '';
        if ($shadowStatus === 'consolidated') {
            $windowMin = (int) ($v2['session_window_minutes'] ?? 20);
            $consolidationNote = 'Dikonsolidasikan ke sesi aktif (' . $windowMin . ' menit)';
        } elseif ($flags !== []) {
            $consolidationNote = 'Flag: ' . implode(', ', array_map('strval', $flags));
        }

        $v2ReasonCode = trim((string) ($v2['scoring_reason'] ?? ''));
        $v2ReasonRaw = trim((string) ($v2['reason'] ?? ''));
        if ($v2ReasonRaw === '') {
            $v2ReasonRaw = $v2ReasonCode;
        }
        $v2ReasonHuman = $v2ReasonCode !== ''
            ? fs_v2_monitor_human_scoring_reason($v2ReasonCode)
            : ($v2ReasonRaw !== '' ? fs_v2_monitor_human_scoring_reason($v2ReasonRaw) : 'Tidak tersedia');

        $auditRows[] = [
            'id' => (string) ($row['id'] ?? ''),
            'task_title' => $taskTitleMap[$rowTid] ?? (string) ($meta['document_title'] ?? $meta['repository'] ?? 'Tugas'),
            'group_id' => $rowGid,
            'group_name' => $groupNames[$rowGid] ?? 'Kelompok',
            'user_id' => $rowUid,
            'user_name' => (string) ($row['user_name'] ?? 'Anggota'),
            'source' => strtoupper((string) ($row['source'] ?? 'UNKNOWN')),
            'activity_timestamp' => (string) ($row['activity_timestamp'] ?? ''),
            'v1_status' => $v1StatusRaw !== '' ? $v1StatusRaw : 'unknown',
            'v1_valid' => $isV1Valid,
            'v1_filtered_delta' => $v1Filt,
            'v2_status' => $shadowStatus,
            'v2_reason' => $v2ReasonRaw !== '' ? $v2ReasonRaw : '—',
            'v2_reason_code' => $v2ReasonCode !== '' ? $v2ReasonCode : $v2ReasonRaw,
            'v2_reason_human' => $v2ReasonHuman,
            'v2_flags' => $flags,
            'v2_weight' => isset($v2['shadow_weight']) && $v2['shadow_weight'] !== null ? (float) $v2['shadow_weight'] : null,
            'v2_session_id' => isset($v2['session_id']) && trim((string) $v2['session_id']) !== '' ? (string) $v2['session_id'] : null,
            'v2_consolidation_note' => $consolidationNote !== '' ? $consolidationNote : '—',
        ];
    }

    // Bangun simulasi WEI V1 vs V2 hanya dari event yang memiliki metadata V2
    $shadowReport = $evaluatedRowsForReport !== []
        ? fs_v2_build_shadow_report($evaluatedRowsForReport, $tasks, $members)
        : ['wei_comparison' => [], 'by_group' => []];

    $weiComparison = array_values($shadowReport['wei_comparison'] ?? []);
    if ($scopedUidNorm !== null) {
        $weiComparison = array_values(array_filter(
            $weiComparison,
            static fn(array $c): bool => strtolower((string) ($c['user_id'] ?? '')) === $scopedUidNorm
        ));
    }

    return [
        'total_events' => count($rawRows),
        'evaluated_count' => $evaluatedCount,
        'unevaluated_count' => $unevaluatedCount,
        'status_counts' => $statusCounts,
        'v1_valid_count' => $v1ValidCount,
        'v2_valid_count' => $v2ValidCount,
        'v2_consolidated_count' => $v2ConsolidatedCount,
        'eligibility_changed_count' => $eligibilityChangedCount,
        'wei_comparison' => $weiComparison,
        'audit_rows' => $auditRows,
        'by_group' => $shadowReport['by_group'] ?? [],
    ];
}

/**
 * Render badge status Shadow V2 yang konsisten dengan tema FairShare.
 */
function fs_shadow_v2_status_pill(string $status): string
{
    $norm = strtolower(trim($status));
    return match ($norm) {
        'valid' => '<span class="status-pill success">Valid</span>',
        'consolidated' => '<span class="status-pill warning">Digabung ke sesi aktif</span>',
        'rejected' => '<span class="status-pill danger">Ditolak</span>',
        'pending' => '<span class="status-pill muted">Pending</span>',
        default => '<span class="status-pill muted">' . e($norm !== '' ? ucfirst($norm) : 'Unknown') . '</span>',
    };
}

/**
 * Render panel Shadow Validation V2 (Overview, WEI V1 vs V2 Comparison, dan Telemetry Audit Detail).
 *
 * @param array<string, mixed> $dataset Hasil fs_get_shadow_v2_dataset()
 * @param array{show_comparison?: bool, show_detail?: bool, max_detail_rows?: int, detail_link?: string} $options
 */
function fs_render_shadow_v2_panel(array $dataset, array $options = []): string
{
    $showComparison = $options['show_comparison'] ?? true;
    $showDetail = $options['show_detail'] ?? true;
    $maxDetailRows = (int) ($options['max_detail_rows'] ?? 25);
    $detailLink = trim((string) ($options['detail_link'] ?? ''));

    $evaluated = (int) ($dataset['evaluated_count'] ?? 0);
    $unevaluated = (int) ($dataset['unevaluated_count'] ?? 0);
    $counts = is_array($dataset['status_counts'] ?? null) ? $dataset['status_counts'] : [];
    $valid = (int) ($counts['valid'] ?? 0);
    $consolidated = (int) ($counts['consolidated'] ?? 0);
    $rejected = (int) ($counts['rejected'] ?? 0);
    $pending = (int) ($counts['pending'] ?? 0);
    $other = (int) ($counts['other'] ?? 0);

    ob_start();
    ?>
    <section class="panel shadow-v2-panel" id="shadow-v2">
        <div class="panel-heading shadow-v2-heading">
            <div>
                <div class="panel-title">Shadow Validation V2 Overview</div>
                <div class="panel-sub">Ringkasan evaluasi eksperimental terhadap aktivitas Google Docs dan GitHub.</div>
            </div>
            <div class="shadow-v2-badges">
                <span class="status-pill success">WEI V1 — Perhitungan Aktif</span>
                <span class="status-pill warning">Shadow V2 — Mode Evaluasi / Eksperimental</span>
                <?php if ($detailLink !== ''): ?>
                    <a class="btn secondary small" href="<?= e($detailLink) ?>">Detail Audit V2 →</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="shadow-v2-notice">
            <b>Catatan Akademik:</b> Shadow V2 belum digunakan sebagai dasar nilai akademik. Seluruh skor resmi tetap dihitung oleh <b>WEI V1 — Perhitungan Aktif</b>.
        </div>

        <?php if ($evaluated === 0): ?>
            <div class="empty-state">
                <b>Belum ada event yang dievaluasi oleh Shadow V2</b>
                <p>
                    Total event telemetri teramati: <b><?= (int) ($dataset['total_events'] ?? 0) ?></b> (belum dievaluasi oleh Shadow V2).
                    Metadata Shadow V2 otomatis tercatat saat sinkronisasi Google Docs atau webhook/sync GitHub berjalan.
                </p>
            </div>
        <?php else: ?>
            <div class="stats-grid shadow-v2-kpis">
                <article class="stat-card">
                    <div class="stat-label">TOTAL DIEVALUASI V2</div>
                    <div class="stat-number"><?= $evaluated ?></div>
                    <div class="stat-foot"><?= $unevaluated > 0 ? $unevaluated . ' event pra-V2 tidak dihitung' : 'Seluruh event teramati dievaluasi' ?></div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">V2 VALID</div>
                    <div class="stat-number shadow-v2-num--success"><?= $valid ?></div>
                    <div class="stat-foot"><?= round(($valid / $evaluated) * 100, 1) ?>% dari event V2</div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">V2 CONSOLIDATED</div>
                    <div class="stat-number shadow-v2-num--warning"><?= $consolidated ?></div>
                    <div class="stat-foot">Digabung ke sesi aktif</div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">V2 REJECTED</div>
                    <div class="stat-number shadow-v2-num--danger"><?= $rejected ?></div>
                    <div class="stat-foot">Tidak lolos filter kualitas V2</div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">PENDING / LEGACY</div>
                    <div class="stat-number"><?= $pending + $unevaluated + $other ?></div>
                    <div class="stat-foot">Pending: <?= $pending ?> · Legacy pra-V2: <?= $unevaluated ?></div>
                </article>
            </div>

            <?php if ($showComparison): ?>
                <div class="shadow-v2-section">
                    <div class="panel-heading shadow-v2-subhead">
                        <div>
                            <div class="panel-title">Perbandingan WEI V1 vs Shadow V2</div>
                            <div class="panel-sub">Membandingkan kelayakan event dan simulasi dampak bobot V2 tanpa mengubah WEI V1.</div>
                        </div>
                    </div>

                    <div class="stats-grid shadow-v2-cmp-kpis">
                        <article class="stat-card">
                            <div class="stat-label">EVENT VALID (WEI V1)</div>
                            <div class="stat-number"><?= (int) ($dataset['v1_valid_count'] ?? 0) ?></div>
                            <div class="stat-foot">WEI V1 — Perhitungan Aktif</div>
                        </article>
                        <article class="stat-card">
                            <div class="stat-label">EVENT VALID (SHADOW V2)</div>
                            <div class="stat-number"><?= (int) ($dataset['v2_valid_count'] ?? 0) ?></div>
                            <div class="stat-foot">Shadow V2 — Mode Evaluasi</div>
                        </article>
                        <article class="stat-card">
                            <div class="stat-label">DIKONSOLIDASIKAN V2</div>
                            <div class="stat-number"><?= (int) ($dataset['v2_consolidated_count'] ?? 0) ?></div>
                            <div class="stat-foot">Micro-edits / commit split dalam window</div>
                        </article>
                        <article class="stat-card">
                            <div class="stat-label">PERUBAHAN ELIGIBILITY</div>
                            <div class="stat-number"><?= (int) ($dataset['eligibility_changed_count'] ?? 0) ?></div>
                            <div class="stat-foot">Event berubah status V1 → V2</div>
                        </article>
                    </div>

                    <?php if (!empty($dataset['wei_comparison'])): ?>
                        <div class="table-wrap">
                            <table class="data-table shadow-comparison-table">
                                <thead>
                                    <tr>
                                        <th>Anggota</th>
                                        <th class="num-col">WEI V1 <span class="th-sub">Resmi</span></th>
                                        <th class="num-col">Simulasi Shadow V2</th>
                                        <th class="num-col">Selisih Potensial</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dataset['wei_comparison'] as $cmp): ?>
                                        <tr>
                                            <td><b><?= e((string) ($cmp['name'] ?? 'Anggota')) ?></b></td>
                                            <td class="num-col">
                                                <?= $cmp['wei_v1_percent'] !== null ? number_format((float) $cmp['wei_v1_percent'], 2) . '%' : '<span class="muted">Belum cukup data</span>' ?>
                                            </td>
                                            <td class="num-col">
                                                <?= $cmp['wei_v2_simulated_percent'] !== null ? number_format((float) $cmp['wei_v2_simulated_percent'], 2) . '%' : '<span class="muted">Belum cukup data</span>' ?>
                                            </td>
                                            <td class="num-col">
                                                <?php if ($cmp['wei_diff_percent'] !== null): ?>
                                                    <?php $diff = (float) $cmp['wei_diff_percent']; ?>
                                                    <span class="status-pill <?= abs($diff) < 0.01 ? 'muted' : ($diff > 0 ? 'success' : 'warning') ?>">
                                                        <?= ($diff > 0 ? '+' : '') . number_format($diff, 2) ?>%
                                                    </span>
                                                <?php else: ?>
                                                    <span class="muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="shadow-v2-footnote">
                            Catatan persentase: Nilai <code>0.00%</code> menandakan belum ada event valid pada metode tersebut, sedangkan <code>100.00%</code> muncul jika hanya satu anggota memiliki event valid. Simulasi ini tidak memengaruhi skor WEI V1 resmi.
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($showDetail && !empty($dataset['audit_rows'])): ?>
                <div class="shadow-v2-section">
                    <div class="panel-heading shadow-v2-subhead">
                        <div>
                            <div class="panel-title">Telemetry Audit Detail (Shadow V2)</div>
                            <div class="panel-sub">Rincian status V1 vs V2, alasan evaluasi yang mudah dibaca, bobot, Session ID, dan keterangan konsolidasi.</div>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table shadow-audit-table">
                            <thead>
                                <tr>
                                    <th>Waktu</th>
                                    <th>Sumber</th>
                                    <th>Tugas &amp; Kontributor</th>
                                    <th>Status V1</th>
                                    <th>Status V2</th>
                                    <th>Alasan Evaluasi</th>
                                    <th class="num-col">Bobot Evaluasi</th>
                                    <th>Session ID</th>
                                    <th>Keterangan Konsolidasi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($dataset['audit_rows'], 0, $maxDetailRows) as $ar): ?>
                                    <?php
                                    $wibTime = $ar['activity_timestamp'] !== ''
                                        ? fs_format_utc_to_jakarta($ar['activity_timestamp'], 'd M Y H:i') . ' WIB'
                                        : '—';
                                    $rawWeight = $ar['v2_weight'];
                                    if ($rawWeight === null) {
                                        $weightDisplay = '—';
                                        $weightPrecision = '—';
                                    } elseif ($rawWeight >= 0.0 && $rawWeight <= 1.0) {
                                        $weightDisplay = number_format($rawWeight * 100, 1) . '%';
                                        $weightPrecision = number_format($rawWeight, 4);
                                    } else {
                                        $weightDisplay = number_format($rawWeight, 2);
                                        $weightPrecision = number_format($rawWeight, 4);
                                    }
                                    $sessionId = $ar['v2_session_id'];
                                    $sessionShort = $sessionId !== null
                                        ? (strlen($sessionId) > 12 ? substr($sessionId, 0, 12) . '…' : $sessionId)
                                        : null;
                                    $reasonCode = trim((string) ($ar['v2_reason_code'] ?? $ar['v2_reason'] ?? ''));
                                    $reasonHuman = trim((string) ($ar['v2_reason_human'] ?? ''));
                                    $flags = is_array($ar['v2_flags'] ?? null) ? $ar['v2_flags'] : [];
                                    $isConsolidated = strtolower((string) ($ar['v2_status'] ?? '')) === 'consolidated';
                                    ?>
                                    <tr>
                                        <td class="nowrap-cell"><small><?= e($wibTime) ?></small></td>
                                        <td><span class="pill blue-pill"><?= e($ar['source']) ?></span></td>
                                        <td>
                                            <div class="v2-task-cell">
                                                <strong><?= e($ar['task_title']) ?></strong>
                                                <small class="muted"><?= e($ar['user_name']) ?> · <?= e($ar['group_name']) ?></small>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="status-pill <?= $ar['v1_valid'] ? 'success' : 'muted' ?>">
                                                <?= e($ar['v1_valid'] ? 'Valid' : ucfirst((string) $ar['v1_status'])) ?>
                                            </span>
                                        </td>
                                        <td><?= fs_shadow_v2_status_pill((string) $ar['v2_status']) ?></td>
                                        <td>
                                            <div class="v2-reason-cell">
                                                <span class="v2-reason-human"><?= e($reasonHuman !== '' ? $reasonHuman : $ar['v2_reason']) ?></span>
                                                <details class="v2-audit-details">
                                                    <summary>Detail teknis</summary>
                                                    <div class="v2-audit-details-body">
                                                        <div><span>Kode alasan:</span> <code><?= e($reasonCode !== '' ? $reasonCode : '—') ?></code></div>
                                                        <div><span>Bobot presisi:</span> <code><?= e($weightPrecision) ?></code></div>
                                                        <?php if ($sessionId !== null): ?>
                                                            <div><span>Session ID penuh:</span> <code><?= e($sessionId) ?></code></div>
                                                        <?php endif; ?>
                                                        <?php if ($flags !== []): ?>
                                                            <div><span>Behavioral flags:</span> <code><?= e(implode(', ', array_map('strval', $flags))) ?></code></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </details>
                                            </div>
                                        </td>
                                        <td class="num-col nowrap-cell">
                                            <strong><?= e($weightDisplay) ?></strong>
                                        </td>
                                        <td class="nowrap-cell">
                                            <?php if ($sessionId !== null && $sessionShort !== null): ?>
                                                <div class="v2-session-cell">
                                                    <code title="<?= e($sessionId) ?>"><?= e($sessionShort) ?></code>
                                                    <button
                                                        type="button"
                                                        class="btn secondary small v2-copy-session-btn"
                                                        data-copy="<?= e($sessionId) ?>"
                                                        data-copy-message="Session ID berhasil disalin"
                                                        aria-label="Salin Session ID <?= e($sessionId) ?>"
                                                        title="Salin Session ID penuh">
                                                        Salin
                                                    </button>
                                                </div>
                                            <?php else: ?>
                                                <span class="muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($isConsolidated): ?>
                                                <span class="status-pill warning">Digabung ke sesi aktif</span>
                                            <?php else: ?>
                                                <small><?= e($ar['v2_consolidation_note']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
}
