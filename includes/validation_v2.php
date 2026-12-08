<?php
declare(strict_types=1);

/**
 * FairShare Meaningful Contribution Validation V2 (Shadow Mode)
 *
 * Evaluator paralel terpadu untuk Google Docs dan GitHub:
 * - Session-based validation (sliding window berbasis UTC, anchor deterministik)
 * - GitHub commit detail filtering (empty, whitespace-only, lockfile/generated, mixed, small fix)
 * - GitHub commit splitting detection (10-minute overlapping-file trivial commits)
 * - Behavioral anti-gaming audit flags (tanpa hukuman otomatis)
 * - Content volume & weighted contribution scoring (diminishing returns, capped)
 * - Shadow Report V1 vs V2 (read-only)
 *
 * ATURAN SHADOW MODE:
 * - TIDAK pernah mengubah filtered_delta V1, validation_status V1, raw_delta V1, atau WEI produksi.
 * - Hasil V2 hanya disimpan di metadata._fairshare_validation_v2.
 */

require_once __DIR__ . '/telemetry_validator.php';
require_once __DIR__ . '/contribution_engine.php';

if (!defined('FS_V2_VERSION')) {
    define('FS_V2_VERSION', 2);
}
if (!defined('FS_V2_GDOCS_SESSION_WINDOW_MINUTES')) {
    define('FS_V2_GDOCS_SESSION_WINDOW_MINUTES', 20);
}
if (!defined('FS_V2_GITHUB_SPLIT_WINDOW_MINUTES')) {
    define('FS_V2_GITHUB_SPLIT_WINDOW_MINUTES', 10);
}

/**
 * Klasifikasi apakah path file GitHub termasuk generated/lockfile/vendor/binary.
 * Menggunakan aturan konservatif agar tidak salah menolak source code proyek.
 *
 * @return array{is_non_substantive: bool, is_binary_ext: bool, category: string}
 */
function fs_v2_classify_github_file(string $filename): array
{
    $normalized = str_replace('\\', '/', strtolower(trim($filename)));
    $base = basename($normalized);

    $lockfiles = [
        'package-lock.json',
        'composer.lock',
        'yarn.lock',
        'pnpm-lock.yaml',
        'bun.lockb',
        'poetry.lock',
        'cargo.lock',
        'gemfile.lock',
    ];
    if (in_array($base, $lockfiles, true)) {
        return ['is_non_substantive' => true, 'is_binary_ext' => false, 'category' => 'lockfile'];
    }

    if (preg_match('#(^|/)(vendor|node_modules|dist|build)/#', $normalized)) {
        return ['is_non_substantive' => true, 'is_binary_ext' => false, 'category' => 'vendor_or_build'];
    }

    if (str_ends_with($base, '.min.js') || str_ends_with($base, '.min.css') || str_ends_with($base, '.js.map') || str_ends_with($base, '.css.map')) {
        return ['is_non_substantive' => true, 'is_binary_ext' => false, 'category' => 'generated_asset'];
    }

    $binaryExts = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'pdf', 'zip', 'tar', 'gz', 'woff', 'woff2', 'ttf', 'eot', 'exe', 'dll', 'so', 'bin'];
    $ext = pathinfo($base, PATHINFO_EXTENSION);
    if ($ext !== '' && in_array($ext, $binaryExts, true)) {
        return ['is_non_substantive' => false, 'is_binary_ext' => true, 'category' => 'binary'];
    }

    return ['is_non_substantive' => false, 'is_binary_ext' => false, 'category' => 'substantive'];
}

/**
 * Periksa patch diff teks untuk memisahkan perubahan substantif vs whitespace-only.
 * Hanya mengembalikan hasil pasti jika patch lengkap tersedia.
 *
 * @return array{patch_complete: bool, substantive_additions: int, substantive_deletions: int, whitespace_only_lines: int}
 */
function fs_v2_analyze_patch_lines(?string $patch): array
{
    if ($patch === null || trim($patch) === '') {
        return [
            'patch_complete' => false,
            'substantive_additions' => 0,
            'substantive_deletions' => 0,
            'whitespace_only_lines' => 0,
        ];
    }

    $addedNonWs = [];
    $deletedNonWs = [];
    $wsOnlyCount = 0;

    $lines = preg_split('/\r\n|\n|\r/', $patch) ?: [];
    foreach ($lines as $line) {
        if ($line === '' || str_starts_with($line, '@@') || str_starts_with($line, '+++') || str_starts_with($line, '---') || str_starts_with($line, '\ No newline')) {
            continue;
        }
        $prefix = $line[0];
        if ($prefix !== '+' && $prefix !== '-') {
            continue;
        }
        $body = substr($line, 1);
        $stripped = preg_replace('/\s+/', '', $body) ?? '';
        if ($stripped === '') {
            $wsOnlyCount++;
            continue;
        }
        if ($prefix === '+') {
            $addedNonWs[] = $stripped;
        } else {
            $deletedNonWs[] = $stripped;
        }
    }

    // Jika baris yang ditambah dan dihapus identik setelah menghapus whitespace (pure reindent/whitespace change)
    $addPool = $addedNonWs;
    $delPool = $deletedNonWs;
    if ($addPool !== [] && $delPool !== [] && count($addPool) === count($delPool)) {
        $sortedAdd = $addPool;
        $sortedDel = $delPool;
        sort($sortedAdd);
        sort($sortedDel);
        if ($sortedAdd === $sortedDel) {
            $wsOnlyCount += count($addPool) + count($delPool);
            $addPool = [];
            $delPool = [];
        }
    }

    return [
        'patch_complete' => true,
        'substantive_additions' => count($addPool),
        'substantive_deletions' => count($delPool),
        'whitespace_only_lines' => $wsOnlyCount,
    ];
}

