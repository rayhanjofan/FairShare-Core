<?php
declare(strict_types=1);

/**
 * FairShare V2 Event Activity Monitor — UI Renderer
 *
 * Merender panel V2 Event Activity Monitor pada task_detail.php:
 * - Tampilan per event (9 kolom) dan tampilan per sesi aktivitas.
 * - Pemisahan eksplisit status atribusi (Attributed / Unattributed) dan status evaluasi V2.
 * - Semantik "Bobot Evaluasi V2" (bukan persentase penyelesaian tugas).
 * - Label alasan manusiawi + kode teknis di detail audit.
 * - Responsive desktop, laptop, tablet, dan mobile.
 */

require_once __DIR__ . '/v2_event_monitor.php';

/**
 * Kembalikan badge HTML untuk status V2 dengan label teks eksplisit.
 */
function fs_v2_monitor_status_badge(string $status, string $label = ''): string
{
    $norm = strtolower(trim($status));
    $text = $label !== '' ? $label : match ($norm) {
        'valid' => 'Valid',
        'consolidated' => 'Consolidated',
        'rejected' => 'Rejected',
        'pending' => 'Pending',
        'legacy' => 'Legacy / Not Evaluated',
        default => ucfirst($norm !== '' ? $norm : 'Unknown'),
    };
    $cls = match ($norm) {
        'valid' => 'fs-v2-badge--valid',
        'consolidated' => 'fs-v2-badge--consolidated',
        'rejected' => 'fs-v2-badge--rejected',
        'pending' => 'fs-v2-badge--pending',
        default => 'fs-v2-badge--legacy',
    };
    return '<span class="fs-v2-badge ' . $cls . '">' . e($text) . '</span>';
}

/**
 * Kembalikan ikon SVG Lucide outline untuk UI V2 Event Activity Monitor.
 */
function fs_v2_icon_svg(string $name, int $size = 16): string
{
    $attrs = 'viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';
    return match ($name) {
        'activity' => '<svg ' . $attrs . '><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
        'info' => '<svg ' . $attrs . '><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        'alert-triangle' => '<svg ' . $attrs . '><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
        'filter' => '<svg ' . $attrs . '><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>',
        'eye' => '<svg ' . $attrs . '><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>',
        'chevron-down' => '<svg ' . $attrs . '><path d="m6 9 6 6 6-6"/></svg>',
        default => '<svg ' . $attrs . '><circle cx="12" cy="12" r="9"/></svg>',
    };
}

/**
 * Kembalikan badge HTML untuk status atribusi identitas (terpisah dari status V2).
 */
function fs_v2_monitor_attribution_badge(bool $isUnattributed, string $contributorName): string
{
    if ($isUnattributed) {
        return '<span class="fs-v2-attr fs-v2-attr--unattributed" title="Unattributed — Identitas belum terverifikasi">Belum Teridentifikasi</span>'
            . '<div class="fs-v2-attr-sub">Identitas belum terverifikasi</div>';
    }
    return '<span class="fs-v2-attr fs-v2-attr--attributed" title="Attributed — Identitas terverifikasi">Teridentifikasi</span>'
        . '<div class="fs-v2-attr-name"><b>' . e($contributorName) . '</b></div>';
}

/**
 * Kembalikan badge confidence indicator.
 */
function fs_v2_monitor_confidence_badge(?string $confidence): string
{
    if ($confidence === null || trim($confidence) === '') {
        return '<span class="fs-v2-conf fs-v2-conf--none">Conf: N/A</span>';
    }
    $norm = strtolower(trim($confidence));
    $cls = match ($norm) {
        'high' => 'fs-v2-conf--high',
        'medium' => 'fs-v2-conf--medium',
        'session_only' => 'fs-v2-conf--session',
        default => 'fs-v2-conf--low',
    };
    return '<span class="fs-v2-conf ' . $cls . '">Conf: ' . e($norm) . '</span>';
}

/**
 * Render progress bar horizontal "Bobot Evaluasi V2" yang mudah dibandingkan.
 */
