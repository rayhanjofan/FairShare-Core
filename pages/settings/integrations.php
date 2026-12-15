<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}
require_once FS_ROOT . '/includes/bootstrap.php';
require_once FS_ROOT . '/integrations/google/google_service.php';
require_once FS_ROOT . '/integrations/github/github_service.php';
$user = require_login();
$pdo = require_db();

$githubError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = (string) ($_POST['action'] ?? '');

    if ($postAction === 'save_github') {
        $ghUser = trim((string) ($_POST['github_username'] ?? ''));
        // Clean leading '@' if entered
        $ghUser = ltrim($ghUser, '@');

        if ($ghUser === '') {
            $githubError = 'Username GitHub tidak boleh kosong.';
        } elseif (mb_strlen($ghUser) > 100) {
            $githubError = 'Username GitHub maksimal 100 karakter.';
        } elseif (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38}$/', $ghUser)) {
            $githubError = 'Format username GitHub tidak valid (hanya huruf, angka, dan tanda hubung).';
        } else {
            $checkGh = $pdo->prepare("SELECT id FROM public.users WHERE LOWER(github_username) = LOWER(:gh) AND id != CAST(:uid AS uuid) LIMIT 1");
            $checkGh->execute(['gh' => $ghUser, 'uid' => (string) $user['id']]);
            if ($checkGh->fetch()) {
                $githubError = 'Username GitHub tersebut sudah digunakan oleh akun lain.';
            } else {
                $updateGh = $pdo->prepare("UPDATE public.users SET github_username = :gh, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:uid AS uuid)");
                $updateGh->execute(['gh' => $ghUser, 'uid' => (string) $user['id']]);
                $_SESSION['user']['github_username'] = $ghUser;
                $user['github_username'] = $ghUser;
                log_activity('Integrasi GitHub diperbarui', "Username GitHub disimpan: @$ghUser", 'success');
                flash("Username GitHub <b>@" . e($ghUser) . "</b> berhasil disimpan.");
                redirect('integrations.php');
            }
        }
    } elseif ($postAction === 'disconnect_github') {
        if (!fs_github_app_schema_available($pdo)) {
            flash('GitHub App belum diaktifkan. Aktivasi memerlukan migration 005; username GitHub profil tetap dapat dikelola.', 'error');
            redirect('integrations.php');
        }
        try {
            fs_github_disconnect($pdo, (string) $user['id']);
            $_SESSION['user']['github_username'] = null;
            $user['github_username'] = null;
            log_activity('Akun GitHub diputus', 'Mapping identitas dinonaktifkan; telemetri historis dipertahankan.', 'info');
            flash('Akun GitHub berhasil diputus. Telemetri historis tidak dihapus.');
        } catch (Throwable $e) {
            error_log('FairShare GitHub disconnect failed: ' . get_class($e) . ' [' . $e->getCode() . ']');
            flash('Akun GitHub tidak dapat diputus saat ini.', 'error');
        }
        redirect('integrations.php');
    }
}

