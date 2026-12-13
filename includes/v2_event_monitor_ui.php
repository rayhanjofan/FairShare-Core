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
 * Kembalikan badge HTML untuk status atribusi identitas (terpisah dari status V2).
 */
function fs_v2_monitor_attribution_badge(bool $isUnattributed, string $contributorName): string
{
    if ($isUnattributed) {
        return '<span class="fs-v2-attr fs-v2-attr--unattributed">Unattributed</span>'
            . '<div style="font-size:10px; color:#94A3B8; margin-top:2px;">Identitas belum terverifikasi</div>';
    }
    return '<span class="fs-v2-attr fs-v2-attr--attributed">Attributed</span>'
        . '<div style="margin-top:2px;"><b>' . e($contributorName) . '</b></div>';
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
    <style>
        .fs-v2-monitor {
            font-family: Manrope, "Plus Jakarta Sans", system-ui, -apple-system, sans-serif;
            background: #0B0F19;
            color: #E2E8F0;
            border: 1px solid rgba(139, 92, 246, 0.28);
            border-radius: 14px;
            padding: 20px;
            margin-top: 20px;
            box-shadow: 0 14px 36px rgba(2, 6, 23, 0.35);
        }
        .fs-v2-monitor-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 14px;
        }
        .fs-v2-monitor-title {
            font-size: 16px;
            font-weight: 800;
            color: #F8FAFC;
            letter-spacing: -0.01em;
        }
        .fs-v2-monitor-sub {
            font-size: 12px;
            color: #94A3B8;
            margin-top: 3px;
        }
        .fs-v2-disclaimer {
            background: rgba(139, 92, 246, 0.12);
            border: 1px solid rgba(139, 92, 246, 0.35);
            color: #DDD6FE;
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 12px;
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .fs-v2-limit-notice {
            background: rgba(245, 158, 11, 0.12);
            border: 1px solid rgba(245, 158, 11, 0.35);
            color: #FDE68A;
            padding: 9px 14px;
            border-radius: 10px;
            font-size: 12px;
            margin-bottom: 14px;
        }
        .fs-v2-view-tabs {
            display: inline-flex;
            background: #111827;
            border: 1px solid #1E293B;
            border-radius: 10px;
            padding: 3px;
            gap: 4px;
            flex-wrap: wrap;
        }
        .fs-v2-view-tab {
            padding: 6px 12px;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 600;
            color: #94A3B8;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .fs-v2-view-tab.active {
            background: #7C3AED;
            color: #FFFFFF;
        }
        .fs-v2-kpi-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
            gap: 10px;
            margin-bottom: 16px;
        }
        .fs-v2-kpi {
            background: #111827;
            border: 1px solid #1E293B;
            border-radius: 10px;
            padding: 10px 12px;
        }
        .fs-v2-kpi-label {
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: #94A3B8;
        }
        .fs-v2-kpi-foot {
            font-size: 10px;
            color: #64748B;
            margin-top: 2px;
        }
        .fs-v2-kpi-val {
            font-size: 18px;
            font-weight: 800;
            margin-top: 2px;
            color: #F8FAFC;
        }
        .fs-v2-filter-bar {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
            gap: 10px;
            background: #111827;
            border: 1px solid #1E293B;
            border-radius: 10px;
            padding: 12px;
            margin-bottom: 14px;
            align-items: end;
        }
        .fs-v2-filter-bar label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            color: #94A3B8;
            margin-bottom: 4px;
        }
        .fs-v2-filter-bar select,
        .fs-v2-filter-bar input[type="date"] {
            width: 100%;
            box-sizing: border-box;
            background: #0B0F19;
            color: #F1F5F9;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 6px 9px;
            font-size: 12px;
        }
        .fs-v2-filter-actions {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }
        .fs-v2-btn-primary {
            background: #7C3AED;
            color: #FFFFFF;
            border: 1px solid #8B5CF6;
            border-radius: 8px;
            padding: 7px 14px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }
        .fs-v2-btn-secondary {
            background: #1E293B;
            color: #CBD5E1;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 7px 12px;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .fs-v2-scroll-hint {
            display: none;
            font-size: 11px;
            color: #A78BFA;
            margin-bottom: 6px;
        }
        .fs-v2-table-wrap {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border: 1px solid #1E293B;
            border-radius: 10px;
            background: #0F172A;
        }
        .fs-v2-table {
            width: 100%;
            min-width: 920px;
            border-collapse: collapse;
            font-size: 12px;
            text-align: left;
        }
        .fs-v2-table th {
            background: #111827;
            color: #94A3B8;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 10px 12px;
            border-bottom: 1px solid #1E293B;
            white-space: nowrap;
        }
        .fs-v2-table td {
            padding: 10px 12px;
            border-bottom: 1px solid rgba(30, 41, 59, 0.8);
            vertical-align: top;
            color: #E2E8F0;
        }
        .fs-v2-row-clickable {
            cursor: pointer;
            transition: background 0.12s ease;
        }
        .fs-v2-row-clickable:hover {
            background: rgba(139, 92, 246, 0.08);
        }
        .fs-v2-detail-row {
            display: none;
            background: #090D16;
        }
        .fs-v2-detail-row.open {
            display: table-row;
        }
        .fs-v2-detail-box {
            padding: 12px 14px;
            border-left: 3px solid #8B5CF6;
            background: #111827;
            border-radius: 8px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 12px;
        }
        .fs-v2-detail-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            color: #94A3B8;
            margin-bottom: 4px;
        }
        .fs-v2-attr {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.02em;
        }
        .fs-v2-attr--attributed {
            background: rgba(56, 189, 248, 0.14);
            color: #7DD3FC;
            border: 1px solid rgba(56, 189, 248, 0.35);
        }
        .fs-v2-attr--unattributed {
            background: rgba(245, 158, 11, 0.16);
            color: #FCD34D;
            border: 1px solid rgba(245, 158, 11, 0.4);
        }
        .fs-v2-badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }
        .fs-v2-badge--valid { background: rgba(45, 212, 191, 0.16); color: #2DD4BF; border: 1px solid rgba(45, 212, 191, 0.4); }
        .fs-v2-badge--consolidated { background: rgba(245, 158, 11, 0.16); color: #FBBF24; border: 1px solid rgba(245, 158, 11, 0.4); }
        .fs-v2-badge--rejected { background: rgba(248, 113, 113, 0.16); color: #F87171; border: 1px solid rgba(248, 113, 113, 0.4); }
        .fs-v2-badge--pending { background: rgba(148, 163, 184, 0.16); color: #CBD5E1; border: 1px solid rgba(148, 163, 184, 0.35); }
        .fs-v2-badge--legacy { background: rgba(100, 116, 139, 0.2); color: #94A3B8; border: 1px solid rgba(100, 116, 139, 0.4); }
        .fs-v2-conf {
            display: inline-block;
            font-size: 10px;
            font-weight: 600;
            padding: 2px 6px;
            border-radius: 6px;
            margin-top: 4px;
        }
        .fs-v2-conf--high { background: rgba(45, 212, 191, 0.12); color: #5EEAD4; }
        .fs-v2-conf--medium { background: rgba(139, 92, 246, 0.15); color: #C4B5FD; }
        .fs-v2-conf--session { background: rgba(245, 158, 11, 0.15); color: #FCD34D; }
        .fs-v2-conf--low, .fs-v2-conf--none { background: rgba(148, 163, 184, 0.12); color: #94A3B8; }
        .fs-v2-flag {
            display: inline-block;
            background: rgba(139, 92, 246, 0.18);
            color: #DDD6FE;
            border: 1px solid rgba(139, 92, 246, 0.35);
            border-radius: 6px;
            padding: 2px 6px;
            font-size: 10px;
            margin: 2px 4px 2px 0;
        }
        .fs-v2-progress-wrap {
            min-width: 145px;
        }
        .fs-v2-progress-track {
            height: 7px;
            width: 100%;
            background: #1E293B;
            border-radius: 999px;
            overflow: hidden;
        }
        .fs-v2-progress-fill {
            height: 100%;
            border-radius: 999px;
        }
        .fs-v2-bar-fill--valid { background: linear-gradient(90deg, #2DD4BF, #14B8A6); }
        .fs-v2-bar-fill--consolidated { background: #F59E0B; }
        .fs-v2-bar-fill--rejected { background: #EF4444; }
        .fs-v2-bar-fill--muted { background: #475569; }
        .fs-v2-progress-text {
            display: block;
            font-size: 11px;
            color: #CBD5E1;
            margin-top: 4px;
            font-weight: 600;
            white-space: nowrap;
        }
        .fs-v2-pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 14px;
            font-size: 12px;
            color: #94A3B8;
        }
        .fs-v2-empty {
            padding: 28px;
            text-align: center;
            color: #94A3B8;
            background: #111827;
            border: 1px dashed #334155;
            border-radius: 10px;
        }
        @media (max-width: 960px) {
            .fs-v2-scroll-hint {
                display: block;
            }
        }
        @media (max-width: 640px) {
            .fs-v2-monitor {
                padding: 14px;
            }
            .fs-v2-filter-bar {
                grid-template-columns: 1fr;
            }
            .fs-v2-detail-box {
                grid-template-columns: 1fr;
                max-width: calc(100vw - 60px);
            }
        }
    </style>

    <section id="v2-event-monitor" class="fs-v2-monitor">
        <div class="fs-v2-monitor-header">
            <div>
                <div class="fs-v2-monitor-title">V2 Event Activity Monitor</div>
                <div class="fs-v2-monitor-sub">Audit transparan per event dan per sesi aktivitas berdasarkan metadata <code>_fairshare_validation_v2</code>.</div>
            </div>
            <div class="fs-v2-view-tabs" role="tablist" aria-label="Mode tampilan V2">
                <a class="fs-v2-view-tab <?= $viewMode === 'events' ? 'active' : '' ?>" href="<?= e($buildUrl(['v2_view' => 'events', 'v2_page' => '1'])) ?>">
                    Tampilan per Event
                </a>
                <a class="fs-v2-view-tab <?= $viewMode === 'sessions' ? 'active' : '' ?>" href="<?= e($buildUrl(['v2_view' => 'sessions', 'v2_page' => '1'])) ?>">
                    Tampilan per Sesi Aktivitas
                </a>
            </div>
        </div>

        <div class="fs-v2-disclaimer">
            <span>ℹ️</span>
            <span>Shadow V2 adalah evaluasi eksperimental dan tidak memengaruhi nilai WEI resmi.</span>
        </div>

        <?php if ($isTruncated): ?>
            <div class="fs-v2-limit-notice">
                ⚠️ Menampilkan maksimal <?= number_format($eventLimit, 0, ',', '.') ?> event terbaru untuk menjaga performa. Gunakan filter di bawah untuk mempersempit pencarian.
            </div>
        <?php endif; ?>

        <div class="fs-v2-kpi-row">
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Total Event</div>
                <div class="fs-v2-kpi-val"><?= count($allEvents) ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">V2 Valid</div>
                <div class="fs-v2-kpi-val" style="color:#2DD4BF;"><?= $counts['valid'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">V2 Consolidated</div>
                <div class="fs-v2-kpi-val" style="color:#FBBF24;"><?= $counts['consolidated'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">V2 Rejected</div>
                <div class="fs-v2-kpi-val" style="color:#F87171;"><?= $counts['rejected'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Pending / Legacy</div>
                <div class="fs-v2-kpi-val" style="color:#CBD5E1;"><?= $counts['pending'] + $counts['legacy'] ?></div>
            </div>
            <div class="fs-v2-kpi">
                <div class="fs-v2-kpi-label">Unattributed</div>
                <div class="fs-v2-kpi-val" style="color:#FCD34D;"><?= $unattributedCount ?></div>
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
                    <option value="valid" <?= $filters['status'] === 'valid' ? 'selected' : '' ?>>Valid</option>
                    <option value="consolidated" <?= $filters['status'] === 'consolidated' ? 'selected' : '' ?>>Consolidated</option>
                    <option value="rejected" <?= $filters['status'] === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="legacy" <?= $filters['status'] === 'legacy' ? 'selected' : '' ?>>Legacy / Not Evaluated</option>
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
                        <option value="unattributed" <?= $filters['member'] === 'unattributed' ? 'selected' : '' ?>>Unattributed</option>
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
                <button type="submit" class="fs-v2-btn-primary">Terapkan</button>
                <a class="fs-v2-btn-secondary" href="<?= e('task_detail.php?id=' . urlencode($taskId) . '&audit_mode=v2&v2_view=' . urlencode($viewMode) . '#v2-event-monitor') ?>">Reset</a>
            </div>
        </form>

        <?php if (empty($paged['items'])): ?>
            <div class="fs-v2-empty">
                <b>Tidak ada aktivitas yang sesuai filter.</b>
                <p style="margin:6px 0 0; font-size:12px;">Ubah filter atau sinkronkan sumber aktivitas tugas ini.</p>
            </div>
        <?php elseif ($viewMode === 'events'): ?>
            <div class="fs-v2-scroll-hint">↔ Geser tabel ke kanan untuk melihat kolom V2 Evaluation &amp; Bobot Evaluasi V2.</div>
            <div class="fs-v2-table-wrap">
                <table class="fs-v2-table">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Kontributor (Atribusi)</th>
                            <th>Sumber</th>
                            <th>Aktivitas</th>
                            <th>Raw Delta</th>
                            <th>V1 Delta</th>
                            <th>V2 Delta</th>
                            <th>V2 Evaluation</th>
                            <th>Bobot Evaluasi V2</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paged['items'] as $idx => $ev): ?>
                            <?php $detailId = 'v2-ev-detail-' . $idx; ?>
                            <tr class="fs-v2-row-clickable" onclick="fsToggleV2Detail('<?= e($detailId) ?>')">
                                <td style="white-space:nowrap;">
                                    <span><?= e($ev['activity_timestamp_wib']) ?></span>
                                    <div style="font-size:10px; color:#A78BFA; margin-top:2px;">Klik untuk detail ▾</div>
                                </td>
                                <td>
                                    <?= fs_v2_monitor_attribution_badge(!empty($ev['is_unattributed']), (string) $ev['contributor_name']) ?>
                                </td>
                                <td><span style="font-weight:700; color:#C4B5FD;"><?= e($ev['source_label']) ?></span></td>
                                <td>
                                    <b><?= e($ev['activity_name']) ?></b>
                                    <?php if ($ev['activity_detail'] !== ''): ?>
                                        <div style="font-size:11px; color:#94A3B8; margin-top:2px; max-width:240px; word-break:break-word;"><?= e($ev['activity_detail']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= number_format((float) $ev['raw_delta'], 2) ?></td>
                                <td><?= number_format((float) $ev['v1_filtered_delta'], 2) ?></td>
                                <td><?= $ev['v2_filtered_delta'] !== null ? number_format((float) $ev['v2_filtered_delta'], 2) : '<span style="color:#64748B;">—</span>' ?></td>
                                <td>
                                    <?= fs_v2_monitor_status_badge((string) $ev['v2_status'], (string) $ev['v2_status_label']) ?>
                                    <div><?= fs_v2_monitor_confidence_badge($ev['evaluation_confidence']) ?></div>
                                    <?php if (!empty($ev['is_consolidated'])): ?>
                                        <div style="font-size:10px; color:#FCD34D; margin-top:3px;">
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
                                            <div class="fs-v2-detail-label">Alasan &amp; Scoring Reason</div>
                                            <div><b>Reason:</b> <span><?= e($ev['reason_display']) ?></span><?= $ev['reason'] !== null ? ' <code>(' . e($ev['reason']) . ')</code>' : '' ?></div>
                                            <div style="margin-top:4px;"><b>Scoring:</b> <span><?= e($ev['scoring_reason_label']) ?></span><?= $ev['scoring_reason'] !== null ? ' <code>(' . e($ev['scoring_reason']) . ')</code>' : '' ?></div>
                                            <div style="margin-top:4px;"><b>V2 Weight:</b> <?= $ev['v2_weight'] !== null ? number_format((float) $ev['v2_weight'], 4) : '—' ?></div>
                                        </div>
                                        <div>
                                            <div class="fs-v2-detail-label">Atribusi, Confidence &amp; Flags</div>
                                            <div>
                                                <b>Atribusi:</b>
                                                <span class="fs-v2-attr <?= !empty($ev['is_unattributed']) ? 'fs-v2-attr--unattributed' : 'fs-v2-attr--attributed' ?>">
                                                    <?= e((string) ($ev['attribution_status'] ?? (!empty($ev['is_unattributed']) ? 'unattributed' : 'attributed'))) ?>
                                                </span>
                                            </div>
                                            <div style="margin-top:4px;"><?= fs_v2_monitor_confidence_badge($ev['evaluation_confidence']) ?></div>
                                            <div style="margin-top:6px;">
                                                <?php if (!empty($ev['behavioral_flags'])): ?>
                                                    <?php foreach ($ev['behavioral_flags'] as $flag): ?>
                                                        <span class="fs-v2-flag"><?= e($flag) ?></span>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <span style="color:#64748B; font-size:11px;">Tidak ada behavioral flag</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div>
                                            <div class="fs-v2-detail-label">Informasi Sesi &amp; Konsolidasi</div>
                                            <div><b>Session ID:</b> <?= $ev['session_id'] !== null ? '<code>' . e($ev['session_id']) . '</code>' : '—' ?></div>
                                            <div style="margin-top:3px;"><b>Window:</b> <?= $ev['session_window_minutes'] !== null ? (int) $ev['session_window_minutes'] . ' menit' : '—' ?></div>
                                            <div style="margin-top:3px;">
                                                <?php if (!empty($ev['is_consolidated'])): ?>
                                                    <span style="color:#FBBF24;">Event telah digabung ke sesi terkait (bukan ditolak).</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'pending'): ?>
                                                    <span style="color:#CBD5E1;">Menunggu evaluasi Shadow V2.</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'rejected'): ?>
                                                    <span style="color:#F87171;">Tidak diakui V2 sebagai kontribusi valid.</span>
                                                <?php elseif (($ev['v2_status'] ?? '') === 'legacy'): ?>
                                                    <span style="color:#94A3B8;">Event pra-V2 (Belum dievaluasi V2).</span>
                                                <?php else: ?>
                                                    <span style="color:#2DD4BF;">Event lolos validasi Shadow V2.</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <!-- TAMPILAN PER SESI AKTIVITAS -->
            <div class="fs-v2-scroll-hint">↔ Geser tabel ke kanan untuk melihat kolom Status Sesi &amp; Bobot Evaluasi Sesi V2.</div>
            <div class="fs-v2-table-wrap">
                <table class="fs-v2-table">
                    <thead>
                        <tr>
                            <th>Rentang Waktu</th>
                            <th>Kontributor (Atribusi)</th>
                            <th>Sumber</th>
                            <th>Session ID</th>
                            <th>Jumlah Event</th>
                            <th>V1 Delta</th>
                            <th>Agregat V2 Weight</th>
                            <th>Status Sesi</th>
                            <th>Bobot Evaluasi Sesi V2</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paged['items'] as $sIdx => $sess): ?>
                            <?php $sessDetailId = 'v2-sess-detail-' . $sIdx; ?>
                            <tr class="fs-v2-row-clickable" onclick="fsToggleV2Detail('<?= e($sessDetailId) ?>')">
                                <td style="white-space:nowrap;">
                                    <div><?= e($sess['latest_timestamp_wib']) ?></div>
                                    <?php if ($sess['earliest_timestamp_wib'] !== $sess['latest_timestamp_wib']): ?>
                                        <div style="font-size:10px; color:#94A3B8;">Mulai: <?= e($sess['earliest_timestamp_wib']) ?></div>
                                    <?php endif; ?>
                                    <div style="font-size:10px; color:#A78BFA; margin-top:2px;">Lihat <?= (int) $sess['event_count'] ?> event ▾</div>
                                </td>
                                <td>
                                    <?= fs_v2_monitor_attribution_badge(!empty($sess['is_unattributed']), (string) $sess['contributor_name']) ?>
                                </td>
                                <td><span style="font-weight:700; color:#C4B5FD;"><?= e($sess['source_label']) ?></span></td>
                                <td>
                                    <?php if ($sess['session_id'] !== null): ?>
                                        <code><?= e($sess['session_id']) ?></code>
                                        <?php if ($sess['session_window_minutes'] !== null): ?>
                                            <div style="font-size:10px; color:#94A3B8;">Window <?= (int) $sess['session_window_minutes'] ?>m</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color:#64748B;">Tanpa Session ID (Mandiri)</span>
                                    <?php endif; ?>
                                </td>
                                <td><b><?= (int) $sess['event_count'] ?></b> event</td>
                                <td><?= number_format((float) $sess['v1_total_filtered_delta'], 2) ?></td>
                                <td><b><?= number_format((float) $sess['v2_total_weight'], 4) ?></b></td>
                                <td>
                                    <?= fs_v2_monitor_status_badge((string) $sess['primary_status']) ?>
                                    <div style="font-size:10px; color:#94A3B8; margin-top:3px;">
                                        Valid: <?= (int) $sess['status_counts']['valid'] ?> · Consol: <?= (int) $sess['status_counts']['consolidated'] ?>
                                    </div>
                                </td>
                                <td><?= fs_v2_monitor_progress_bar((string) $sess['primary_status'], (float) $sess['progress_percent'], (string) $sess['progress_label']) ?></td>
                            </tr>
                            <tr id="<?= e($sessDetailId) ?>" class="fs-v2-detail-row">
                                <td colspan="9">
                                    <div style="padding:10px 12px; background:#111827; border-left:3px solid #2DD4BF; border-radius:8px;">
                                        <div class="fs-v2-detail-label" style="margin-bottom:8px;">Event Penyusun Sesi (<?= (int) $sess['event_count'] ?> event)</div>
                                        <table class="fs-v2-table" style="font-size:11px; min-width:680px;">
                                            <thead>
                                                <tr>
                                                    <th>Waktu</th>
                                                    <th>Aktivitas</th>
                                                    <th>Status V2</th>
                                                    <th>V2 Weight</th>
                                                    <th>Alasan</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($sess['events'] as $cev): ?>
                                                    <tr>
                                                        <td><?= e($cev['activity_timestamp_wib']) ?></td>
                                                        <td><b><?= e($cev['activity_name']) ?></b> <?= $cev['activity_detail'] !== '' ? '— ' . e($cev['activity_detail']) : '' ?></td>
                                                        <td><?= fs_v2_monitor_status_badge((string) $cev['v2_status'], (string) $cev['v2_status_label']) ?></td>
                                                        <td><?= $cev['v2_weight'] !== null ? number_format((float) $cev['v2_weight'], 4) : '—' ?></td>
                                                        <td><?= e($cev['reason'] !== null ? $cev['reason'] : $cev['scoring_reason_label']) ?></td>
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
        <?php endif; ?>

        <div class="fs-v2-pagination">
            <div>
                Menampilkan <?= count($paged['items']) ?> dari <?= (int) $paged['total_items'] ?> <?= $viewMode === 'sessions' ? 'sesi' : 'event' ?>
                (Halaman <?= (int) $paged['page'] ?> / <?= (int) $paged['total_pages'] ?>)
            </div>
            <div style="display:flex; gap:8px;">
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
    function fsToggleV2Detail(rowId) {
        var row = document.getElementById(rowId);
        if (!row) return;
        row.classList.toggle('open');
    }
    </script>
    <?php
    return (string) ob_get_clean();
}