function fs_v2_monitor_progress_bar(string $status, float $percent, string $label): string
{
    $norm = strtolower(trim($status));
    $clamped = min(100.0, max(0.0, $percent));
    $fillCls = match ($norm) {
        'valid' => 'fs-v2-bar-fill--valid',
        'consolidated' => 'fs-v2-bar-fill--consolidated',
        'rejected' => 'fs-v2-bar-fill--rejected',
        default => 'fs-v2-bar-fill--muted',
    };
    return '<div class="fs-v2-progress-wrap">'
        . '<div class="fs-v2-progress-track" role="progressbar" aria-label="' . e($label) . '" aria-valuenow="' . e((string) $clamped) . '" aria-valuemin="0" aria-valuemax="100">'
        . '<div class="fs-v2-progress-fill ' . $fillCls . '" style="width:' . number_format($clamped, 1, '.', '') . '%;"></div>'
        . '</div>'
        . '<span class="fs-v2-progress-text">' . e($label) . '</span>'
        . '</div>';
}

/**
 * Render panel lengkap V2 Event Activity Monitor.
 *
 * @param array<int, array<string, mixed>> $allEvents Hasil fs_v2_monitor_fetch_task_events()
 * @param array<string, mixed> $queryParams $_GET atau parameter filter
 * @param string $taskId UUID tugas untuk link pagination & filter
 * @param array{is_truncated?: bool, limit?: int} $options
 */
