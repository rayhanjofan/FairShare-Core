# FairShare — Sistem Audit & Pengukuran Kontribusi Kolaborasi Mahasiswa Berbasis Telemetri

> **Program:** Project Based Learning (PBL) — D-IV Teknik Informatika (Kelas TI-2B), Politeknik Negeri Malang  
> **Live Demo:** [https://fairshare-core-production.up.railway.app](https://fairshare-core-production.up.railway.app)  
> **Repository:** [https://github.com/rayhanjofan/FairShare-Core](https://github.com/rayhanjofan/FairShare-Core)

**FairShare** (*BerbagiAdil*) adalah aplikasi web berbasis telemetri untuk mendigitalkan pemantauan kolaborasi tugas kelompok mahasiswa. Sistem ini menarik bukti aktivitas nyata secara otomatis dari **GitHub** (commit & webhook *real-time*) dan **Google Docs** (riwayat aktivitas Drive), memvalidasi setiap event secara berlapis, serta menghitung skor kontribusi objektif berbasis **Weighted Effort Index (WEI)** sehingga dosen dan tim dapat mengevaluasi pemerataan beban kerja secara transparan.

---

## Fitur Utama

- **Autentikasi & Keamanan Multi-Role:** Registrasi dan login untuk peran `Dosen` dan `Mahasiswa`, verifikasi OTP email (Brevo API), proteksi CSRF, *prepared statements*, serta Row-Level Security (RLS) PostgreSQL.
- **Manajemen Kelas & Kelompok Kolaborasi:** Pembuatan kelas oleh dosen, pembentukan kelompok dengan kode undangan unik, aturan 1 mahasiswa 1 kelompok per kelas, manajemen peran **Project Manager (PM)**, serta fitur keluar kelompok mandiri dan pengeluaran anggota dengan proteksi audit.
- **Distribusi Tugas WBS & Pengikatan Resource:** Pengelolaan tugas berbasis *Work Breakdown Structure* (WBS) dengan bobot kesulitan (1–5), target minggu, tenggat waktu, serta pengikatan 1 *resource* spesifik (repositori GitHub atau dokumen Google Docs) per tugas.
- **Integrasi OAuth 2.0 & Telemetri Otomatis:** Penautan akun GitHub (GitHub App OAuth PKCE & Webhook `push` *real-time*) serta akun Google (OAuth 2.0 dengan scope `drive.activity.readonly` & `drive.metadata.readonly`, token terenkripsi AES-256-GCM).
- **Historical Repository Backfill & Safe Re-Attribution:** Penarikan riwayat commit lama secara bertahap (*batch pagination*), pengayaan judul commit dan *short SHA*, pencatatan aktivitas `Unattributed` secara transparan tanpa merusak skor, serta pencocokan ulang otomatis (`re-attribution`) saat anggota menautkan akunnya.
- **Dual-Engine Scoring (WEI V1 & Shadow V2):** Perhitungan skor kontribusi resmi **WEI V1** berbasis kelayakan event dan bobot kesulitan tugas, berdampingan dengan evaluator eksperimental **Shadow V2** berbasis analisis sesi kerja dan deteksi pola *anti-gaming*.
- **Visualisasi Progress Tugas & Laporan Audit:** *Stacked distribution bar* dan *progress bar* kontribusi per anggota di setiap tugas, grafik batang tren aktivitas harian (WIB), tabel audit dengan filter & paginasi, serta ekspor laporan ke format **CSV**.

---

## Matriks Hak Akses Pengguna

| Peran Pengguna | Cakupan Akses | Tanggung Jawab & Hak Akses Utama |
| :--- | :--- | :--- |
| **Dosen** | Seluruh kelas yang diampu beserta kelompok & tugas di dalamnya | Membuat & mengelola kelas, membuat kelompok atau mengawasi anggota, melihat rekap skor WEI seluruh kelompok, mengaudit log telemetri (V1 & Shadow V2), serta mengekspor laporan CSV. |
| **Mahasiswa — Project Manager (PM)** | Kelas yang diikuti & kelompok yang dipimpin | Mengelola struktur tugas WBS kelompok (tambah/ubah/hapus tugas, bobot 1–5, tenggat), mengikat/mengganti *resource* GitHub atau Google Docs pada tugas, memicu sinkronisasi & *backfill* histori commit, mengeluarkan anggota non-PM dengan proteksi audit, serta memantau kontribusi tim. |
| **Mahasiswa — Anggota Kelompok** | Kelas yang diikuti & kelompok tempat terdaftar | Bergabung ke kelompok via kode undangan, menautkan akun GitHub & Google Drive masing-masing agar aktivitas teridentifikasi, melihat daftar tugas WBS, memantau progress & skor WEI pribadi maupun tim, serta keluar dari kelompok secara mandiri sesuai aturan audit. |

---

## Arsitektur & Teknologi

FairShare dibangun dengan pendekatan **Native PHP Monolith** tanpa *framework* pihak ketiga untuk menjaga performa, kemudahan audit keamanan, dan portabilitas deployment:

- **Backend:** PHP 8.2 dengan *modular thin entrypoints* di root yang meneruskan eksekusi ke modul halaman di `pages/` dan logika inti di `includes/`.
- **Database:** PostgreSQL / Supabase menggunakan PDO (`pdo_pgsql` & `pgsql`), dilengkapi *Stored Functions* (`fn_group_wei_summary`), *Views* (`v_task_activity_summary`), kolom `JSONB` untuk metadata telemetri & hasil evaluasi Shadow V2, serta kebijakan **Row-Level Security (RLS)** dengan pemisahan role runtime minimum.
- **Integrasi API:**
  - **GitHub App REST API & Webhooks:** Autentikasi instalasi JWT/RS256, OAuth PKCE untuk penautan akun mahasiswa, webhook `push` terverifikasi HMAC SHA-256, serta *batch historical backfill*.
  - **Google Drive Activity API & OAuth 2.0:** Penarikan aktivitas dokumen berbasis revisi dengan token terenkripsi `AES-256-GCM` (`APP_ENCRYPTION_KEY`).
  - **Brevo Transactional Email API:** Pengiriman kode OTP verifikasi akun dan reset kata sandi.
- **Frontend:** HTML5 semantik, CSS3 berbasis *Design Tokens* (`assets/style.css`) dengan dukungan **Light Mode** & **Dark Mode** anti-FOUC, Vanilla JavaScript (`assets/app.js`), serta grafik SVG murni tanpa ketergantungan library CDN eksternal.
- **Deployment:** Kontainerisasi Docker (`php:8.2-apache`, OPcache aktif) yang dijalankan di **Railway**.

---

## Struktur Direktori Produksi

```text
FairShare-Core/
├── actions/                  # Endpoint aksi cepat (mis. telemetry/add_telemetry.php)
├── assets/                   # Aset statis frontend (style.css, app.js, fairshare-logo.svg)
├── config/                   # Konfigurasi environment & bootstrap koneksi PDO (db.php, environment.php)
├── data/                     # Template .env.example, schema.sql referensi, & file runtime lokal (tidak di-commit)
├── database/
│   └── migrations/           # Skrip migrasi SQL bertahap (001 s.d. 010) untuk skema, WEI, RLS, OAuth, & backfill
├── docs/                     # Dokumentasi arsitektur, metodologi WEI, panduan dev, & laporan audit keamanan
├── includes/                 # Pustaka inti aplikasi (bootstrap, contribution_engine, validation_v2, telemetry_validator, mailer)
├── integrations/
│   ├── github/               # Modul GitHub App (connect, callback, install, setup, sync, backfill, webhook)
│   └── google/               # Modul Google OAuth & Drive Activity sync (connect, callback, disconnect, sync)
├── pages/
│   ├── analytics/            # Halaman audit telemetri, kontribusi WEI, dan ekspor laporan CSV
│   ├── auth/                 # Halaman login, registrasi, verifikasi OTP, reset password, dan logout
│   ├── classroom/            # Halaman manajemen kelas & detail kelas
│   ├── dashboard/            # Halaman dashboard ringkasan & notifikasi
│   ├── settings/             # Halaman akun, integrasi OAuth, dan pengaturan tampilan
│   ├── tasks/                # Halaman daftar tugas WBS & detail tugas (progress bar, chart tren, audit V1/V2)
│   └── teams/                # Halaman daftar kelompok & detail tim
├── scripts/                  # Skrip utilitas CLI, verifikasi role runtime, revalidasi telemetri, & startup container
├── storage/                  # Penyimpanan log runtime aplikasi (storage/logs/)
├── tests/                    # Suite pengujian unit & integrasi (WeiContributionEngineTest, validasi V2, backfill, keamanan)
├── workers/                  # Skrip worker sinkronisasi latar belakang (sync_google.php)
├── Dockerfile                # Definisi image produksi PHP 8.2 + Apache + pdo_pgsql + opcache
├── router.php                # Router lokal untuk PHP built-in development server
├── healthcheck.php           # Endpoint pemeriksaan kesehatan koneksi database & konfigurasi runtime
└── *.php (root)              # Thin entrypoints publik (index, dashboard, classes, teams, tasks, task_detail, audit, reports, dll.)
```

---

## Panduan Instalasi & Konfigurasi Lokal

### Prasyarat
- **PHP 8.2+** dengan ekstensi `pdo_pgsql`, `pgsql`, `openssl`, `curl`, dan `mbstring` aktif.
- **PostgreSQL 14+** atau proyek **Supabase** yang telah disiapkan.
- **Git** untuk manajemen kode sumber.

### Langkah Menjalankan Aplikasi

1. **Clone repositori**
   ```bash
   git clone https://github.com/rayhanjofan/FairShare-Core.git
   cd FairShare-Core
   ```

2. **Konfigurasi Environment Variables**
   Salin berkas template `data/.env.example` menjadi `data/.env` lalu isi kredensial lokal Anda (jangan pernah melakukan *commit* pada `data/.env`):
   ```bash
   cp data/.env.example data/.env
   ```
   Variabel utama yang digunakan aplikasi:
   - **Database:** `DB_HOST`, `DB_PORT` (`5432`), `DB_DATABASE`, `DB_USER`, `DB_PASSWORD`, `DB_SSLMODE` (`require`)
   - **Google OAuth & Enkripsi Token:** `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`, `APP_ENCRYPTION_KEY`
   - **GitHub App:** `GITHUB_APP_ID`, `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_PRIVATE_KEY`, `GITHUB_WEBHOOK_SECRET`, `GITHUB_APP_REDIRECT_URI`
   - **Email OTP (Brevo) & Pendaftaran Dosen:** `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_SENDER_NAME`, `DOSEN_REGISTRATION_CODE`

3. **Inisialisasi Skema & Migrasi Database**
   Jalankan skema awal (`data/schema.sql`) dan terapkan seluruh berkas migrasi di `database/migrations/` secara berurutan mulai dari `001` hingga `010` (`001_initial_schema.sql`, `001_hierarchical_classes.sql`, `002_repair_group_members_constraints.sql`, `002_smart_assignment_google.sql`, `003_telemetry_validation_and_wei.sql`, `004_standardize_wei_telemetry.sql`, `005_github_app_integration.sql`, `006_harden_fairshare_database_security.sql`, `007_github_app_runtime_permissions.sql`, `008_fix_github_multiuser_linking.sql`, `009_google_oauth_token_health.sql`, `010_github_backfill_cursor.sql`) pada instance PostgreSQL/Supabase Anda.

4. **Menjalankan Server Lokal**
   Jalankan PHP built-in server dari root repositori (atau arahkan DocumentRoot Apache/Laragon/XAMPP ke folder proyek):
   ```bash
   php -S 127.0.0.1:8000 router.php
   ```
   Buka `http://127.0.0.1:8000/` di browser, serta verifikasi status koneksi runtime melalui `http://127.0.0.1:8000/healthcheck.php`.

5. **Menjalankan Pengujian Inti (Opsional)**
   ```bash
   php tests/WeiContributionEngineTest.php
   ```

---

## Tim Pengembang

**Kelompok 1 — BerbagiAdil (FairShare)**  
Program Studi D-IV Teknik Informatika (Kelas TI-2B)  
Jurusan Teknologi Informasi — Politeknik Negeri Malang  
*Project Based Learning (PBL) Semester Gasal 2026/2027*

| Nama Lengkap | NIM | Peran dalam Tim |
| :--- | :--- | :--- |
| **Rayhan Jofan Halim** | `254107020230` | Project Manager, Core Architecture, WEI & Shadow V2 Engine, GitHub App Integration, & Security |
| **Elsa Marthalinda** | `254107020204` | Backend Developer, Google OAuth & Drive Activity Integration, & Testing |
| **Denabil550** *(konfirmasi nama lengkap & NIM)* | `-` | UI/UX Designer & Frontend Developer (Design System, Light/Dark Mode, Dashboard, WBS & Audit UI) |
| **RezzAja** *(konfirmasi nama lengkap & NIM)* | `-` | Frontend & Application Entrypoints Developer |