/**
 * Ekstrak metrik baris & file GitHub dari respons commit detail API.
 * Tidak menyimpan isi patch ke hasil akhir demi privasi dan ukuran DB.
 */
function fs_v2_extract_github_metrics(?array $commitDetail, string $commitMessage = ''): array
{
    if ($commitDetail === null) {
        return [
            'detail_available' => false,
            'additions' => 0,
            'deletions' => 0,
            'substantive_additions' => 0,
            'substantive_deletions' => 0,
            'whitespace_only_lines' => 0,
            'changed_files' => 0,
            'added_files' => 0,
            'modified_files' => 0,
            'deleted_files' => 0,
            'renamed_files' => 0,
            'generated_files' => 0,
            'binary_files' => 0,
            'substantive_files_count' => 0,
            'substantive_filenames' => [],
            'all_patches_complete' => false,
            'is_small_fix_signal' => false,
            'is_security_signal' => false,
        ];
    }

    $stats = is_array($commitDetail['stats'] ?? null) ? $commitDetail['stats'] : [];
    $files = is_array($commitDetail['files'] ?? null) ? $commitDetail['files'] : [];
    $msg = strtolower(trim($commitMessage !== '' ? $commitMessage : (string) ($commitDetail['commit']['message'] ?? '')));

    $additions = (int) ($stats['additions'] ?? 0);
    $deletions = (int) ($stats['deletions'] ?? 0);
    $addedFiles = 0;
    $modifiedFiles = 0;
    $deletedFiles = 0;
    $renamedFiles = 0;
    $generatedFiles = 0;
    $binaryFiles = 0;
    $substantiveFilesCount = 0;
    $substantiveAdditions = 0;
    $substantiveDeletions = 0;
    $whitespaceOnlyLines = 0;
    $substantiveFilenames = [];
    $allPatchesComplete = true;

    foreach ($files as $f) {
        if (!is_array($f)) {
            continue;
        }
        $fname = (string) ($f['filename'] ?? '');
        $status = strtolower((string) ($f['status'] ?? 'modified'));
        match ($status) {
            'added' => $addedFiles++,
            'removed', 'deleted' => $deletedFiles++,
            'renamed' => $renamedFiles++,
            default => $modifiedFiles++,
        };

        $fAdd = (int) ($f['additions'] ?? 0);
        $fDel = (int) ($f['deletions'] ?? 0);
        if (!isset($stats['additions'])) {
            $additions += $fAdd;
            $deletions += $fDel;
        }

        $cls = fs_v2_classify_github_file($fname);
        if ($cls['is_non_substantive']) {
            $generatedFiles++;
            continue;
        }

        $substantiveFilesCount++;
        $substantiveFilenames[] = $fname;

        $hasPatch = array_key_exists('patch', $f) && is_string($f['patch']) && trim($f['patch']) !== '';
        if ($cls['is_binary_ext'] || (!$hasPatch && ($fAdd + $fDel) === 0 && $status !== 'renamed')) {
            if ($cls['is_binary_ext']) {
                $binaryFiles++;
            } else {
                $allPatchesComplete = false;
            }
            continue;
        }

        if ($hasPatch) {
            $patchStats = fs_v2_analyze_patch_lines((string) $f['patch']);
            $substantiveAdditions += $patchStats['substantive_additions'];
            $substantiveDeletions += $patchStats['substantive_deletions'];
            $whitespaceOnlyLines += $patchStats['whitespace_only_lines'];
        } else {
            // Patch tidak tersedia (mis. file sangat besar atau truncated oleh API): jangan tebak whitespace-only
            $allPatchesComplete = false;
            $substantiveAdditions += $fAdd;
            $substantiveDeletions += $fDel;
        }
    }

    if ($files === []) {
        $allPatchesComplete = true;
    }

    $isSecuritySignal = (bool) preg_match('/\b(security|sec|cve|vuln|xss|csrf|sqli|auth)\b/i', $msg);
    $isSmallFixSignal = $isSecuritySignal || (bool) preg_match('/\b(fix|hotfix|bug|patch|test|tests)\b/i', $msg);

    return [
        'detail_available' => true,
        'additions' => $additions,
        'deletions' => $deletions,
        'substantive_additions' => $substantiveAdditions,
        'substantive_deletions' => $substantiveDeletions,
        'whitespace_only_lines' => $whitespaceOnlyLines,
        'changed_files' => count($files),
        'added_files' => $addedFiles,
        'modified_files' => $modifiedFiles,
        'deleted_files' => $deletedFiles,
        'renamed_files' => $renamedFiles,
        'generated_files' => $generatedFiles,
        'binary_files' => $binaryFiles,
        'substantive_files_count' => $substantiveFilesCount,
        'substantive_filenames' => array_slice($substantiveFilenames, 0, 20),
        'all_patches_complete' => $allPatchesComplete,
        'is_small_fix_signal' => $isSmallFixSignal,
        'is_security_signal' => $isSecuritySignal,
    ];
}

