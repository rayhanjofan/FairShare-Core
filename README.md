# FairShare

FairShare adalah aplikasi PHP native untuk pemantauan kontribusi dan transparansi kerja kolaboratif. Runtime memakai PDO dengan PostgreSQL/Supabase untuk data akun, kelompok, tugas, dan telemetry; beberapa preferensi dan catatan aktivitas UI tetap lokal.

## Fitur

- Login, registrasi, session, password hashing, dan perlindungan CSRF.
- Dashboard, pengelolaan kelompok dan anggota, serta CRUD tugas.
- Riwayat telemetry dan ringkasan kontribusi/WEI.
- Integrasi Google OAuth dan GitHub App yang dapat dikonfigurasi.
- Email OTP melalui Brevo.
- Pemeriksaan runtime di `/healthcheck.php`.

## Prasyarat

- PHP 8.1 atau lebih baru dengan ekstensi `pdo_pgsql` aktif.
- PostgreSQL/Supabase yang sudah disiapkan untuk FairShare.
- PowerShell pada Windows untuk langkah setup di bawah.

## Setup lokal

1. Letakkan folder proyek di document root XAMPP atau pilih direktori kerja yang sesuai.
2. Aktifkan `pdo_pgsql` di `php.ini`, lalu restart Apache jika memakai XAMPP.
3. Dari root repository, buat konfigurasi lokal:

   ```powershell
   Copy-Item data/.env.example data/.env
   ```

4. Isi `data/.env` dengan konfigurasi lingkunganmu. Gunakan `DB_USER` untuk nama role PostgreSQL. `DB_DATABASE` menjadi nama database utama; `DB_NAME` hanya untuk kompatibilitas lama. `DB_SSLMODE` default-nya `require`.
5. Jalankan aplikasi dengan Apache atau dari root repository:

   ```powershell
   php -S 127.0.0.1:8000
   ```

6. Buka `http://127.0.0.1:8000/` dan pemeriksaan runtime di `http://127.0.0.1:8000/healthcheck.php`.

`data/.env` adalah satu-satunya file environment yang dibaca aplikasi. Jangan commit atau membagikannya. Jangan menimpa file lokal yang sudah ada tanpa menyimpan nilainya terlebih dahulu.

## Database

Tabel inti yang dipakai aplikasi mencakup `users`, `groups`, `group_members`, `tasks`, dan `telemetry_logs`. `data/schema.sql` dan berkas migration adalah referensi untuk pengelolaan skema. Jangan menjalankannya kembali pada database berisi data; periksa skema aktual dan rencana deployment terlebih dahulu.

Gunakan role aplikasi dengan izin minimum yang diperlukan. Jangan gunakan akun administrator database sebagai kredensial runtime. Detail konfigurasi dan prosedur developer ada di [docs/dev.md](docs/dev.md).

## WEI dan telemetry

WEI saat ini mengikuti implementasi pada contribution engine: kontribusi tugas dan telemetry tervalidasi diproses sesuai aturan kode. Dokumen [metodologi WEI](docs/CONTRIBUTION_SCORING_METHODOLOGY.md) menjelaskan cakupan dan batasannya. Jangan menafsirkan catatan telemetry manual sebagai aktivitas GitHub/Google yang diambil otomatis.

## Validasi lokal

Sintaks PHP dapat diperiksa dengan `php -l` pada file terkait. Tes unit yang tersedia berada di `tests/`; beberapa tes integrasi memerlukan layanan eksternal, jadi gunakan hanya tes yang sesuai dengan lingkungan lokal.
