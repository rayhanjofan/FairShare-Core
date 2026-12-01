# G3.2.2.2 — Integration Page Pre-Migration Compatibility

## Penyebab

`pages/settings/integrations.php` sebelumnya selalu menjalankan `SELECT` pada `public.github_user_accounts` saat halaman dibuka. Tabel tersebut baru dibuat oleh migration 005, sehingga halaman gagal sebelum migration itu tersedia.

## File yang diubah

- `pages/settings/integrations.php` — mengecek keberadaan tabel melalui helper schema sebelum membaca akun, menampilkan status migration, dan menonaktifkan tindakan verifikasi/pemutusan saat tabel belum tersedia. Form username legacy tetap aktif.
- `integrations/github/github_service.php` — menambahkan katalog probe `to_regclass()`, helper pembacaan bersyarat, dan helper status GitHub.
- `integrations/github/connect.php` — menolak memulai OAuth sebelum migration 005 tersedia.
- `integrations/github/callback.php` — menghentikan callback sebelum token exchange/API GitHub jika migration 005 tidak tersedia.
- `integrations/github/disconnect.php` — menghentikan pemutusan akun sebelum mengakses tabel baru jika migration 005 tidak tersedia.
- `tests/GitHubAccountLinkingTest.php` — menambah tes fixture untuk kondisi schema tidak tersedia/tersedia, status, guard query, username legacy, dan keberadaan alur Google.
- `docs/G3_2_2_2_INTEGRATION_COMPATIBILITY_REPORT.md` — laporan ini.

Backup sebelum edit disimpan di `.local-backup/G3_2_2_2/`.

## Perilaku sebelum dan sesudah

### Sebelum migration 005

Sebelumnya halaman langsung membaca `github_user_accounts` dan dapat gagal dengan missing relation. Sekarang katalog dicek melalui `to_regclass('public.github_user_accounts')`. Bila hasilnya tidak tersedia, `githubAccount` menjadi `null` dan callback pembaca akun tidak dipanggil. Halaman menampilkan bahwa GitHub App memerlukan migration 005; tombol verifikasi dan disconnect tidak dirender. Connect, callback, dan standalone disconnect juga memeriksa schema sebelum memulai alur GitHub.

Username lama tetap dibaca/diperbarui melalui `public.users.github_username`. Kegagalan katalog atau database lain tidak ditangkap sebagai “migration belum tersedia”; probe berada di luar penanganan error OAuth/disconnect dan kegagalan query tetap terlihat sebagai error database.

### Setelah migration 005

Bila katalog menunjukkan tabel tersedia, halaman menjalankan query akun yang sama seperti sebelumnya. Data numeric GitHub ID/login tetap dibaca dan status akun terverifikasi tetap ditampilkan. Proses OAuth, callback, dan disconnect melanjutkan alur yang ada.

Google integration tidak diubah: `fs_google_integration()`, status scope/credential, link connect, link refresh, dan endpoint disconnect tetap berada di tempat yang sama. Tidak ada perubahan terhadap OAuth, token, scopes, atau sinkronisasi Google.

## Hasil pengujian

- PHP lint: **6 file lulus**.
- `tests/GitHubAccountLinkingTest.php`: **51 lulus, 0 gagal**.
- `tests/WeiContributionEngineTest.php`: **60 lulus, 0 gagal**.
- `tests/test_smart_assignment_helpers.php`: **11 lulus, 0 gagal**.
- `git diff --check`: **lulus**; Git hanya menampilkan peringatan line-ending pada file workspace yang sudah berubah.
- Total: **122 assertion lulus, 0 gagal**. Bagian UI Google dibandingkan dengan backup pra-edit dan identik.

Kondisi schema disimulasikan melalui callback/fixture lokal, bukan dengan Supabase. Tes memastikan reader tidak dipanggil saat schema tidak tersedia dan dipanggil tepat saat schema tersedia.

## Konfirmasi batasan

- Tidak ada isi file `.env` dibaca atau diubah.
- Tidak ada koneksi atau query Supabase/PostgreSQL yang dilakukan saat pengerjaan maupun tes.
- Tidak ada API Google atau GitHub yang dihubungi; tes GitHub menggunakan stub.
- Migration 005 dan 006 tidak dibuka untuk diedit, tidak diubah, dan tidak dijalankan.
- Tidak ada perubahan database, data, role, privilege, ACL, RLS, policy, formula WEI, atau source integrasi Google.

## Status

**READY FOR LOCAL TESTING — NOT READY TO DEPLOY.** Validasi akhir pada lingkungan dengan migration 005 belum dilakukan dan deployment belum disetujui.