/**
 * Hitung weighted contribution score untuk GitHub (diminishing returns, capped [0.15, 1.0]).
 * Memisahkan additions, deletions, file count, dan menjaga perubahan kecil yang penting.
 */
function fs_v2_score_github(array $metrics): float
{
    $subAdd = max(0, (int) ($metrics['substantive_additions'] ?? 0));
    $subDel = max(0, (int) ($metrics['substantive_deletions'] ?? 0));
    $subFiles = max(0, (int) ($metrics['substantive_files_count'] ?? 0));
    $addedFiles = max(0, (int) ($metrics['added_files'] ?? 0));
    $isSmallFix = (bool) ($metrics['is_small_fix_signal'] ?? false);

    if ($subAdd === 0 && $subDel === 0 && $subFiles === 0) {
        return 0.0;
    }

    // Diminishing returns log1p: mencegah LOC linear mendominasi WEI
    $addScore = min(0.55, 0.55 * (log1p($subAdd) / log1p(120)));
    $delScore = min(0.25, 0.25 * (log1p($subDel) / log1p(80)));
    $fileScore = min(0.20, 0.20 * (min($subFiles, 5) / 5.0));
    $newFileBonus = $addedFiles > 0 ? min(0.08, 0.04 * $addedFiles) : 0.0;
    $fixFloor = $isSmallFix ? 0.25 : 0.15;

    $raw = $addScore + $delScore + $fileScore + $newFileBonus;
    $bounded = max($fixFloor, min(1.0, $raw));
    return round($bounded, 4);
}

/**
 * Hitung weighted contribution score untuk Google Docs bila metrik konten tersedia.
 * Mengabaikan perubahan font/margin/spasi dan tidak menjadikan page count sebagai bobot tunggal.
 */
function fs_v2_score_gdocs(array $docMetrics): array
{
    $wordsAdded = max(0, (int) ($docMetrics['words_added'] ?? 0));
    $wordsDeleted = max(0, (int) ($docMetrics['words_deleted'] ?? 0));
    $charsAdded = max(0, (int) ($docMetrics['non_whitespace_chars_added'] ?? 0));
    $charsDeleted = max(0, (int) ($docMetrics['non_whitespace_chars_deleted'] ?? 0));
    $parasAdded = max(0, (int) ($docMetrics['paragraphs_added'] ?? 0));
    $parasDeleted = max(0, (int) ($docMetrics['paragraphs_deleted'] ?? 0));
    $tablesChanged = max(0, (int) ($docMetrics['tables_or_rows_added'] ?? 0) + (int) ($docMetrics['tables_or_rows_deleted'] ?? 0));
    $structural = max(0, (int) ($docMetrics['structural_changes'] ?? ($parasAdded + $parasDeleted + $tablesChanged)));
    $pagesBefore = max(0, (int) ($docMetrics['page_count_before'] ?? 0));
    $pagesAfter = max(0, (int) ($docMetrics['page_count_after'] ?? 0));
    $estPagesFilled = max(0.0, (float) ($docMetrics['estimated_pages_filled'] ?? 0.0));

    $flags = [];

    // Perubahan hanya spasi, font, margin, atau halaman kosong tanpa konten substantif
    if ($charsAdded === 0 && $charsDeleted === 0 && $structural === 0) {
        return [
            'status' => 'rejected',
            'shadow_filtered_delta' => 0.0,
            'shadow_weight' => 0.0,
            'reason' => 'whitespace_or_layout_only',
            'flags' => $pagesAfter > $pagesBefore ? ['empty_page_or_layout_only'] : [],
        ];
    }

    // Deteksi penghapusan masif tanpa penambahan berarti
    if ($wordsDeleted >= 200 && $wordsAdded < 10) {
        $flags[] = 'possible_churn';
    }

    // Hitung skor dengan diminishing returns terpisah untuk penambahan dan penghapusan
    $addVolume = $wordsAdded > 0 ? $wordsAdded : ($charsAdded / 5.0);
    $delVolume = $wordsDeleted > 0 ? $wordsDeleted : ($charsDeleted / 5.0);

    $addScore = min(0.65, 0.65 * (log1p($addVolume) / log1p(250)));
    // Penghapusan masif di-cap rendah agar delete massal tidak otomatis mendapat skor besar
    $delScore = min(0.20, 0.20 * (log1p(min($delVolume, 120)) / log1p(120)));
    $structScore = min(0.15, 0.15 * (min($structural, 6) / 6.0));
    // Halaman terisi hanya sinyal tambahan kecil (maks 0.05), bukan sumber bobot tunggal
    $pageBonus = min(0.05, 0.05 * min(1.0, $estPagesFilled));

    $raw = $addScore + $delScore + $structScore + $pageBonus;
    // Perubahan kecil bermakna (mis. 1 kalimat >= 5 kata atau >= 20 char non-ws atau struktur berubah)
    $isMeaningfulSmall = ($wordsAdded >= 3 || $charsAdded >= 15 || $structural >= 1 || ($wordsDeleted >= 5 && $wordsDeleted < 200));
    $floor = $isMeaningfulSmall ? 0.15 : 0.05;

    $weight = round(max($floor, min(1.0, $raw)), 4);
    return [
        'status' => 'valid',
        'shadow_filtered_delta' => 1.0,
        'shadow_weight' => $weight,
        'reason' => null,
        'flags' => $flags,
    ];
}