function fs_render_v2_event_monitor_panel(array $allEvents, array $queryParams, string $taskId, array $options = []): string
{
    $isTruncated = !empty($options['is_truncated']);
    $eventLimit = (int) ($options['limit'] ?? 1000);

    $viewMode = strtolower(trim((string) ($queryParams['v2_view'] ?? 'events')));
    if (!in_array($viewMode, ['events', 'sessions'], true)) {
        $viewMode = 'events';
    }

    $filters = [
        'status' => strtolower(trim((string) ($queryParams['v2_status'] ?? 'all'))),
        'member' => strtolower(trim((string) ($queryParams['v2_member'] ?? 'all'))),
        'source' => strtolower(trim((string) ($queryParams['v2_source'] ?? 'all'))),
        'date_from' => trim((string) ($queryParams['v2_from'] ?? '')),
        'date_to' => trim((string) ($queryParams['v2_to'] ?? '')),
    ];

    $page = max(1, (int) ($queryParams['v2_page'] ?? 1));
    $perPage = 20;

    // Kumpulkan daftar kontributor unik untuk dropdown filter
    $memberOptions = [];
    $hasUnattributed = false;
    foreach ($allEvents as $ev) {
        if (!empty($ev['is_unattributed'])) {
            $hasUnattributed = true;
        } elseif (!empty($ev['user_id'])) {
            $memberOptions[(string) $ev['user_id']] = (string) $ev['contributor_name'];
        }
    }
    asort($memberOptions);

    // Hitung ringkasan cepat sebelum filter
    $counts = ['valid' => 0, 'consolidated' => 0, 'rejected' => 0, 'pending' => 0, 'legacy' => 0];
    $unattributedCount = 0;
    foreach ($allEvents as $ev) {
        $st = (string) ($ev['v2_status'] ?? 'legacy');
        if (isset($counts[$st])) {
            $counts[$st]++;
        }
        if (!empty($ev['is_unattributed'])) {
            $unattributedCount++;
        }
    }

    $filteredEvents = fs_v2_monitor_filter_events($allEvents, $filters);
    $sessions = $viewMode === 'sessions' ? fs_v2_monitor_group_by_session($filteredEvents) : [];
    $paged = $viewMode === 'sessions'
        ? fs_v2_monitor_paginate($sessions, $page, $perPage)
        : fs_v2_monitor_paginate($filteredEvents, $page, $perPage);

    $buildUrl = static function (array $overrides) use ($taskId, $viewMode, $filters, $page): string {
        $params = array_merge([
            'id' => $taskId,
            'audit_mode' => 'v2',
            'v2_view' => $viewMode,
            'v2_status' => $filters['status'],
            'v2_member' => $filters['member'],
            'v2_source' => $filters['source'],
            'v2_from' => $filters['date_from'],
            'v2_to' => $filters['date_to'],
            'v2_page' => (string) $page,
        ], $overrides);
        $params = array_filter($params, static fn($v): bool => $v !== '' && $v !== null);
        return 'task_detail.php?' . http_build_query($params) . '#v2-event-monitor';
    };

    ob_start();
    ?>
    <section id="v2-event-monitor" class="fs-v2-monitor">
        <div class="fs-v2-monitor-header">
            <div class="fs-v2-monitor-heading">
                <div class="fs-v2-monitor-title">
                    <?= fs_v2_icon_svg('activity', 18) ?>
                    <span>V2 Event Activity Monitor</span>
                </div>
                <div class="fs-v2-monitor-sub">Audit aktivitas per event dan per sesi aktivitas pada evaluasi eksperimental Shadow V2.</div>
            </div>
            <div class="fs-v2-view-control">
                <div class="fs-v2-view-tabs" role="tablist" aria-label="Mode tampilan V2">
                    <a class="fs-v2-view-tab <?= $viewMode === 'events' ? 'active' : '' ?>"
                       role="tab"
                       aria-selected="<?= $viewMode === 'events' ? 'true' : 'false' ?>"
                       href="<?= e($buildUrl(['v2_view' => 'events', 'v2_page' => '1'])) ?>">
                        Tampilan per Event
                    </a>
                    <a class="fs-v2-view-tab <?= $viewMode === 'sessions' ? 'active' : '' ?>"
                       role="tab"
                       aria-selected="<?= $viewMode === 'sessions' ? 'true' : 'false' ?>"
                       href="<?= e($buildUrl(['v2_view' => 'sessions', 'v2_page' => '1'])) ?>">
                        Tampilan per Sesi Aktivitas
                    </a>
                </div>
                <div class="fs-v2-view-hint">
                    <?= $viewMode === 'sessions'
                        ? 'Menampilkan aktivitas yang dikelompokkan dalam satu sesi kerja berdekatan.'
                        : 'Menampilkan setiap log aktivitas secara individual beserta hasil evaluasinya.' ?>
                </div>
            </div>
        </div>

        <div class="fs-v2-disclaimer">
            <span class="fs-v2-banner-icon"><?= fs_v2_icon_svg('info', 16) ?></span>
            <span>Shadow V2 adalah evaluasi eksperimental dan tidak memengaruhi nilai WEI resmi.</span>
        </div>

        <?php if ($isTruncated): ?>
            <div class="fs-v2-limit-notice">
                <span class="fs-v2-banner-icon"><?= fs_v2_icon_svg('alert-triangle', 16) ?></span>
                <span>Menampilkan maksimal <?= number_format($eventLimit, 0, ',', '.') ?> event terbaru untuk menjaga performa. Gunakan filter di bawah untuk mempersempit pencarian.</span>
            </div>
        <?php endif; ?>

        <div class="fs-v2-kpi-row">
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Aktivitas Dianalisis</div>
                <div class="fs-v2-kpi-val"><?= count($allEvents) ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Memenuhi Evaluasi V2</div>
                <div class="fs-v2-kpi-val is-mint"><?= $counts['valid'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Aktivitas Terkonsolidasi</div>
                <div class="fs-v2-kpi-val is-amber"><?= $counts['consolidated'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Tidak Lolos Evaluasi V2</div>
                <div class="fs-v2-kpi-val is-red"><?= $counts['rejected'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Menunggu / Data Lama</div>
                <div class="fs-v2-kpi-val is-muted"><?= $counts['pending'] + $counts['legacy'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Belum Teridentifikasi</div>
                <div class="fs-v2-kpi-val is-amber"><?= $unattributedCount ?></div>
                <div class="fs-v2-kpi-foot">Identitas belum terverifikasi</div>
            </div>
        </div>

        <form method="get" action="task_detail.php#v2-event-monitor" class="fs-v2-filter-bar">
            <input type="hidden" name="id" value="<?= e($taskId) ?>">
            <input type="hidden" name="audit_mode" value="v2">
            <input type="hidden" name="v2_view" value="<?= e($viewMode) ?>">
            <div>
                <label for="v2_status">Status V2</label>
                <select id="v2_status" name="v2_status">
                    <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>Semua Status</option>
                    <option value="valid" <?= $filters['status'] === 'valid' ? 'selected' : '' ?>>Memenuhi Evaluasi V2</option>
                    <option value="consolidated" <?= $filters['status'] === 'consolidated' ? 'selected' : '' ?>>Terkonsolidasi</option>
                    <option value="rejected" <?= $filters['status'] === 'rejected' ? 'selected' : '' ?>>Tidak Lolos Evaluasi V2</option>
                    <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Menunggu Evaluasi</option>
                    <option value="legacy" <?= $filters['status'] === 'legacy' ? 'selected' : '' ?>>Data Lama (Pra-V2)</option>
                </select>
            </div>
            <div>
                <label for="v2_member">Kontributor</label>
                <select id="v2_member" name="v2_member">
                    <option value="all" <?= $filters['member'] === 'all' ? 'selected' : '' ?>>Semua Kontributor</option>
                    <?php foreach ($memberOptions as $uid => $uname): ?>
                        <option value="<?= e($uid) ?>" <?= $filters['member'] === $uid ? 'selected' : '' ?>><?= e($uname) ?></option>
                    <?php endforeach; ?>
                    <?php if ($hasUnattributed): ?>
                        <option value="unattributed" <?= $filters['member'] === 'unattributed' ? 'selected' : '' ?>>Belum Teridentifikasi (Unattributed)</option>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <label for="v2_source">Sumber</label>
                <select id="v2_source" name="v2_source">
                    <option value="all" <?= $filters['source'] === 'all' ? 'selected' : '' ?>>Semua Sumber</option>
                    <option value="github" <?= $filters['source'] === 'github' ? 'selected' : '' ?>>GitHub</option>
                    <option value="gdocs" <?= $filters['source'] === 'gdocs' ? 'selected' : '' ?>>Google Docs</option>
                </select>
            </div>
            <div>
                <label for="v2_from">Dari Tanggal (WIB)</label>
                <input id="v2_from" type="date" name="v2_from" value="<?= e($filters['date_from']) ?>">
            </div>
            <div>
                <label for="v2_to">Sampai Tanggal (WIB)</label>
                <input id="v2_to" type="date" name="v2_to" value="<?= e($filters['date_to']) ?>">
            </div>
            <div class="fs-v2-filter-actions">
                <button type="submit" class="fs-v2-btn-primary">
                    <?= fs_v2_icon_svg('filter', 14) ?>
                    <span>Terapkan</span>
                </button>
                <a class="fs-v2-btn-secondary" href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v2&v2_view=' . urlencode($viewMode) . '#v2-event-monitor') ?>">Reset</a>
            </div>
        </form>

        <?php if (empty($paged['items'])): ?>
            <div class="fs-v2-empty">
                <b>Tidak ada aktivitas yang sesuai filter.</b>
                <p class="fs-v2-empty-sub">Ubah filter atau sinkronkan sumber aktivitas tugas ini.</p>
            </div>
        <?php elseif ($viewMode === 'events'): ?>
            <div class="fs-v2-scroll-hint">Geser tabel ke kanan untuk melihat kolom evaluasi dan bobot V2.</div>
            <div class="fs-v2-table-wrap">
                <table class="fs-v2-table">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Kontributor</th>
                            <th>Sumber</th>
                            <th>Aktivitas</th>
                            <th class="is-num">Raw</th>
                            <th class="is-num">V1</th>
                            <th class="is-num">V2</th>
                            <th>Evaluasi V2</th>
                            <th>Bobot Evaluasi V2</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paged['items'] as $idx => $ev): ?>
                            <?php $detailId = 'v2-ev-detail-' . $idx; ?>
                            <tr class="fs-v2-row-clickable" onclick="fsToggleV2Detail('<?= e($detailId) ?>', this)" aria-expanded="false">
                                <td class="fs-v2-cell-nowrap">
                                    <span><?= e($ev['activity_timestamp_wib']) ?></span>
                                    <div class="fs-v2-row-action">
                                        <?= fs_v2_icon_svg('eye', 12) ?>
                                        <span>Detail</span>
                                    </div>
                                </td>
                                <td>
                                    <?= fs_v2_monitor_attribution_badge(!empty($ev['is_unattributed']), (string) $ev['contributor_name']) ?>
                                </td>
                                <td><span class="fs-v2-source-tag"><?= e($ev['source_label']) ?></span></td>
                                <td>
                                    <b class="fs-v2-activity-title"><?= e($ev['activity_name']) ?></b>
                                    <?php if ($ev['activity_detail'] !== ''): ?>
                                        <div class="fs-v2-activity-detail"><?= e($ev['activity_detail']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="is-num"><?= number_format((float) $ev['raw_delta'], 2) ?></td>
                                <td class="is-num"><?= number_format((float) $ev['v1_filtered_delta'], 2) ?></td>
                                <td class="is-num"><?= $ev['v2_filtered_delta'] !== null ? number_format((float) $ev['v2_filtered_delta'], 2) : '<span class="fs-v2-muted">—</span>' ?></td>
                                <td>
                                    <?= fs_v2_monitor_status_badge((string) $ev['v2_status'], (string) $ev['v2_status_label']) ?>
                                    <div><?= fs_v2_monitor_confidence_badge($ev['evaluation_confidence']) ?></div>
                                    <?php if (!empty($ev['is_consolidated'])): ?>
                                        <div class="fs-v2-consolidated-note">
                                            Digabung ke sesi <?= $ev['session_id'] !== null ? '<code>' . e($ev['session_id']) . '</code>' : 'aktif' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?= fs_v2_monitor_progress_bar((string) $ev['v2_status'], (float) $ev['progress_percent'], (string) $ev['progress_label']) ?></td>
                            </tr>
                            <tr id="<?= e($detailId) ?>" class="fs-v2-detail-row">
                                <td colspan="9">
                                    <div class="fs-v2-detail-box">
                                        <div>
                                            <div class="fs-v2-detail-label">Alasan &amp; Dasar Penilaian</div>
                                            <div><b>Alasan:</b> <span><?= e($ev['reason_display']) ?></span></div>
                                            <div class="fs-v2-detail-line"><b>Penilaian:</b> <span><?= e($ev['scoring_reason_label']) ?></span></div>
                                            <div class="fs-v2-detail-line"><b>Bobot V2:</b> <?= $ev['v2_weight'] !== null ? number_format((float) $ev['v2_weight'], 4) : '—' ?></div>
                                        </div>
                                        <div>
                                            <div class="fs-v2-detail-label">Atribusi, Confidence &amp; Indikator</div>
                                            <div>
                                                <b>Atribusi:</b>
                                                <span class="fs-v2-attr <?= !empty($ev['is_unattributed']) ? 'fs-v2-attr--unattributed' : 'fs-v2-attr--attributed' ?>">
                                                    <?= e((string) ($ev['attribution_status'] ?? (!empty($ev['is_unattributed']) ? 'unattributed' : 'attributed'))) ?>
                                                </span>
                                            </div>
                                            <div class="fs-v2-detail-line"><?= fs_v2_monitor_confidence_badge($ev['evaluation_confidence']) ?></div>
                                            <div class="fs-v2-detail-flags">
                                                <?php if (!empty($ev['behavioral_flags'])): ?>
                                                    <?php foreach ($ev['behavioral_flags'] as $flag): ?>
                                                        <span class="fs-v2-flag"><?= e($flag) ?></span>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <span class="fs-v2-muted">Tidak ada catatan perilaku khusus</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div>
                                            <div class="fs-v2-detail-label">Informasi Sesi &amp; Konsolidasi</div>
                                            <div><b>Jendela Sesi:</b> <?= $ev['session_window_minutes'] !== null ? (int) $ev['session_window_minutes'] . ' menit' : '—' ?></div>
                                            <div class="fs-v2-detail-line">
                                                <?php if (!empty($ev['is_consolidated'])): ?>
                                                    <span class="fs-v2-text-amber">Event telah digabung ke sesi terkait (bukan ditolak).</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'pending'): ?>
                                                    <span class="fs-v2-muted">Menunggu evaluasi Shadow V2.</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'rejected'): ?>
                                                    <span class="fs-v2-text-red">Tidak diakui V2 sebagai kontribusi valid.</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'legacy'): ?>
                                                    <span class="fs-v2-muted">Event pra-V2 (Belum dievaluasi V2).</span>
                                                <?php else: ?>
                                                    <span class="fs-v2-text-mint">Event lolos validasi Shadow V2.</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($ev['reason'] !== null || $ev['scoring_reason'] !== null || $ev['session_id'] !== null): ?>
                                                <details class="fs-v2-tech-details">
                                                    <summary>Detail Teknis Audit</summary>
                                                    <div class="fs-v2-tech-body">
                                                        <?php if ($ev['session_id'] !== null): ?><div>Session: <code><?= e($ev['session_id']) ?></code></div><?php endif; ?>
                                                        <?php if ($ev['reason'] !== null): ?><div>Reason code: <code><?= e($ev['reason']) ?></code></div><?php endif; ?>
                                                        <?php if ($ev['scoring_reason'] !== null): ?><div>Scoring code: <code><?= e($ev['scoring_reason']) ?></code></div><?php endif; ?>
                                                    </div>
                                                </details>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile & Tablet Card List (<= 768px) -->
            <div class="fs-v2-mobile-list">
                <?php foreach ($paged['items'] as $idx => $ev): ?>
                    <?php $mDetailId = 'v2-ev-mobile-detail-' . $idx; ?>
                    <article class="fs-v2-mobile-card">
                        <div class="fs-v2-mobile-head">
                            <div>
                                <?= fs_v2_monitor_attribution_badge(!empty($ev['is_unattributed']), (string) $ev['contributor_name']) ?>
                            </div>
                            <div class="fs-v2-mobile-badges">
                                <span class="fs-v2-source-tag"><?= e($ev['source_label']) ?></span>
                                <?= fs_v2_monitor_status_badge((string) $ev['v2_status'], (string) $ev['v2_status_label']) ?>
                            </div>
                        </div>
                        <div class="fs-v2-mobile-activity">
                            <b><?= e($ev['activity_name']) ?></b>
                            <?php if ($ev['activity_detail'] !== ''): ?>
                                <p><?= e($ev['activity_detail']) ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="fs-v2-mobile-metrics">
                            <div><span>Waktu</span><b><?= e($ev['activity_timestamp_wib']) ?></b></div>
                            <div><span>Raw / V1 / V2</span><b><?= number_format((float) $ev['raw_delta'], 2) ?> / <?= number_format((float) $ev['v1_filtered_delta'], 2) ?> / <?= $ev['v2_filtered_delta'] !== null ? number_format((float) $ev['v2_filtered_delta'], 2) : '—' ?></b></div>
                        </div>
                        <div class="fs-v2-mobile-progress">
                            <?= fs_v2_monitor_progress_bar((string) $ev['v2_status'], (float) $ev['progress_percent'], (string) $ev['progress_label']) ?>
                        </div>
                        <button type="button" class="fs-v2-mobile-toggle" onclick="fsToggleV2Detail('<?= e($mDetailId) ?>', this)" aria-expanded="false">
                            <?= fs_v2_icon_svg('eye', 14) ?>
                            <span>Lihat Detail Evaluasi</span>
                            <?= fs_v2_icon_svg('chevron-down', 14) ?>
                        </button>
                        <div id="<?= e($mDetailId) ?>" class="fs-v2-mobile-detail">
                            <div><b>Alasan:</b> <?= e($ev['reason_display']) ?></div>
                            <div><b>Penilaian:</b> <?= e($ev['scoring_reason_label']) ?></div>
                            <div><b>Bobot V2:</b> <?= $ev['v2_weight'] !== null ? number_format((float) $ev['v2_weight'], 4) : '—' ?></div>
                            <div><?= fs_v2_monitor_confidence_badge($ev['evaluation_confidence']) ?></div>
                            <?php if (!empty($ev['behavioral_flags'])): ?>
                                <div class="fs-v2-detail-flags">
                                    <?php foreach ($ev['behavioral_flags'] as $flag): ?>
                                        <span class="fs-v2-flag"><?= e($flag) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <!-- TAMPILAN PER SESI AKTIVITAS -->
            <div class="fs-v2-scroll-hint">Geser tabel ke kanan untuk melihat kolom status sesi dan bobot evaluasi V2.</div>
            <div class="fs-v2-table-wrap">
                <table class="fs-v2-table">
                    <thead>
                        <tr>
                            <th>Rentang Waktu</th>
                            <th>Kontributor</th>
                            <th>Sumber</th>
                            <th>Sesi</th>
                            <th class="is-num">Event</th>
                            <th class="is-num">V1 Delta</th>
                            <th class="is-num">Bobot V2</th>
                            <th>Status Sesi</th>
                            <th>Bobot Evaluasi Sesi V2</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paged['items'] as $sIdx => $sess): ?>
                            <?php $sessDetailId = 'v2-sess-detail-' . $sIdx; ?>
                            <tr class="fs-v2-row-clickable" onclick="fsToggleV2Detail('<?= e($sessDetailId) ?>', this)" aria-expanded="false">
                                <td class="fs-v2-cell-nowrap">
                                    <div><?= e($sess['latest_timestamp_wib']) ?></div>
                                    <?php if ($sess['earliest_timestamp_wib'] !== $sess['latest_timestamp_wib']): ?>
                                        <div class="fs-v2-muted fs-v2-small">Mulai: <?= e($sess['earliest_timestamp_wib']) ?></div>
                                    <?php endif; ?>
                                    <div class="fs-v2-row-action">
                                        <?= fs_v2_icon_svg('eye', 12) ?>
                                        <span>Lihat <?= (int) $sess['event_count'] ?> event</span>
                                    </div>
                                </td>
                                <td>
                                    <?= fs_v2_monitor_attribution_badge(!empty($sess['is_unattributed']), (string) $sess['contributor_name']) ?>
                                </td>
                                <td><span class="fs-v2-source-tag"><?= e($sess['source_label']) ?></span></td>
                                <td>
                                    <?php if ($sess['session_id'] !== null): ?>
                                        <code class="fs-v2-session-code"><?= e($sess['session_id']) ?></code>
                                        <?php if ($sess['session_window_minutes'] !== null): ?>
                                            <div class="fs-v2-muted fs-v2-small">Window <?= (int) $sess['session_window_minutes'] ?> menit</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="fs-v2-muted">Aktivitas Mandiri</span>
                                    <?php endif; ?>
                                </td>
                                <td class="is-num"><b><?= (int) $sess['event_count'] ?></b></td>
                                <td class="is-num"><?= number_format((float) $sess['v1_total_filtered_delta'], 2) ?></td>
                                <td class="is-num"><b><?= number_format((float) $sess['v2_total_weight'], 4) ?></b></td>
                                <td>
                                    <?= fs_v2_monitor_status_badge((string) $sess['primary_status']) ?>
                                    <div class="fs-v2-muted fs-v2-small" style="margin-top:3px;">
                                        Valid: <?= (int) $sess['status_counts']['valid'] ?> · Terkonsolidasi: <?= (int) $sess['status_counts']['consolidated'] ?>
                                    </div>
                                </td>
                                <td><?= fs_v2_monitor_progress_bar((string) $sess['primary_status'], (float) $sess['progress_percent'], (string) $sess['progress_label']) ?></td>
                            </tr>
                            <tr id="<?= e($sessDetailId) ?>" class="fs-v2-detail-row">
                                <td colspan="9">
                                    <div class="fs-v2-session-detail-box">
                                        <div class="fs-v2-detail-label">Event Penyusun Sesi (<?= (int) $sess['event_count'] ?> event)</div>
                                        <table class="fs-v2-subtable">
                                            <thead>
                                                <tr>
                                                    <th>Waktu</th>
                                                    <th>Aktivitas</th>
                                                    <th>Status V2</th>
                                                    <th class="is-num">Bobot V2</th>
                                                    <th>Dasar Penilaian</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($sess['events'] as $cev): ?>
                                                    <tr>
                                                        <td class="fs-v2-cell-nowrap"><?= e($cev['activity_timestamp_wib']) ?></td>
                                                        <td><b><?= e($cev['activity_name']) ?></b> <?= $cev['activity_detail'] !== '' ? '— ' . e($cev['activity_detail']) : '' ?></td>
                                                        <td><?= fs_v2_monitor_status_badge((string) $cev['v2_status'], (string) $cev['v2_status_label']) ?></td>
                                                        <td class="is-num"><?= $cev['v2_weight'] !== null ? number_format((float) $cev['v2_weight'], 4) : '—' ?></td>
                                                        <td><?= e($cev['scoring_reason_label'] ?: ($cev['reason_display'] ?? '—')) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile & Tablet Session Cards (<= 768px) -->
            <div class="fs-v2-mobile-list">
                <?php foreach ($paged['items'] as $sIdx => $sess): ?>
                    <?php $mSessDetailId = 'v2-sess-mobile-detail-' . $sIdx; ?>
                    <article class="fs-v2-mobile-card">
                        <div class="fs-v2-mobile-head">
                            <div><?= fs_v2_monitor_attribution_badge(!empty($sess['is_unattributed']), (string) $sess['contributor_name']) ?></div>
                            <div class="fs-v2-mobile-badges">
                                <span class="fs-v2-source-tag"><?= e($sess['source_label']) ?></span>
                                <?= fs_v2_monitor_status_badge((string) $sess['primary_status']) ?>
                            </div>
                        </div>
                        <div class="fs-v2-mobile-metrics">
                            <div><span>Waktu Terbaru</span><b><?= e($sess['latest_timestamp_wib']) ?></b></div>
                            <div><span>Jumlah Event</span><b><?= (int) $sess['event_count'] ?> event</b></div>
                            <div><span>V1 Delta</span><b><?= number_format((float) $sess['v1_total_filtered_delta'], 2) ?></b></div>
                            <div><span>Agregat V2</span><b><?= number_format((float) $sess['v2_total_weight'], 4) ?></b></div>
                        </div>
                        <div class="fs-v2-mobile-progress">
                            <?= fs_v2_monitor_progress_bar((string) $sess['primary_status'], (float) $sess['progress_percent'], (string) $sess['progress_label']) ?>
                        </div>
                        <button type="button" class="fs-v2-mobile-toggle" onclick="fsToggleV2Detail('<?= e($mSessDetailId) ?>', this)" aria-expanded="false">
                            <?= fs_v2_icon_svg('eye', 14) ?>
                            <span>Lihat <?= (int) $sess['event_count'] ?> Event Penyusun</span>
                            <?= fs_v2_icon_svg('chevron-down', 14) ?>
                        </button>
                        <div id="<?= e($mSessDetailId) ?>" class="fs-v2-mobile-detail">
                            <?php foreach ($sess['events'] as $cev): ?>
                                <div class="fs-v2-mobile-subevent">
                                    <div class="fs-v2-mobile-subhead">
                                        <b><?= e($cev['activity_name']) ?></b>
                                        <?= fs_v2_monitor_status_badge((string) $cev['v2_status'], (string) $cev['v2_status_label']) ?>
                                    </div>
                                    <div class="fs-v2-muted fs-v2-small"><?= e($cev['activity_timestamp_wib']) ?> · Bobot V2: <?= $cev['v2_weight'] !== null ? number_format((float) $cev['v2_weight'], 4) : '—' ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="fs-v2-pagination">
            <div>
                Menampilkan <?= count($paged['items']) ?> dari <?= (int) $paged['total_items'] ?> <?= $viewMode === 'sessions' ? 'sesi' : 'event' ?>
                (Halaman <?= (int) $paged['page'] ?> / <?= (int) $paged['total_pages'] ?>)
            </div>
            <div class="fs-v2-pagination-actions">
                <?php if ($paged['page'] > 1): ?>
                    <a class="fs-v2-btn-secondary" href="<?= e($buildUrl(['v2_page' => (string) ($paged['page'] - 1)])) ?>">← Sebelumnya</a>
                <?php endif; ?>
                <?php if ($paged['page'] < $paged['total_pages']): ?>
                    <a class="fs-v2-btn-secondary" href="<?= e($buildUrl(['v2_page' => (string) ($paged['page'] + 1)])) ?>">Berikutnya →</a>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <script>
    function fsToggleV2Detail(rowId, triggerEl) {
        var row = document.getElementById(rowId);
        if (!row) return;
        var isOpen = row.classList.toggle('open');
        if (triggerEl && typeof triggerEl.setAttribute === 'function') {
            triggerEl.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }
    }
    </script>
    <?php
    return (string) ob_get_clean();
}
