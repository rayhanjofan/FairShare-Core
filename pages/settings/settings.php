<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}
require_once FS_ROOT . '/includes/bootstrap.php';

$user = require_login();
$userId = (string) ($user['id'] ?? '');
$notice = '';
$noticeType = 'success';

/* ============================================================
   PROSES FORM PREFERENSI (POST)
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'preferences') {
        $_SESSION['preferences'] = [
            'weekly_digest' => isset($_POST['weekly_digest']),
            'wei_alert'     => isset($_POST['wei_alert']),
        ];
        write_data('preferences-' . $userId . '.json', $_SESSION['preferences']);
        $notice = 'Preferensi notifikasi berhasil disimpan.';
        $noticeType = 'success';
    }
}

$prefs = read_data(
    'preferences-' . $userId . '.json',
    ['weekly_digest' => true, 'wei_alert' => true]
);

$iconPalette = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/></svg>';
$iconBell = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>';
$iconSun = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>';
$iconMoon = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';

layout_start('Pengaturan', 'settings');

page_heading(
    'WORKSPACE / PENGATURAN',
    'Pengaturan',
    'Atur tampilan antarmuka dan preferensi notifikasi selama menggunakan FairShare.',
    '<a class="btn secondary" href="account.php">Kelola Akun →</a>'
);

if ($notice !== '') {
    echo '<div class="flash ' . e($noticeType) . '" role="status">' . e($notice) . '</div>';
}
?>

<nav class="monitoring-tabs settings-nav-tabs" aria-label="Kategori pengaturan">
  <a class="monitoring-tab active" href="#tampilan">Tampilan</a>
  <a class="monitoring-tab" href="#preferensi">Notifikasi</a>
</nav>

<div class="settings-layout">
  <div class="settings-main">
    <!-- 1. TAMPILAN -->
    <section class="panel settings-panel" id="tampilan" aria-labelledby="settingsAppearanceTitle">
      <div class="settings-panel-title">
        <span class="settings-icon"><?= $iconPalette ?></span>
        <div>
          <b id="settingsAppearanceTitle">Tampilan Antarmuka</b>
          <small>Pilih tema warna yang nyaman digunakan. Perubahan langsung diterapkan dan tersimpan di browser ini.</small>
        </div>
      </div>

      <div class="theme-choice-grid" role="group" aria-label="Pilihan tema antarmuka">
        <button type="button" class="theme-choice-btn" data-theme-choice="light" aria-pressed="false">
          <span class="theme-choice-icon"><?= $iconSun ?></span>
          <span class="theme-choice-text">
            <strong>Mode Terang</strong>
            <small>Latar terang bersih dengan kontras tinggi untuk penggunaan siang hari.</small>
          </span>
        </button>

        <button type="button" class="theme-choice-btn" data-theme-choice="dark" aria-pressed="false">
          <span class="theme-choice-icon"><?= $iconMoon ?></span>
          <span class="theme-choice-text">
            <strong>Mode Gelap</strong>
            <small>Nuansa charcoal gelap yang nyaman di mata pada kondisi minim cahaya.</small>
          </span>
        </button>
      </div>
    </section>

    <!-- 2. NOTIFIKASI -->
    <section class="panel settings-panel" id="preferensi" aria-labelledby="settingsNotifTitle">
      <div class="settings-panel-title">
        <span class="settings-icon"><?= $iconBell ?></span>
        <div>
          <b id="settingsNotifTitle">Preferensi Notifikasi</b>
          <small>Kelola pengingat aktivitas dan kontribusi di dalam workspace FairShare.</small>
        </div>
      </div>

      <form method="post" action="settings.php#preferensi">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="preferences">

        <label class="preference-row">
          <span>
            <b>Ringkasan mingguan</b>
            <small>Pengingat berkala untuk memeriksa perkembangan tugas dan progres kelompok.</small>
          </span>
          <input type="checkbox" name="weekly_digest" <?= !empty($prefs['weekly_digest']) ? 'checked' : '' ?>>
        </label>

        <label class="preference-row">
          <span>
            <b>Peringatan WEI</b>
            <small>Pemberitahuan ketika ada data kontribusi atau validasi aktivitas yang perlu ditinjau.</small>
          </span>
          <input type="checkbox" name="wei_alert" <?= !empty($prefs['wei_alert']) ? 'checked' : '' ?>>
        </label>

        <div class="settings-actions">
          <button class="btn primary" type="submit">Simpan Preferensi</button>
        </div>
      </form>
    </section>
  </div>

  <!-- PINTASAN TERKAIT -->
  <aside class="panel settings-aside settings-shortcuts" aria-label="Pintasan Pengelolaan">
    <div class="settings-aside-head">
      <strong>Pengaturan Lainnya</strong>
      <small>Akses cepat ke pengelolaan identitas dan layanan eksternal.</small>
    </div>
    <div class="aside-divider"></div>
    <div class="settings-shortcut-list">
      <a class="settings-shortcut-link" href="account.php">
        <strong>Kelola Akun →</strong>
        <small>Ubah nama, email akun, dan kata sandi.</small>
      </a>
      <a class="settings-shortcut-link" href="integrations.php">
        <strong>Koneksi &amp; Integrasi →</strong>
        <small>Hubungkan akun Google Docs dan GitHub.</small>
      </a>
    </div>
  </aside>
</div>

<?php layout_end(); ?>
