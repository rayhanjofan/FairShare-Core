# Audit Standardisasi Konfigurasi Environment FairShare G3.2.2

## Hasil

Kode PHP aplikasi memakai satu sumber konfigurasi aktif, `data/.env`, melalui loader bersama di `config/environment.php`. Template yang boleh dibagikan adalah `data/.env.example`. Root `.env` dan `config/.env` tidak menjadi fallback aplikasi.

Audit ini memeriksa source dan metadata Git saja. Tidak ditemukan arsip ZIP audit di workspace; hasil ini didasarkan pada source workspace saat ini. Tidak ada isi file `.env` aktif atau historis yang dibuka.

## File terkait dan perubahan

File yang disiapkan atau diselaraskan untuk standardisasi ini:

- `config/environment.php` — parser serta cache nilai environment dan path tunggal `data/.env`; resolver konfigurasi database murni untuk tes tanpa membuat koneksi.
- `config/db.php` — memakai resolver bersama; `DB_DATABASE` mendahului fallback kompatibilitas `DB_NAME`; default database `postgres`; default SSL `require`.
- `includes/bootstrap.php` — `app_env()` meneruskan permintaan ke loader yang sama.
- `data/db.php` — wrapper kompatibilitas ke `config/db.php`.
- `data/.env.example` — template dengan placeholder dan nilai kosong untuk kredensial.
- `tests/GitHubAccountLinkingTest.php` — pemeriksaan path tunggal, konsistensi consumer, default database/SSL, dan template tanpa membaca file aktif.
- `README.md`, `docs/dev.md`, `docs/SMART_ASSIGNMENT_INTEGRATION.md`, `docs/G3_2_RUNTIME_ROLE_CUTOVER.md` — instruksi setup diarahkan ke `data/.env` dan nama `DB_USER`.
- `docs/ENV_CONFIGURATION_AUDIT.md` — laporan ini.

`.gitignore` diperbarui agar hanya `data/.env.example` yang dikecualikan dari pola ignore environment. Sejumlah file pada workspace sudah berstatus berubah sebelum pekerjaan ini dimulai; laporan ini mencatat kondisi final dan tidak mengatribusikan perubahan awal tersebut sebagai edit baru.

Backup source dibuat sebelum edit di `.local-backup/G3_2_2/`, dengan struktur nama file dan akhiran `.bak`. Tidak ada file `.env` yang disalin ke backup.

## Arsitektur loader final

`config/environment.php` menetapkan path `<repository>/data/.env`. Loader membaca dan mem-parse file secara lazy satu kali per request PHP, lalu menyimpan hasilnya dalam static cache. Parser menerima fixture string agar pengujian dapat dilakukan tanpa membuka environment aktif.

`config/db.php` memakai `fairshare_db_settings()` dari loader tersebut. `includes/bootstrap.php` mendefinisikan `app_env()` sebagai delegasi ke `fairshare_env()`. `data/db.php` hanya meneruskan include ke loader database utama. Google, GitHub, Brevo, dan validasi kode registrasi memakai `app_env()`.

Pemeriksaan source seluruh PHP menemukan tidak ada loader alternatif seperti `getenv()`, `parse_ini_file()`, Dotenv, pembacaan root `.env`, atau pembacaan `config/.env`. Tes juga memastikan hubungan delegasi ini secara source-level tanpa memanggil loader terhadap file aktif.

## Variabel konfigurasi yang digunakan

- Database: `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_NAME` (fallback kompatibilitas), `DB_USER`, `DB_PASSWORD`, `DB_SSLMODE`.
- Google: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`, `APP_ENCRYPTION_KEY`.
- GitHub: `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_REDIRECT_URI`.
- Mail/Brevo: `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_SENDER_NAME`.
- Registrasi dosen: `DOSEN_REGISTRATION_CODE`.

Jika `DB_DATABASE` kosong atau tidak ada, resolver menggunakan `DB_NAME`; jika keduanya tidak tersedia, nama database menjadi `postgres`. SSL mode kosong/tidak tersedia menjadi `require`. Nilai SSL yang dikonfigurasi tetap divalidasi terhadap daftar mode PostgreSQL yang didukung.

## Template dan Git ignore

`data/.env.example` memuat semua variabel di atas, komentar singkat per kelompok, dan tidak memuat kredensial. Kolom kredensial rahasia kosong; host, callback lokal, role, dan nama database menggunakan placeholder. `DB_SSLMODE=require` disertakan. Tidak dibuat template `.env.example` di root atau `config/`.

Aturan `.gitignore` mengabaikan `.env` dan variasi `.env.*` pada root/config/data. Pengecualian hanya mengizinkan template `data/.env.example`; `git check-ignore` mengonfirmasi path `.env` diabaikan, root/config `.env.example` tetap diabaikan, dan `data/.env.example` tidak diabaikan. Metadata `git ls-files --stage` tidak menunjukkan file aktif atau template tersebut terlacak/staged.

## Dokumentasi dan konflik README

Instruksi setup pada README, panduan developer, panduan integrasi, dan panduan cutover menggunakan:

```powershell
Copy-Item data/.env.example data/.env
```

Instruksi mengingatkan agar file lokal yang sudah ada tidak ditimpa. Contoh database menggunakan `DB_USER`; `DB_NAME` hanya dijelaskan sebagai fallback kompatibilitas. Penanda merge conflict `<<<<<<<`, `=======`, dan `>>>>>>>` telah dihapus dari README. Pencarian ulang tidak menemukan penanda konflik tersebut pada README atau dokumen setup yang diperiksa.

## Riwayat Git (metadata path saja)

- `d77e9b4608acc637d0778e9471f1dd7e60228f1e` — `.env`
- `d77e9b4608acc637d0778e9471f1dd7e60228f1e` — `config/.env`
- `5e5ad15a210589d79b2162cf9859aa45adc7e222` — `config/.env.example`
- `584fe228adad580d1007b9920b1bde8ce79b8087` — `config/.env.example`

Pencarian metadata atas `.env`, `config/.env`, `data/.env`, dan variasi `.env*` tidak menemukan commit untuk `data/.env`. Perintah Git hanya mengambil hash commit dan nama path; blob historis tidak dibaca.

## Verifikasi

- PHP lint: **11 file PHP berubah — lulus**.
- `tests/GitHubAccountLinkingTest.php`: **42 lulus, 0 gagal**, termasuk tes konfigurasi dan cache baru.
- `tests/WeiContributionEngineTest.php`: **60 lulus, 0 gagal**.
- `tests/test_smart_assignment_helpers.php`: **11 lulus, 0 gagal**.
- Total: **113 assertion lulus, 0 gagal**.
- `git diff --check`: **lulus**.

Tes GitHub menggunakan transport stub. Tidak ada tes yang membuka koneksi atau menjalankan query database, dan tidak ada request ke Google, GitHub, atau Brevo.

## Konfirmasi batasan

Tidak ada file `.env` aktif atau historis yang dibuka, dibaca, dicetak, disalin, diubah, atau dihapus. Pemeriksaan terhadap file tersebut dibatasi pada metadata path, status pelacakan, dan aturan ignore Git. Tidak ada koneksi/query database, migration, perubahan data/role/ACL/RLS/password database, atau rewrite riwayat Git. Tidak ada request API eksternal. Formula WEI, telemetry, dan logika kontribusi tidak diubah.