/**
 * Session Engine terpusat (deterministik, sliding gap window, independen dari PHP default timezone).
 * Menjamin event out-of-order tetap menghasilkan tepat satu anchor (event paling awal).
 *
 * @param array<int, array<string, mixed>> $clusterEvents Event dalam identitas sesi yang sama
 * @return array<string, array{session_id: string, is_anchor: bool, anchor_external_id: string, cluster_size: int}>
 */
function fs_v2_resolve_sessions(array $clusterEvents, int $windowMinutes = FS_V2_GDOCS_SESSION_WINDOW_MINUTES): array
{
    $windowSeconds = max(60, $windowMinutes * 60);
    $normalized = [];

    foreach ($clusterEvents as $ev) {
        if (!empty($ev['is_legacy_v1'])) {
            continue;
        }
        $extId = (string) ($ev['external_id'] ?? '');
        $utc = fs_normalize_timestamp_to_utc((string) ($ev['activity_timestamp'] ?? ''));
        if ($extId === '' || $utc === null) {
            continue;
        }
        $epoch = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
        $normalized[] = [
            'external_id' => $extId,
            'utc' => $utc,
            'epoch' => $epoch,
            'is_persisted_v2' => !empty($ev['is_persisted_v2']),
            'persisted_shadow_status' => isset($ev['persisted_shadow_status']) ? strtolower(trim((string) $ev['persisted_shadow_status'])) : null,
            'persisted_session_id' => isset($ev['persisted_session_id']) && trim((string) $ev['persisted_session_id']) !== '' ? trim((string) $ev['persisted_session_id']) : null,
            'identity' => implode('|', [
                strtolower((string) ($ev['task_id'] ?? '')),
                strtolower((string) ($ev['user_id'] ?? '')),
                strtolower((string) ($ev['source'] ?? '')),
                (string) ($ev['document_id'] ?? ($ev['repository'] ?? '')),
            ]),
        ];
    }

    // Group by strict session identity (never mix task, user, source, or document_id)
    $byIdentity = [];
    foreach ($normalized as $item) {
        $byIdentity[$item['identity']][] = $item;
    }

    $assignments = [];
    foreach ($byIdentity as $identity => $items) {
        // Sort deterministically by UTC epoch ASC, then external_id ASC
        usort($items, static function (array $a, array $b): int {
            if ($a['epoch'] !== $b['epoch']) {
                return $a['epoch'] <=> $b['epoch'];
            }
            return strcmp($a['external_id'], $b['external_id']);
        });

        $sessions = [];
        $currentSession = [];
        $lastEpoch = null;

        foreach ($items as $item) {
            if ($lastEpoch === null || ($item['epoch'] - $lastEpoch) <= $windowSeconds) {
                $currentSession[] = $item;
            } else {
                $sessions[] = $currentSession;
                $currentSession = [$item];
            }
            $lastEpoch = $item['epoch'];
        }
        if ($currentSession !== []) {
            $sessions[] = $currentSession;
        }

        foreach ($sessions as $sessionItems) {
            // Buang orphan persisted 'consolidated' yang muncul sebelum persisted 'valid' anchor pertama
            // (atau seluruhnya jika klaster tidak memiliki satupun persisted 'valid' anchor).
            $filteredItems = [];
            $seenValidPersistedAnchor = false;
            foreach ($sessionItems as $item) {
                $isPersisted = !empty($item['is_persisted_v2']);
                $pStatus = $item['persisted_shadow_status'] ?? null;
                if ($isPersisted && $pStatus === 'valid') {
                    $seenValidPersistedAnchor = true;
                    $filteredItems[] = $item;
                } elseif ($isPersisted && $pStatus === 'consolidated') {
                    if ($seenValidPersistedAnchor) {
                        $filteredItems[] = $item;
                    }
                    // Jika belum ada persisted valid anchor, consolidated ini orphan -> jangan jadikan anchor
                } else {
                    // Event batch saat ini (belum dipersist)
                    $filteredItems[] = $item;
                }
            }

            if ($filteredItems === []) {
                continue;
            }

            // Jika terdapat persisted 'valid' anchor, pertahankan session_id historisnya jika event batch baru tidak mendahuluinya
            $anchor = $filteredItems[0];
            $sessionId = (!empty($anchor['is_persisted_v2']) && ($anchor['persisted_shadow_status'] ?? '') === 'valid' && !empty($anchor['persisted_session_id']))
                ? (string) $anchor['persisted_session_id']
                : ('sess_' . substr(hash('sha256', $identity . '|' . $anchor['utc'] . '|' . $anchor['external_id']), 0, 16));
            $count = count($filteredItems);
            foreach ($filteredItems as $idx => $item) {
                $assignments[$item['external_id']] = [
                    'session_id' => $sessionId,
                    'is_anchor' => $idx === 0,
                    'anchor_external_id' => $anchor['external_id'],
                    'cluster_size' => $count,
                ];
            }
        }
    }

    return $assignments;
}

/**
 * Evaluasi batch atau satu event menggunakan Meaningful Contribution Validation V2 (Shadow Mode).
 *
 * @param array<int, array<string, mixed>> $events Daftar event beserta v1_validation dan optional commit_detail / v2_doc_metrics
 * @return array<string, array<string, mixed>> Map [external_id => _fairshare_validation_v2]
 */
