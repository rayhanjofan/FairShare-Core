<?php
declare(strict_types=1);

if (!defined('FS_ROOT')) {
    define('FS_ROOT', dirname(__DIR__, 2));
}
require_once FS_ROOT . '/includes/bootstrap.php';

$user = require_login();
$userId = (string) ($user['id'] ?? '');
$notice = '';

/* ============================================================
   PROSES FORM (POST)
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'profile');

    // --- Simpan profil (nama & email) ---
    if ($action === 'profile') {
        $name  = trim((string) ($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));

        if (!valid_uuid($userId)) {
            $notice = 'Sesi pengguna tidak valid. Silakan masuk kembali.';
        } elseif ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
            $notice = 'Nama (maks. 100 karakter) dan email yang valid (maks. 150 karakter) wajib diisi.';
        } else {
            try {
                $pdo = require_db();
                $dupStmt = $pdo->prepare('SELECT 1 FROM public.users WHERE LOWER(email) = LOWER(:email) AND id <> CAST(:id AS uuid) LIMIT 1');
                $dupStmt->execute([
                    'email' => $email,
                    'id'    => $userId,
                ]);

                if ($dupStmt->fetch()) {
                    $notice = 'Email sudah digunakan akun lain.';
                } else {
                    $updateStmt = $pdo->prepare('UPDATE public.users SET name = :name, email = :email, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:id AS uuid)');
                    $updateStmt->execute([
                        'name'  => $name,
                        'email' => $email,
                        'id'    => $userId,
                    ]);

                    if ($updateStmt->rowCount() < 1) {
                        $notice = 'Akun tidak ditemukan pada database.';
                    } else {
                        $_SESSION['user']['name']  = $name;
                        $_SESSION['user']['email'] = $email;
                        $user = current_user();
                        log_activity('Profil diperbarui', 'Nama atau email akun diperbarui', 'success');
                        $notice = 'Profil berhasil disimpan.';
                    }
                }
            } catch (PDOException $e) {
                error_log('FairShare settings profile update SQLSTATE ' . $e->getCode() . ': ' . $e->getMessage());
                $notice = (string) $e->getCode() === '23505'
                    ? 'Email sudah digunakan akun lain.'
                    : 'Gagal menyimpan profil ke database.';
            } catch (Throwable $e) {
                error_log('FairShare settings profile update: ' . $e->getMessage());
                $notice = 'Gagal menyimpan profil ke database.';
            }
        }
    }

    // --- Ganti kata sandi ---
    if ($action === 'password') {
        $old = (string) ($_POST['old_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');

        if (!valid_uuid($userId)) {
            $notice = 'Sesi pengguna tidak valid. Silakan masuk kembali.';
        } elseif ($old === '' || strlen($new) < 8) {
            $notice = 'Kata sandi saat ini wajib diisi dan kata sandi baru minimal 8 karakter.';
        } else {
            try {
                $pdo = require_db();
                $stmt = $pdo->prepare('SELECT password_hash FROM public.users WHERE id = CAST(:id AS uuid) LIMIT 1');
                $stmt->execute(['id' => $userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$row || !password_verify($old, (string) ($row['password_hash'] ?? ''))) {
                    $notice = 'Kata sandi lama tidak cocok.';
                } else {
                    $newHash = password_hash($new, PASSWORD_DEFAULT);
                    $updatePass = $pdo->prepare('UPDATE public.users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:id AS uuid)');
                    $updatePass->execute([
                        'hash' => $newHash,
                        'id'   => $userId,
                    ]);

                    session_regenerate_id(true);
                    log_activity('Kata sandi diperbarui', 'Kata sandi akun diperbarui melalui pengaturan', 'info');
                    $notice = 'Kata sandi berhasil diperbarui.';
                }
            } catch (Throwable $e) {
                error_log('FairShare settings password update: ' . $e->getMessage());
                $notice = 'Gagal memperbarui kata sandi. Periksa koneksi database.';
            }
        }
    }

    // --- Preferensi notifikasi ---
    if ($action === 'preferences') {
        $_SESSION['preferences'] = [
            'weekly_digest' => isset($_POST['weekly_digest']),
            'wei_alert'     => isset($_POST['wei_alert']),
        ];
        write_data('preferences-' . $user['id'] . '.json', $_SESSION['preferences']);
        $notice = 'Preferensi notifikasi disimpan.';
    }
}
 
$prefs = read_data(
    'preferences-' . $user['id'] . '.json',
    ['weekly_digest' => true, 'wei_alert' => true]
);
 
/* ============================================================
   TAMPILAN
   ============================================================ */
