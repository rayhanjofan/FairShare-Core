# Panduan Developer FairShare

Aplikasi menggunakan PHP native dan PostgreSQL/Supabase melalui PDO. Pastikan PHP CLI yang digunakan memiliki ekstensi `pdo_pgsql` aktif.

## Konfigurasi lokal

Dari root repository, buat konfigurasi lokal dengan PowerShell:

```powershell
Copy-Item data/.env.example data/.env
```

Jika `data/.env` sudah ada, jangan timpa. Atur setidaknya parameter database berikut sesuai konfigurasi deployment:

```dotenv
DB_HOST=<supabase-session-pooler-host>
DB_PORT=5432
DB_DATABASE=<database-name>
DB_USER=<application-role-and-project-reference>
DB_PASSWORD=<database-role-password>
DB_SSLMODE=require
```

`DB_DATABASE` memiliki prioritas. `DB_NAME` diterima sebagai nama kompatibilitas jika `DB_DATABASE` kosong. `DB_USER` adalah nama role aplikasi, termasuk format project reference yang diminta Session Pooler. `DB_SSLMODE` default ke `require` bila tidak diisi.

Tambahkan kredensial integrasi hanya bila diperlukan: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`, `APP_ENCRYPTION_KEY`; `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_REDIRECT_URI`; `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_SENDER_NAME`; dan `DOSEN_REGISTRATION_CODE`. Semua loader aplikasi menggunakan `data/.env` yang sama.

Jangan commit atau membagikan `data/.env`. Gunakan role database runtime dengan izin minimum yang dibutuhkan aplikasi; jangan gunakan role admin `postgres` sebagai kredensial aplikasi.

## Menjalankan aplikasi

Dengan XAMPP, aktifkan `pdo_pgsql`, restart Apache, lalu buka `http://localhost/FairShare/`. Untuk PHP built-in server, jalankan dari root proyek:

```powershell
php -S 127.0.0.1:8000
```

Pemeriksaan runtime tersedia di `/healthcheck.php`. Tes alur yang memerlukan database hanya boleh dijalankan terhadap lingkungan yang memang disiapkan untuk pengujian.

## Struktur database

Data aplikasi inti berada pada tabel `public.users`, `public.groups`, `public.group_members`, `public.tasks`, dan `public.telemetry_logs`. Referensi schema ada di `data/schema.sql`; migration historis berada di `data/migrations/` dan `database/migrations/`.

Jangan menjalankan schema atau migration pada database yang sudah digunakan tanpa meninjau struktur aktual, dampak perubahan, backup, dan prosedur deployment. `data/supabase_permissions.sql` dan `database/sql/supabase_permissions.sql` adalah script permission lama yang deprecated dan sengaja gagal tanpa mengubah privilege. Jangan menjalankannya. Gunakan migration 006 yang telah ditinjau melalui prosedur deployment resmi untuk menerapkan matriks least-privilege; jangan mengganti grant migration dengan grant manual yang lebih luas.

Migration 006 tidak mengubah default ACL internal `supabase_admin` dan tidak memblokir hanya karena ACL tersebut ada. Sebelum mutasi ACL, migration menginventarisasi objek yang benar-benar dimiliki `supabase_admin` di schema `public`: inventaris kosong lulus, objek yang ditemukan memerlukan review extension/administrator, dan katalog yang tidak dapat dibaca berstatus NOT VERIFIED. Koneksi `postgres` tidak diasumsikan berwenang mengubah default internal tersebut. Extension relocatable yang baru dipasang diarahkan ke schema `extensions`; extension existing atau non-relocatable tidak dipindahkan otomatis. Ulangi inventory saat extension diaktifkan, dipindahkan, atau di-upgrade. `MAINTAIN` tersedia sejak PostgreSQL 17.

## Catatan integrasi dan kontribusi

Integrasi Google dan GitHub memerlukan konfigurasi OAuth masing-masing. Pengiriman email OTP memakai Brevo. Loader environment hanya mengambil nilai dari `data/.env`; template yang dapat disalin berada di `data/.env.example`.

Telemetry manual tidak membuktikan aktivitas eksternal. Perhitungan WEI dan validasi telemetry berada pada `includes/contribution_engine.php` dan `includes/telemetry_validator.php`; lihat `docs/CONTRIBUTION_SCORING_METHODOLOGY.md` untuk penjelasan perilakunya.