function fs_v2_evaluate_batch(array $events, array $options = []): array
{
    $gdocsWindow = (int) ($options['gdocs_session_window_minutes'] ?? FS_V2_GDOCS_SESSION_WINDOW_MINUTES);
    $githubSplitWindow = (int) ($options['github_split_window_minutes'] ?? FS_V2_GITHUB_SPLIT_WINDOW_MINUTES);
    $evaluatedAt = gmdate('Y-m-d\TH:i:s\Z');

    // Pisahkan event valid V1 per source untuk analisis sesi & behavioral
    $gdocsCandidates = [];
    $githubCandidates = [];
    $githubMetricsByExt = [];

    foreach ($events as $ev) {
        $extId = (string) ($ev['external_id'] ?? '');
        $v1 = is_array($ev['v1_validation'] ?? null) ? $ev['v1_validation'] : [];
        if ($extId === '' || empty($v1['is_valid'])) {
            continue;
        }
        $src = strtolower((string) ($ev['source'] ?? ''));
        if ($src === 'gdocs') {
            if (!empty($ev['is_legacy_v1'])) {
                continue;
            }
            $gdocsCandidates[] = $ev;
        } elseif ($src === 'github') {
            $detail = is_array($ev['commit_detail'] ?? null) ? $ev['commit_detail'] : null;
            $metrics = fs_v2_extract_github_metrics($detail, (string) ($ev['commit_message'] ?? ''));
            $githubMetricsByExt[$extId] = $metrics;
            $githubCandidates[] = $ev + ['_metrics' => $metrics];
        }
    }

    // 1. Google Docs Session Engine
    $gdocsSessions = fs_v2_resolve_sessions($gdocsCandidates, $gdocsWindow);

    // 2. GitHub Commit Splitting Engine (10 menit, >3 trivial commits <5 substantive lines pada file tumpang tindih)
    $githubSplitConsolidated = [];
    $githubSplitSessionIds = [];
    $githubByScope = [];
    foreach ($githubCandidates as $ev) {
        $extId = (string) ($ev['external_id'] ?? '');
        $m = $githubMetricsByExt[$extId];
        $subLines = (int) $m['substantive_additions'] + (int) $m['substantive_deletions'];
        if (!$m['detail_available'] || $m['changed_files'] === 0 || $subLines >= 5 || $m['substantive_files_count'] === 0) {
            continue;
        }
        $utc = fs_normalize_timestamp_to_utc((string) ($ev['activity_timestamp'] ?? ''));
        if ($utc === null) {
            continue;
        }
        $scopeKey = implode('|', [
            strtolower((string) ($ev['task_id'] ?? '')),
            strtolower((string) ($ev['user_id'] ?? '')),
            strtolower((string) ($ev['repository'] ?? '')),
        ]);
        $githubByScope[$scopeKey][] = [
            'external_id' => $extId,
            'utc' => $utc,
            'epoch' => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(),
            'files' => $m['substantive_filenames'],
        ];
    }

    foreach ($githubByScope as $scopeKey => $trivialList) {
        usort($trivialList, static fn(array $a, array $b): int => $a['epoch'] !== $b['epoch'] ? ($a['epoch'] <=> $b['epoch']) : strcmp($a['external_id'], $b['external_id']));
        $splitWindowSec = $githubSplitWindow * 60;
        $clusters = [];
        $cur = [];
        foreach ($trivialList as $item) {
            if ($cur === []) {
                $cur[] = $item;
                continue;
            }
            $firstEpoch = $cur[0]['epoch'];
            $overlaps = false;
            foreach ($cur as $prev) {
                if (array_intersect($item['files'], $prev['files']) !== []) {
                    $overlaps = true;
                    break;
                }
            }
            if (($item['epoch'] - $firstEpoch) <= $splitWindowSec && $overlaps) {
                $cur[] = $item;
            } else {
                $clusters[] = $cur;
                $cur = [$item];
            }
        }
        if ($cur !== []) {
            $clusters[] = $cur;
        }

        foreach ($clusters as $cluster) {
            if (count($cluster) > 3) {
                $anchor = $cluster[0];
                $sessId = 'ghsplit_' . substr(hash('sha256', $scopeKey . '|' . $anchor['utc'] . '|' . $anchor['external_id']), 0, 14);
                foreach ($cluster as $idx => $item) {
                    $githubSplitSessionIds[$item['external_id']] = $sessId;
                    if ($idx > 0) {
                        $githubSplitConsolidated[$item['external_id']] = true;
                    }
                }
            }
        }
    }

    // 3. Evaluasi tiap event dan hasilkan payload shadow V2 konsisten
    $results = [];
    foreach ($events as $ev) {
        if (!empty($ev['is_legacy_v1'])) {
            continue;
        }
        $extId = (string) ($ev['external_id'] ?? '');
        if ($extId === '') {
            continue;
        }
        $v1 = is_array($ev['v1_validation'] ?? null) ? $ev['v1_validation'] : [];
        $src = strtolower((string) ($ev['source'] ?? ''));

        if (empty($v1['is_valid'])) {
            $v1Status = (string) ($v1['validation_status'] ?? 'rejected');
            $shadowStatus = $v1Status === 'pending' ? 'pending' : 'rejected';
            $results[$extId] = [
                'version' => FS_V2_VERSION,
                'mode' => 'shadow',
                'shadow_status' => $shadowStatus,
                'shadow_filtered_delta' => $shadowStatus === 'pending' ? null : 0.0,
                'shadow_weight' => $shadowStatus === 'pending' ? null : 0.0,
                'reason' => $v1['validation_reason'] ?? 'v1_rejected',
                'scoring_reason' => 'v1_validation_failed',
                'session_id' => null,
                'session_window_minutes' => $src === 'github' ? $githubSplitWindow : $gdocsWindow,
                'baseline_available' => false,
                'evaluation_confidence' => 'high',
                'behavioral_flags' => [],
                'evaluated_at' => $evaluatedAt,
                'signals' => [],
            ];
            continue;
        }

        if ($src === 'gdocs') {
            $sess = $gdocsSessions[$extId] ?? ['session_id' => null, 'is_anchor' => true, 'cluster_size' => 1];
            $docMetrics = is_array($ev['v2_doc_metrics'] ?? null) ? $ev['v2_doc_metrics'] : null;
            $baselineAvailable = $docMetrics !== null;
            $flags = [];
            if ($sess['cluster_size'] >= 3) {
                $flags[] = 'repeated_micro_edit';
            }
            if ($sess['cluster_size'] >= 8) {
                $flags[] = 'suspicious_burst';
            }

            if (!$sess['is_anchor']) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'consolidated',
                    'shadow_filtered_delta' => 0.0,
                    'shadow_weight' => 0.0,
                    'reason' => 'session_consolidated',
                    'scoring_reason' => 'gdocs_session_consolidated',
                    'session_id' => $sess['session_id'],
                    'session_window_minutes' => $gdocsWindow,
                    'baseline_available' => $baselineAvailable,
                    'evaluation_confidence' => $baselineAvailable ? 'high' : 'session_only',
                    'behavioral_flags' => $flags,
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $docMetrics ?? ['note' => 'Drive Activity API does not provide content diff; session window applied.'],
                ];
                continue;
            }

            if ($baselineAvailable) {
                $scored = fs_v2_score_gdocs($docMetrics);
                $flags = array_values(array_unique(array_merge($flags, $scored['flags'])));
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => $scored['status'],
                    'shadow_filtered_delta' => $scored['shadow_filtered_delta'],
                    'shadow_weight' => $scored['shadow_weight'],
                    'reason' => $scored['reason'],
                    'scoring_reason' => $scored['status'] === 'valid' ? 'gdocs_weighted_content_diff' : $scored['reason'],
                    'session_id' => $sess['session_id'],
                    'session_window_minutes' => $gdocsWindow,
                    'baseline_available' => true,
                    'evaluation_confidence' => 'high',
                    'behavioral_flags' => $flags,
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $docMetrics,
                ];
            } else {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'valid',
                    'shadow_filtered_delta' => 1.0,
                    'shadow_weight' => 1.0,
                    'reason' => null,
                    'scoring_reason' => 'session_anchor_no_doc_diff',
                    'session_id' => $sess['session_id'],
                    'session_window_minutes' => $gdocsWindow,
                    'baseline_available' => false,
                    'evaluation_confidence' => 'session_only',
                    'behavioral_flags' => $flags,
                    'evaluated_at' => $evaluatedAt,
                    'signals' => [
                        'words_added' => null,
                        'words_deleted' => null,
                        'page_count_before' => null,
                        'page_count_after' => null,
                        'estimated_pages_filled' => null,
                        'note' => 'Drive Activity API lacks content diff; cannot distinguish 1-char edit from substantive edit within a single session.',
                    ],
                ];
            }
            continue;
        }

        if ($src === 'github') {
            $m = $githubMetricsByExt[$extId];
            $flags = [];
            if (!$m['detail_available']) {
                $flags[] = 'missing_commit_detail';
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'pending',
                    'shadow_filtered_delta' => null,
                    'shadow_weight' => null,
                    'reason' => 'detail_unavailable',
                    'scoring_reason' => 'github_detail_unavailable',
                    'session_id' => null,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => false,
                    'evaluation_confidence' => 'low',
                    'behavioral_flags' => $flags,
                    'evaluated_at' => $evaluatedAt,
                    'signals' => ['lines_added' => null, 'lines_deleted' => null, 'substantive_files_count' => null],
                ];
                continue;
            }

            $signals = [
                'lines_added' => $m['additions'],
                'lines_deleted' => $m['deletions'],
                'substantive_additions' => $m['substantive_additions'],
                'substantive_deletions' => $m['substantive_deletions'],
                'whitespace_only_lines' => $m['whitespace_only_lines'],
                'changed_files' => $m['changed_files'],
                'substantive_files_count' => $m['substantive_files_count'],
                'added_files_count' => $m['added_files'],
                'modified_files_count' => $m['modified_files'],
                'deleted_files_count' => $m['deleted_files'],
                'generated_files_count' => $m['generated_files'],
                'binary_files_count' => $m['binary_files'],
                'is_small_fix_signal' => $m['is_small_fix_signal'],
                'is_security_signal' => $m['is_security_signal'],
            ];

            // A. Empty commit
            if ($m['changed_files'] === 0 || ($m['additions'] + $m['deletions']) === 0) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'rejected',
                    'shadow_filtered_delta' => 0.0,
                    'shadow_weight' => 0.0,
                    'reason' => 'empty_commit',
                    'scoring_reason' => 'empty_commit',
                    'session_id' => null,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => true,
                    'evaluation_confidence' => 'high',
                    'behavioral_flags' => [],
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $signals,
                ];
                continue;
            }

            // B. Lockfile / generated-only
            if ($m['substantive_files_count'] === 0 && $m['generated_files'] > 0 && $m['binary_files'] === 0) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'rejected',
                    'shadow_filtered_delta' => 0.0,
                    'shadow_weight' => 0.0,
                    'reason' => 'generated_or_lockfile_only',
                    'scoring_reason' => 'generated_or_lockfile_only',
                    'session_id' => null,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => true,
                    'evaluation_confidence' => 'high',
                    'behavioral_flags' => [],
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $signals,
                ];
                continue;
            }

            // C. Whitespace-only (hanya jika seluruh patch file substantif lengkap)
            if ($m['all_patches_complete'] && $m['binary_files'] === 0 && $m['substantive_additions'] === 0 && $m['substantive_deletions'] === 0 && $m['whitespace_only_lines'] > 0) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'rejected',
                    'shadow_filtered_delta' => 0.0,
                    'shadow_weight' => 0.0,
                    'reason' => 'whitespace_only',
                    'scoring_reason' => 'whitespace_only',
                    'session_id' => null,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => true,
                    'evaluation_confidence' => 'high',
                    'behavioral_flags' => [],
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $signals,
                ];
                continue;
            }

            // D. Binary-only atau missing patch tanpa baris teks terverifikasi
            if (!$m['all_patches_complete'] && $m['substantive_additions'] === 0 && $m['substantive_deletions'] === 0) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'pending',
                    'shadow_filtered_delta' => null,
                    'shadow_weight' => null,
                    'reason' => 'patch_unavailable',
                    'scoring_reason' => 'patch_unavailable',
                    'session_id' => null,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => false,
                    'evaluation_confidence' => 'low',
                    'behavioral_flags' => ['missing_commit_detail'],
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $signals,
                ];
                continue;
            }

            // E. Commit splitting consolidation
            $splitSessId = $githubSplitSessionIds[$extId] ?? null;
            if ($splitSessId !== null) {
                $flags[] = 'commit_splitting';
            }
            if (!empty($githubSplitConsolidated[$extId])) {
                $results[$extId] = [
                    'version' => FS_V2_VERSION,
                    'mode' => 'shadow',
                    'shadow_status' => 'consolidated',
                    'shadow_filtered_delta' => 0.0,
                    'shadow_weight' => 0.0,
                    'reason' => 'commit_session_consolidated',
                    'scoring_reason' => 'commit_session_consolidated',
                    'session_id' => $splitSessId,
                    'session_window_minutes' => $githubSplitWindow,
                    'baseline_available' => true,
                    'evaluation_confidence' => 'high',
                    'behavioral_flags' => $flags,
                    'evaluated_at' => $evaluatedAt,
                    'signals' => $signals,
                ];
                continue;
            }

            $weight = fs_v2_score_github($m);
            $results[$extId] = [
                'version' => FS_V2_VERSION,
                'mode' => 'shadow',
                'shadow_status' => 'valid',
                'shadow_filtered_delta' => 1.0,
                'shadow_weight' => $weight,
                'reason' => null,
                'scoring_reason' => $m['is_small_fix_signal'] ? 'github_small_meaningful_fix' : 'github_weighted_substantive_commit',
                'session_id' => $splitSessId,
                'session_window_minutes' => $githubSplitWindow,
                'baseline_available' => true,
                'evaluation_confidence' => $m['all_patches_complete'] ? 'high' : 'medium',
                'behavioral_flags' => $flags,
                'evaluated_at' => $evaluatedAt,
                'signals' => $signals,
            ];
        }
    }

    return $results;
}