layout_start('Pengaturan', 'settings');
 
page_heading(
    'WORKSPACE / PREFERENCES',
    'Pengaturan',
    'Kelola profil, keamanan akun, dan preferensi workspace.'
);
 
if ($notice) {
    $noticeType = (str_contains($notice, 'berhasil') || str_contains($notice, 'disimpan')) ? 'success' : 'error';
    echo '<div class="flash ' . $noticeType . '">' . e($notice) . '</div>';
}
 
echo '
<div class="settings-layout">
  <div class="settings-main">
 
    <!-- Profil & akun -->
    <section class="panel settings-panel" id="akun">
      <div class="settings-panel-title">
        <span class="settings-icon">♙</span>
        <div><b>Profil & akun</b><small>Informasi dasar akun FairShare</small></div>
      </div>
      <form method="post">
        <input type="hidden" name="csrf" value="' . e(csrf_token()) . '">
        <input type="hidden" name="action" value="profile">
        <div class="settings-field">
          <label>Nama lengkap</label>
          <input name="name" required value="' . e($user['name']) . '">
        </div>
        <div class="settings-field">
          <label>Email</label>
          <input type="email" name="email" required value="' . e($user['email']) . '">
        </div>
        <div class="settings-actions">
          <button class="btn primary">Simpan profil</button>
        </div>
      </form>
    </section>
 
    <!-- Keamanan -->
    <section class="panel settings-panel">
      <div class="settings-panel-title">
        <span class="settings-icon">♧</span>
        <div><b>Keamanan</b><small>Perbarui kata sandi akun</small></div>
      </div>
      <form method="post">
        <input type="hidden" name="csrf" value="' . e(csrf_token()) . '">
        <input type="hidden" name="action" value="password">
        <div class="settings-field">
          <label>Kata sandi saat ini</label>
          <input type="password" name="old_password" required>
        </div>
        <div class="settings-field">
          <label>Kata sandi baru</label>
          <input type="password" name="new_password" minlength="8" required>
        </div>
        <div class="settings-actions">
          <button class="btn secondary">Perbarui kata sandi</button>
        </div>
      </form>
    </section>
 
    <!-- Preferensi notifikasi -->
    <section class="panel settings-panel" id="preferensi">
      <div class="settings-panel-title">
        <span class="settings-icon">♧</span>
        <div><b>Preferensi notifikasi</b><small>Atur pemberitahuan di workspace</small></div>
      </div>
      <form method="post">
        <input type="hidden" name="csrf" value="' . e(csrf_token()) . '">
        <input type="hidden" name="action" value="preferences">
        <label class="preference-row">
          <span><b>Ringkasan mingguan</b><small>Pengingat untuk mengecek progres tim</small></span>
          <input type="checkbox" name="weekly_digest" ' . (!empty($prefs['weekly_digest']) ? 'checked' : '') . '>
        </label>
        <label class="preference-row">
          <span><b>Peringatan WEI</b><small>Pengingat saat data kontribusi perlu diperiksa</small></span>
          <input type="checkbox" name="wei_alert" ' . (!empty($prefs['wei_alert']) ? 'checked' : '') . '>
        </label>
        <div class="settings-actions">
          <button class="btn primary">Simpan preferensi</button>
        </div>
      </form>
    </section>
 
  </div>
 
  <!-- Kartu profil di sisi kanan -->
  <aside class="panel settings-aside">
    <div class="profile-large">' . e(mb_strtoupper(mb_substr($user['name'], 0, 1))) . '</div>
    <h3>' . e($user['name']) . '</h3>
    <p>' . e($user['email']) . '</p>
    <span class="status-badge good">● Akun aktif</span>
    <div class="aside-divider"></div>
    <div class="aside-info">
      <span>Peran</span>
      <b>' . e(ucfirst((string) ($user['role'] ?? 'mahasiswa'))) . '</b>
    </div>
    <div class="aside-info">
      <span>Workspace</span>
      <b>FairShare</b>
    </div>
  </aside>
</div>';
 
layout_end();
 