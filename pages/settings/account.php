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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'profile');

    // --- Simpan profil (nama & email) ---
    if ($action === 'profile') {
        $name  = trim((string) ($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));

        if (!valid_uuid($userId)) {
            $notice = 'Sesi pengguna tidak valid. Silakan masuk kembali.';
            $noticeType = 'error';
        } elseif ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
            $notice = 'Nama (maks. 100 karakter) dan email yang valid (maks. 150 karakter) wajib diisi.';
            $noticeType = 'error';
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
                    $noticeType = 'error';
                } else {
                    $updateStmt = $pdo->prepare('UPDATE public.users SET name = :name, email = :email, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:id AS uuid)');
                    $updateStmt->execute([
                        'name'  => $name,
                        'email' => $email,
                        'id'    => $userId,
                    ]);

                    if ($updateStmt->rowCount() < 1) {
                        $notice = 'Akun tidak ditemukan pada database.';
                        $noticeType = 'error';
                    } else {
                        $_SESSION['user']['name']  = $name;
                        $_SESSION['user']['email'] = $email;
                        $user = current_user();
                        log_activity('Profil diperbarui', 'Nama atau email akun diperbarui', 'success');
                        $notice = 'Profil berhasil disimpan.';
                        $noticeType = 'success';
                    }
                }
            } catch (PDOException $e) {
                error_log('FairShare account profile update SQLSTATE ' . $e->getCode() . ': ' . $e->getMessage());
                $notice = (string) $e->getCode() === '23505'
                    ? 'Email sudah digunakan akun lain.'
                    : 'Gagal menyimpan profil ke database.';
                $noticeType = 'error';
            } catch (Throwable $e) {
                error_log('FairShare account profile update: ' . $e->getMessage());
                $notice = 'Gagal menyimpan profil ke database.';
                $noticeType = 'error';
            }
        }
    }

    // --- Ganti kata sandi ---
    if ($action === 'password') {
        $old = (string) ($_POST['old_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');

        if (!valid_uuid($userId)) {
            $notice = 'Sesi pengguna tidak valid. Silakan masuk kembali.';
            $noticeType = 'error';
        } elseif ($old === '' || strlen($new) < 8) {
            $notice = 'Kata sandi saat ini wajib diisi dan kata sandi baru minimal 8 karakter.';
            $noticeType = 'error';
        } else {
            try {
                $pdo = require_db();
                $stmt = $pdo->prepare('SELECT password_hash FROM public.users WHERE id = CAST(:id AS uuid) LIMIT 1');
                $stmt->execute(['id' => $userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$row || !password_verify($old, (string) ($row['password_hash'] ?? ''))) {
                    $notice = 'Kata sandi lama tidak cocok.';
                    $noticeType = 'error';
                } else {
                    $newHash = password_hash($new, PASSWORD_DEFAULT);
                    $updatePass = $pdo->prepare('UPDATE public.users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = CAST(:id AS uuid)');
                    $updatePass->execute([
                        'hash' => $newHash,
                        'id'   => $userId,
                    ]);

                    session_regenerate_id(true);
                    log_activity('Kata sandi diperbarui', 'Kata sandi akun diperbarui melalui Kelola Akun', 'info');
                    $notice = 'Kata sandi berhasil diperbarui.';
                    $noticeType = 'success';
                }
            } catch (Throwable $e) {
                error_log('FairShare account password update: ' . $e->getMessage());
                $notice = 'Gagal memperbarui kata sandi. Periksa koneksi database.';
                $noticeType = 'error';
            }
        }
    }
}

// Muat detail identitas akun milik pengguna yang sedang login (read-only)
$accountMeta = [
    'nim_nip' => (string) ($user['nim_nip'] ?? ''),
    'role' => (string) ($user['role'] ?? 'mahasiswa'),
    'created_at' => null,
    'updated_at' => null,
];
if (valid_uuid($userId)) {
    try {
        $pdo = require_db();
        $metaStmt = $pdo->prepare('SELECT nim_nip, role, created_at::text AS created_at, updated_at::text AS updated_at FROM public.users WHERE id = CAST(:id AS uuid) LIMIT 1');
        $metaStmt->execute(['id' => $userId]);
        $dbMeta = $metaStmt->fetch(PDO::FETCH_ASSOC);
        if ($dbMeta) {
            $accountMeta = [
                'nim_nip' => (string) ($dbMeta['nim_nip'] ?? ''),
                'role' => (string) ($dbMeta['role'] ?? 'mahasiswa'),
                'created_at' => !empty($dbMeta['created_at']) ? (string) $dbMeta['created_at'] : null,
                'updated_at' => !empty($dbMeta['updated_at']) ? (string) $dbMeta['updated_at'] : null,
            ];
        }
    } catch (Throwable $e) {
        // Gunakan fallback dari session jika query metadata gagal
    }
}

$roleLabel = match (strtolower($accountMeta['role'])) {
    'dosen' => 'Dosen Pengampu',
    'admin' => 'Administrator',
    default => 'Mahasiswa',
};

$iconUser = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
$iconId = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="14" x="3" y="5" rx="2"/><path d="M7 15h4"/><path d="M15 15h2"/><path d="M7 11h10"/></svg>';
$iconLock = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';

layout_start('Kelola Akun', 'account');

page_heading(
    'AKUN / KELOLA AKUN',
    'Kelola Akun',
    'Kelola identitas pribadi, informasi akun, dan keamanan kata sandi akun FairShare milikmu.',
    '<a class="btn secondary" href="settings.php">Pengaturan Aplikasi →</a>'
);

if ($notice !== '') {
    echo '<div class="flash ' . e($noticeType) . '" role="status">' . e($notice) . '</div>';
}
?>

<div class="settings-layout">
  <div class="settings-main">
    <!-- 1. INFORMASI PRIBADI -->
    <section class="panel settings-panel" id="profil" aria-labelledby="accountProfileTitle">
      <div class="settings-panel-title">
        <span class="settings-icon"><?= $iconUser ?></span>
        <div>
          <b id="accountProfileTitle">Informasi Pribadi</b>
          <small>Perbarui nama lengkap dan alamat email yang terhubung ke akunmu.</small>
        </div>
      </div>
      <form method="post" action="account.php">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="profile">
        <div class="settings-field">
          <label for="accountName">Nama lengkap</label>
          <input id="accountName" name="name" required maxlength="100" value="<?= e((string) $user['name']) ?>">
        </div>
        <div class="settings-field">
          <label for="accountEmail">Email akun</label>
          <input id="accountEmail" type="email" name="email" required maxlength="150" value="<?= e((string) $user['email']) ?>">
        </div>
        <div class="settings-actions">
          <button class="btn primary" type="submit">Simpan Perubahan</button>
        </div>
      </form>
    </section>

    <!-- 2. INFORMASI AKUN -->
    <section class="panel settings-panel" id="info-akun" aria-labelledby="accountInfoTitle">
      <div class="settings-panel-title">
        <span class="settings-icon"><?= $iconId ?></span>
        <div>
          <b id="accountInfoTitle">Informasi Akun</b>
          <small>Detail identitas akademik dan peran akses yang berlaku pada akunmu.</small>
        </div>
      </div>
      <div class="account-info-grid">
        <div class="account-info-item">
          <span>Email Terdaftar</span>
          <strong><?= e((string) $user['email']) ?></strong>
        </div>
        <div class="account-info-item">
          <span>Peran Pengguna</span>
          <strong><?= e($roleLabel) ?></strong>
        </div>
        <div class="account-info-item">
          <span>NIM / NIP</span>
          <strong><?= e($accountMeta['nim_nip'] !== '' ? $accountMeta['nim_nip'] : 'Belum diisi') ?></strong>
        </div>
        <div class="account-info-item">
          <span>Terakhir Diperbarui</span>
          <strong><?= $accountMeta['updated_at'] ? e(fs_format_utc_to_jakarta($accountMeta['updated_at'], 'd M Y H:i')) . ' WIB' : '—' ?></strong>
        </div>
      </div>
    </section>

    <!-- 3. KEAMANAN AKUN -->
    <section class="panel settings-panel" id="keamanan" aria-labelledby="accountSecurityTitle">
      <div class="settings-panel-title">
        <span class="settings-icon"><?= $iconLock ?></span>
        <div>
          <b id="accountSecurityTitle">Keamanan Akun</b>
          <small>Perbarui kata sandi secara berkala untuk menjaga keamanan akses akunmu.</small>
        </div>
      </div>
      <form method="post" action="account.php">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="password">
        <div class="settings-field">
          <label for="oldPassword">Kata sandi saat ini</label>
          <input id="oldPassword" type="password" name="old_password" required autocomplete="current-password">
        </div>
        <div class="settings-field">
          <label for="newPassword">Kata sandi baru</label>
          <input id="newPassword" type="password" name="new_password" minlength="8" required autocomplete="new-password" placeholder="Minimal 8 karakter">
        </div>
        <div class="settings-actions">
          <button class="btn secondary" type="submit">Perbarui Kata Sandi</button>
        </div>
      </form>
    </section>
  </div>

  <!-- RINGKASAN PROFIL -->
  <aside class="panel settings-aside" aria-label="Ringkasan Profil">
    <div class="profile-large"><?= e(mb_strtoupper(mb_substr((string) $user['name'], 0, 1))) ?></div>
    <h3><?= e((string) $user['name']) ?></h3>
    <p><?= e((string) $user['email']) ?></p>
    <span class="status-badge good">● Akun aktif</span>
    <div class="aside-divider"></div>
    <div class="aside-info">
      <span>Peran</span>
      <b><?= e($roleLabel) ?></b>
    </div>
    <?php if ($accountMeta['nim_nip'] !== ''): ?>
      <div class="aside-info">
        <span>NIM / NIP</span>
        <b><?= e($accountMeta['nim_nip']) ?></b>
      </div>
    <?php endif; ?>
    <div class="aside-info">
      <span>Koneksi Eksternal</span>
      <a class="text-link" href="integrations.php">Kelola Koneksi →</a>
    </div>
  </aside>
</div>

<?php layout_end(); ?>