/**
 * Bangun Shadow Report perbandingan V1 vs V2 (read-only) per Group, Task, User, Source, dan simulasi WEI.
 *
 * @param array<int, array<string, mixed>> $telemetryRows Baris telemetry (memiliki task_id, group_id, user_id, source, raw_delta, filtered_delta, metadata)
 * @param array<int, array<string, mixed>> $tasks Daftar task (id, title, weight)
 * @param array<int, array<string, mixed>> $members Daftar anggota (user_id, name)
 */
function fs_v2_build_shadow_report(array $telemetryRows, array $tasks, array $members): array
{
    $summary = [
        'v1_events' => 0,
        'v1_raw_delta' => 0.0,
        'v1_filtered_delta' => 0.0,
        'v2_valid' => 0,
        'v2_consolidated' => 0,
        'v2_rejected' => 0,
        'v2_pending' => 0,
        'v2_shadow_filtered_delta' => 0.0,
        'v2_shadow_weight' => 0.0,
    ];
    $byGroup = [];
    $byTask = [];
    $byUser = [];
    $bySource = [];

    $taskWeights = [];
    foreach ($tasks as $t) {
        $tid = strtolower((string) ($t['id'] ?? $t['task_id'] ?? ''));
        if ($tid !== '') {
            $taskWeights[$tid] = max(0, (int) ($t['weight'] ?? 1));
        }
    }

    $v2WeightedScoresByTaskUser = [];
    $v2WeightedTotalsByTask = [];
    $v1ScoresByTaskUser = [];
    $v1TotalsByTask = [];

    foreach ($telemetryRows as $row) {
        $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
        $v2 = is_array($meta['_fairshare_validation_v2'] ?? null) ? $meta['_fairshare_validation_v2'] : null;

        $gid = strtolower((string) ($row['group_id'] ?? 'unknown'));
        $tid = strtolower((string) ($row['task_id'] ?? 'unknown'));
        $uid = strtolower((string) ($row['user_id'] ?? 'unknown'));
        $src = strtolower((string) ($row['source'] ?? 'unknown'));

        $rawDelta = (float) ($row['raw_delta'] ?? 0.0);
        $v1Filt = (float) ($row['filtered_delta'] ?? 0.0);
        $v1Status = strtolower(trim((string) ($meta['validation_status'] ?? '')));
        $v1Valid = in_array($v1Status, ['valid', 'verified', 'terverifikasi'], true) && $v1Filt > 0;

        $v2Status = $v2 ? (string) ($v2['shadow_status'] ?? 'pending') : 'pending';
        $v2Filt = $v2 && $v2['shadow_filtered_delta'] !== null ? (float) $v2['shadow_filtered_delta'] : 0.0;
        $v2Weight = $v2 && $v2['shadow_weight'] !== null ? (float) $v2['shadow_weight'] : 0.0;

        $summary['v1_events']++;
        $summary['v1_raw_delta'] += $rawDelta;
        $summary['v1_filtered_delta'] += $v1Filt;
        if (isset($summary['v2_' . $v2Status])) {
            $summary['v2_' . $v2Status]++;
        }
        $summary['v2_shadow_filtered_delta'] += $v2Filt;
        $summary['v2_shadow_weight'] += $v2Weight;

        foreach ([['byGroup', $gid], ['byTask', $tid], ['byUser', $uid], ['bySource', $src]] as [$bucketName, $key]) {
            if (!isset($$bucketName[$key])) {
                $$bucketName[$key] = [
                    'v1_events' => 0, 'v1_raw_delta' => 0.0, 'v1_filtered_delta' => 0.0,
                    'v2_valid' => 0, 'v2_consolidated' => 0, 'v2_rejected' => 0, 'v2_pending' => 0,
                    'v2_shadow_filtered_delta' => 0.0, 'v2_shadow_weight' => 0.0,
                ];
            }
            $$bucketName[$key]['v1_events']++;
            $$bucketName[$key]['v1_raw_delta'] += $rawDelta;
            $$bucketName[$key]['v1_filtered_delta'] += $v1Filt;
            if (isset($$bucketName[$key]['v2_' . $v2Status])) {
                $$bucketName[$key]['v2_' . $v2Status]++;
            }
            $$bucketName[$key]['v2_shadow_filtered_delta'] += $v2Filt;
            $$bucketName[$key]['v2_shadow_weight'] += $v2Weight;
        }

        if ($v1Valid && $uid !== 'unknown' && $tid !== 'unknown') {
            $v1ScoresByTaskUser[$tid][$uid] = ($v1ScoresByTaskUser[$tid][$uid] ?? 0.0) + $v1Filt;
            $v1TotalsByTask[$tid] = ($v1TotalsByTask[$tid] ?? 0.0) + $v1Filt;
        }
        if ($v2Status === 'valid' && $v2Weight > 0 && $uid !== 'unknown' && $tid !== 'unknown') {
            $v2WeightedScoresByTaskUser[$tid][$uid] = ($v2WeightedScoresByTaskUser[$tid][$uid] ?? 0.0) + $v2Weight;
            $v2WeightedTotalsByTask[$tid] = ($v2WeightedTotalsByTask[$tid] ?? 0.0) + $v2Weight;
        }
    }

    // Simulasi WEI V1 vs WEI V2 (menggunakan formula WEI yang sama tanpa mengubah produksi)
    $weiComparison = [];
    foreach ($members as $m) {
        $uid = strtolower((string) ($m['user_id'] ?? ''));
        if ($uid === '') {
            continue;
        }
        $v1Num = 0.0;
        $v1Den = 0.0;
        foreach ($v1TotalsByTask as $tid => $tot) {
            $w = (float) ($taskWeights[$tid] ?? 1);
            if ($w > 0 && $tot > 0) {
                $v1Num += $w * (100.0 * (($v1ScoresByTaskUser[$tid][$uid] ?? 0.0) / $tot));
                $v1Den += $w;
            }
        }
        $v2Num = 0.0;
        $v2Den = 0.0;
        foreach ($v2WeightedTotalsByTask as $tid => $tot) {
            $w = (float) ($taskWeights[$tid] ?? 1);
            if ($w > 0 && $tot > 0) {
                $v2Num += $w * (100.0 * (($v2WeightedScoresByTaskUser[$tid][$uid] ?? 0.0) / $tot));
                $v2Den += $w;
            }
        }
        $weiV1 = $v1Den > 0 ? round($v1Num / $v1Den, 4) : null;
        $weiV2 = $v2Den > 0 ? round($v2Num / $v2Den, 4) : null;
        $weiComparison[$uid] = [
            'user_id' => $uid,
            'name' => (string) ($m['name'] ?? ''),
            'wei_v1_percent' => $weiV1,
            'wei_v2_simulated_percent' => $weiV2,
            'wei_diff_percent' => ($weiV1 !== null && $weiV2 !== null) ? round($weiV2 - $weiV1, 4) : null,
        ];
    }

    return [
        'summary' => $summary,
        'by_group' => $byGroup,
        'by_task' => $byTask,
        'by_user' => $byUser,
        'by_source' => $bySource,
        'wei_comparison' => $weiComparison,
    ];
}