// Fetch current GitHub username
$checkUser = $pdo->prepare("SELECT github_username FROM public.users WHERE id = CAST(:uid AS uuid) LIMIT 1");
$checkUser->execute(['uid' => (string) $user['id']]);
$githubUsername = (string) ($checkUser->fetchColumn() ?: '');
$githubAccountSchemaAvailable = fs_github_app_schema_available($pdo);
$githubAccount = fs_github_account_if_available($githubAccountSchemaAvailable, static function () use ($pdo, $user): ?array {
    $statement = $pdo->prepare("SELECT github_user_id::text AS github_user_id, github_login, linked_at::text AS linked_at FROM public.github_user_accounts WHERE user_id = CAST(:uid AS UUID) AND disconnected_at IS NULL LIMIT 1");
    $statement->execute(['uid' => (string) $user['id']]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
});

$integration = fs_google_integration((string) $user['id']);
$configured = fs_google_configured();

$hasActivityScope = false;
$hasMetadataScope = false;
$tokenStatus = 'active';
$needsReauth = false;
$statusPillClass = 'muted';
$statusLabel = 'Belum terhubung';

if ($integration) {
    $hasActivityScope = fs_google_has_activity_scope($integration['scopes'] ?? '');
    $hasMetadataScope = fs_google_has_metadata_scope($integration['scopes'] ?? '');
    $hasRefreshToken = !empty($integration['refresh_token_encrypted']);
    $tokenStatus = strtolower(trim((string) ($integration['token_status'] ?? 'active')));
    $needsReauth = !$hasRefreshToken || $tokenStatus === 'reauth_required';

    if ($needsReauth) {
        $statusPillClass = 'danger';
        $statusLabel = 'Perlu Hubungkan Ulang';
    } elseif ($hasActivityScope) {
        $statusPillClass = 'success';
        $statusLabel = 'Terhubung (Audit Aktif)';
    } else {
        $statusPillClass = 'warning';
        $statusLabel = 'Terhubung (Izin audit belum diberikan)';
    }
}

$githubStatus = fs_github_account_status($githubAccountSchemaAvailable, $githubAccount, $githubUsername);
$githubStatusPillClass = $githubStatus['class'];
$githubStatusLabel = $githubStatus['label'];
$githubAppConfigured = fs_github_app_configured();
$githubWebhookConfigured = fs_github_webhook_configured();
$githubActiveInstallations = 0;
$githubOnboarding = [
    'oauth_verified' => false,
    'has_active_installation' => false,
    'has_all_repositories' => false,
    'repository_selection' => null,
    'installations' => [],
    'is_complete' => false,
];
if ($githubAccountSchemaAvailable) {
    try {
        $instCountStmt = $pdo->query("SELECT COUNT(*) FROM public.github_app_installations WHERE status = 'active'");
        if ($instCountStmt) {
            $githubActiveInstallations = (int) $instCountStmt->fetchColumn();
        }
        $githubOnboarding = fs_github_onboarding_summary($pdo, (string) $user['id']);
        if (true) { // onboarding summary loaded
        }
    } catch (Throwable $e) {
        $githubActiveInstallations = 0;
$githubOnboarding = [
    'oauth_verified' => false,
    'has_active_installation' => false,
    'has_all_repositories' => false,
    'repository_selection' => null,
    'installations' => [],
    'is_complete' => false,
];
    }
}

layout_start('Koneksi', 'integrations');
page_heading(
    'AKUN / KONEKSI',
    'Koneksi & Integrasi',
    'Hubungkan akun eksternal agar FairShare dapat memverifikasi identitas dan mencatat kontribusi kolaboratif secara akurat.',
    '<a class="btn secondary" href="dashboard.php">← Kembali ke Dashboard</a>'
);

if ($githubError) {
    echo '<div class="integ-callout is-danger integ-top-alert" role="alert">' . e($githubError) . '</div>';
}
?>

<div class="integ-grid">
  <!-- KARTU 1: GOOGLE DRIVE & DOCS -->
  <section class="panel integ-card" aria-labelledby="integGoogleTitle">
    <div class="integ-card-head">
      <div class="integ-service-id">
        <div class="integ-logo is-google" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
        </div>
        <div class="integ-service-text">
          <h2 id="integGoogleTitle">Google Drive &amp; Docs</h2>
          <p>Verifikasi dokumen tugas dan pencatatan riwayat edit melalui Google Drive Activity API.</p>
        </div>
      </div>
      <span class="status-pill <?= $statusPillClass ?>"><?= e($statusLabel) ?></span>
    </div>

    <?php if (!$configured): ?>
      <div class="integ-callout is-danger">
        <strong>Konfigurasi Google belum tersedia.</strong>
        <span>Layanan Google OAuth belum aktif pada server ini. Hubungi administrator sistem untuk mengaktifkan koneksi Google.</span>
      </div>
    <?php endif; ?>

    <?php if ($integration): ?>
      <div class="integ-meta-grid">
        <div class="integ-meta-item">
          <span class="integ-meta-label">AKUN TERHUBUNG</span>
          <strong class="integ-meta-val is-wrap"><?= e($integration['provider_email']) ?></strong>
          <small>Identitas Google terverifikasi</small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">IZIN AKTIVITAS</span>
          <strong class="integ-meta-val <?= $hasActivityScope ? 'is-ok' : 'is-warn' ?>">
            <?= $hasActivityScope ? 'Aktif (Audit)' : 'Belum Diizinkan' ?>
          </strong>
          <small><code>drive.activity.readonly</code></small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">IZIN METADATA</span>
          <strong class="integ-meta-val <?= $hasMetadataScope ? 'is-ok' : 'is-warn' ?>">
            <?= $hasMetadataScope ? 'Aktif (Metadata)' : 'Belum Diizinkan' ?>
          </strong>
          <small><code>drive.metadata.readonly</code></small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">DIPERBARUI</span>
          <strong class="integ-meta-val"><?= e(format_date((string) $integration['updated_at'])) ?></strong>
          <small>Kredensial terenkripsi AES-256-GCM</small>
        </div>
      </div>

      <?php if ($needsReauth): ?>
        <div class="integ-callout is-danger">
          <strong>Otorisasi Google perlu diperbarui.</strong>
          <span>Token akses telah kedaluwarsa atau dicabut. Hubungkan ulang akun Google agar sinkronisasi aktivitas Google Docs dapat berjalan kembali.</span>
        </div>
      <?php elseif (!$hasActivityScope): ?>
        <div class="integ-callout is-warning">
          <strong>Izin Google Drive Activity belum lengkap.</strong>
          <span>Akun terhubung, namun izin baca riwayat aktivitas belum diberikan sehingga edit dokumen belum dapat diaudit.</span>
        </div>
      <?php endif; ?>

      <div class="integ-actions">
        <a class="btn <?= ($needsReauth || !$hasActivityScope) ? 'primary' : 'secondary' ?>" href="integrations/google/connect.php">
          <?= $needsReauth ? 'Hubungkan Ulang' : ($hasActivityScope ? 'Hubungkan Ulang' : 'Perbarui Izin') ?> ↗
        </a>
        <form method="post" action="integrations/google/disconnect.php" onsubmit="return confirm('Putuskan koneksi akun Google dari FairShare? Token akses akan dicabut dan dihapus.')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button class="btn danger" type="submit">Putuskan Koneksi</button>
        </form>
      </div>
    <?php else: ?>
      <p class="integ-body-note">
        Hubungkan akun Google yang digunakan untuk mengerjakan dokumen Google Docs tugas kelompok agar setiap kontribusi tervalidasi tepat sasaran.
      </p>
      <div class="integ-actions">
        <a class="btn primary <?= $configured ? '' : 'disabled' ?>" href="<?= $configured ? 'integrations/google/connect.php' : '#' ?>" <?= $configured ? '' : 'aria-disabled="true" onclick="return false"' ?>>
          Hubungkan ↗
        </a>
      </div>
    <?php endif; ?>

    <div class="integ-callout is-info integ-privacy-note">
      <strong>Privasi &amp; Izin Minimal:</strong>
      <span>FairShare tidak membaca isi dokumen pribadi maupun merekam ketikan per huruf. Sistem hanya mengambil event aktivitas resmi pada dokumen yang ditautkan ke tugas kelompok.</span>
    </div>
  </section>

  <!-- KARTU 2: GITHUB -->
  <section class="panel integ-card" aria-labelledby="integGithubTitle">
    <div class="integ-card-head">
      <div class="integ-service-id">
        <div class="integ-logo is-github" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.403 5.403 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/></svg>
        </div>
        <div class="integ-service-text">
          <h2 id="integGithubTitle">GitHub</h2>
          <p>Verifikasi kepemilikan akun dan pencocokan riwayat commit pada tugas repositori GitHub.</p>
        </div>
      </div>
      <span class="status-pill <?= $githubStatusPillClass ?>"><?= e($githubStatusLabel) ?></span>
    </div>

    <?php if (!$githubAccountSchemaAvailable): ?>
      <div class="integ-callout is-warning">
        <strong>Integrasi GitHub App belum aktif.</strong>
        <span>Verifikasi akun GitHub belum tersedia pada konfigurasi server saat ini. Username profil tetap dapat disimpan.</span>
      </div>
    <?php endif; ?>

    <?php if ($githubUsername !== ''): ?>
      <div class="integ-meta-grid">
        <div class="integ-meta-item">
          <span class="integ-meta-label">USERNAME PROFIL</span>
          <strong class="integ-meta-val is-accent">@<?= e($githubUsername) ?></strong>
          <small>Atribut profil; belum memverifikasi kepemilikan</small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">VERIFIKASI AKUN</span>
          <strong class="integ-meta-val <?= $githubAccount ? 'is-ok' : 'is-warn' ?>">
            <?= $githubAccount ? 'Terverifikasi' : ($githubAccountSchemaAvailable ? 'Belum Terverifikasi' : 'Belum Aktif') ?>
          </strong>
          <small><?= $githubAccount ? 'GitHub ID: ' . e($githubAccount['github_user_id']) : 'Memerlukan otorisasi GitHub App' ?></small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">GITHUB APP</span>
          <strong class="integ-meta-val <?= $githubActiveInstallations > 0 ? 'is-ok' : 'is-warn' ?>">
            <?= $githubActiveInstallations > 0 ? $githubActiveInstallations . ' Instalasi Aktif' : 'Belum Terpasang' ?>
          </strong>
          <small><?= $githubAppConfigured ? 'Aplikasi siap digunakan' : 'Konfigurasi server belum lengkap' ?></small>
        </div>
        <div class="integ-meta-item">
          <span class="integ-meta-label">SINKRONISASI WEBHOOK</span>
          <strong class="integ-meta-val <?= ($githubWebhookConfigured && $githubAppConfigured) ? 'is-ok' : 'is-warn' ?>">
            <?= ($githubWebhookConfigured && $githubAppConfigured) ? 'Siap' : 'Belum Lengkap' ?>
          </strong>
          <small><?= $githubWebhookConfigured ? 'Webhook aktif menerima event' : 'Menunggu konfigurasi webhook' ?></small>
        </div>
      </div>

      <?php if (!$githubAccount && $githubAccountSchemaAvailable): ?>
        <div class="integ-callout is-warning">
          <strong>Verifikasi identitas diperlukan.</strong>
          <span>Username <b>@<?= e($githubUsername) ?></b> baru tersimpan sebagai profil. Hubungkan akun GitHub untuk memverifikasi kepemilikan.</span>
        </div>
      <?php elseif ($githubAccount): ?>
        <?php if ($githubOnboarding['is_complete']): ?>
          <div class="integ-callout is-success">
            <strong>Koneksi GitHub aktif (@<?= e($githubAccount['github_login']) ?>).</strong>
            <span>GitHub App terpasang dengan akses penuh ke repositori sehingga commit tugas siap disinkronkan.</span>
          </div>
        <?php elseif ($githubOnboarding['has_active_installation']): ?>
          <div class="integ-callout is-warning">
            <strong>Akses repositori masih terbatas.</strong>
            <span>Akun <b>@<?= e($githubAccount['github_login']) ?></b> terverifikasi, namun akses instalasi belum mencakup semua repositori tugas.</span>
          </div>
        <?php else: ?>
          <div class="integ-callout is-warning">
            <strong>Pasang GitHub App untuk sinkronisasi repositori.</strong>
            <span>Akun <b>@<?= e($githubAccount['github_login']) ?></b> sudah terverifikasi. Pasang GitHub App agar commit pada repositori tugas dapat tercatat.</span>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <div class="integ-actions">
        <?php if (!$githubAccount && $githubAccountSchemaAvailable): ?>
          <form method="post" action="integrations/github/connect.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <button class="btn primary" type="submit">Hubungkan ↗</button>
          </form>
        <?php elseif ($githubAccount): ?>
          <form method="post" action="integrations/github/install.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <?php if ($githubOnboarding['is_complete']): ?>
              <button class="btn secondary" type="submit">Kelola Koneksi ↗</button>
            <?php elseif ($githubOnboarding['has_active_installation']): ?>
              <button class="btn primary" type="submit">Perbarui Akses Repositori ↗</button>
            <?php else: ?>
              <button class="btn primary" type="submit">Pasang GitHub App ↗</button>
            <?php endif; ?>
          </form>
        <?php endif; ?>

        <button class="btn secondary" type="button" onclick="var el = document.getElementById('editGhForm'); el.hidden = !el.hidden;">Ubah Username</button>

        <?php if ($githubAccountSchemaAvailable): ?>
          <form method="post" onsubmit="return confirm('Putuskan koneksi akun GitHub dari profil FairShare?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="disconnect_github">
            <button class="btn danger" type="submit">Putuskan Koneksi</button>
          </form>
        <?php endif; ?>
      </div>

      <form method="post" id="editGhForm" class="integ-inline-form" hidden>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_github">
        <div class="integ-form-field">
          <label for="editGithubUsername">Ganti Username GitHub</label>
          <input id="editGithubUsername" name="github_username" value="<?= e($githubUsername) ?>" required maxlength="100" placeholder="Contoh: octocat">
        </div>
        <button class="btn primary small" type="submit">Simpan Perubahan</button>
      </form>
    <?php else: ?>
      <p class="integ-body-note">
        Simpan username profil atau hubungkan akun GitHub resmi melalui GitHub App agar setiap commit pada tugas kelompok terhubung ke profilmu.
      </p>

      <form method="post" class="integ-inline-form">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_github">
        <div class="integ-form-field">
          <label for="newGithubUsername">Username GitHub <span class="text-danger">*</span></label>
          <input id="newGithubUsername" name="github_username" placeholder="Contoh: octocat" required maxlength="100">
          <small>Masukkan username tanpa tanda @ sebagai atribut profil.</small>
        </div>
        <div class="integ-actions">
          <button class="btn secondary" type="submit">Simpan Username</button>
        </div>
      </form>

      <?php if ($githubAccountSchemaAvailable): ?>
        <div class="integ-actions" style="margin-top:12px;">
          <form method="post" action="integrations/github/connect.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <button class="btn primary" type="submit">Hubungkan ↗</button>
          </form>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <div class="integ-callout is-info integ-privacy-note">
      <strong>Atribusi Identitas Terverifikasi:</strong>
      <span>Username yang diketik tidak dijadikan bukti kepemilikan akun. Atribusi kontribusi menggunakan GitHub User ID numerik yang diverifikasi oleh GitHub App.</span>
    </div>
  </section>
</div>

<!-- PANDUAN RINGKAS & BANTUAN -->
<section class="panel integ-help-panel" aria-labelledby="integHelpTitle">
  <div class="panel-heading">
    <div>
      <div class="panel-title" id="integHelpTitle">Panduan Koneksi &amp; Pemecahan Masalah</div>
      <div class="panel-sub">Informasi ringkas mengenai izin akses dan langkah penanganan apabila koneksi gagal.</div>
    </div>
  </div>

  <div class="integ-help-grid">
    <details class="integ-help-item">
      <summary>Kendala akses Google (Error 403: access_denied)</summary>
      <div class="integ-help-body">
        <ul>
          <li>Pastikan email Google yang digunakan telah terdaftar sebagai akun uji apabila aplikasi OAuth masih berstatus pengujian.</li>
          <li>Jika email institusi kampus dibatasi oleh administrator Google Workspace, gunakan akun Gmail pribadi yang telah diizinkan.</li>
          <li>Pastikan seluruh izin baca dokumen dan aktivitas dicentang saat layar persetujuan Google muncul.</li>
          <li>Pada aplikasi pengujian, token akses berlaku selama 7 hari; gunakan tombol <b>Hubungkan Ulang</b> jika diminta otorisasi ulang.</li>
        </ul>
      </div>
    </details>

    <details class="integ-help-item">
      <summary>Alur kerja sinkronisasi tugas Google Docs &amp; GitHub</summary>
      <div class="integ-help-body">
        <ol>
          <li>Setiap anggota kelompok menghubungkan akun Google dan/atau GitHub pada halaman ini.</li>
          <li>Project Manager atau Dosen menautkan dokumen Google Docs atau repositori GitHub ke tugas WBS terkait.</li>
          <li>Aktivitas yang tercatat akan disinkronkan dan divalidasi secara otomatis tanpa menduplikasi skor antar anggota.</li>
        </ol>
      </div>
    </details>
  </div>
</section>
<?php
layout_end();
