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


---

## Tim Pengembang

**Kelompok 1 — BerbagiAdil (FairShare)**  
Program Studi D-IV Teknik Informatika (Kelas TI-2B)  
Jurusan Teknologi Informasi — Politeknik Negeri Malang  
*Project Based Learning (PBL) Semester Gasal 2026/2027*

| Nama Lengkap | NIM | Peran dalam Tim |
| :--- | :--- | :--- |
| **Rayhan Jofan Halim** | `254107020230` | Project Manager, Core Architecture, WEI & Shadow V2 Engine, GitHub App Integration, SecurityBackend Developer, Google OAuth & Drive Activity Integration |
| **Elsa Marthalinda** | `254107020204` | Dokumentator, UI/UX Designer & Frontend Developer Testing |
| **Denabil550** *(konfirmasi nama lengkap & NIM)* | `-` | UI/UX Designer & Frontend Developer (Design System, Light/Dark Mode, Dashboard, WBS & Audit UI) |
| **RezzAja** *(konfirmasi nama lengkap & NIM)* | `-` | Frontend & Application Entrypoints Developer |
