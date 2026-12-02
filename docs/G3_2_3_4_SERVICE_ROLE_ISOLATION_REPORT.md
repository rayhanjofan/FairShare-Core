# G3.2.3.4 — Supabase service_role isolation

## Hasil

Migration 006 dan preflight lokal kini memeriksa dua arah hubungan browser/backend dengan `service_role`. Runtime verifier juga mendeteksi akses membership role browser terhadap `service_role` dalam transaksi read-only.

Status: **READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.** Keadaan membership aktual belum diverifikasi pada project Supabase.

## Dua arah pemeriksaan

- **`service_role` → `anon`, `authenticated`, atau `fairshare_app`:** pemeriksaan yang telah ada. Ini mendeteksi service role menjadi anggota role lain yang ACL-nya dipersempit oleh migration 006. Hubungan tersebut bisa membuat perubahan ACL berdampak pada akses service role.
- **`anon`/`authenticated` → `service_role`:** pemeriksaan baru. Ini mendeteksi browser role yang dapat memperoleh hak service role melalui membership langsung atau rantai membership. Jalur ini berisiko mengekspos hak server kepada sesi browser.

Migration memeriksa semua indikator sebelum melanjutkan ke perubahan ACL. Temuan apa pun menghasilkan `RAISE EXCEPTION` berstatus `Preflight BLOCKER`, dengan instruksi review administrator. Migration tidak mengubah membership, tidak menghapus role/grant, dan tidak memakai `CASCADE`.

## MEMBER, USAGE, dan SET

- `pg_has_role(..., 'MEMBER')` menunjukkan membership langsung maupun tidak langsung, terlepas dari apakah privilege role sedang diwarisi. Ini adalah pemeriksaan utama untuk hubungan membership.
- `pg_has_role(..., 'USAGE')` menunjukkan privilege role yang tersedia segera melalui inheritance.
- `pg_has_role(..., 'SET')` memeriksa kemampuan melakukan `SET ROLE` ke role tujuan.
- `anon` dan `authenticated` yang memiliki salah satu membership/access path ke `service_role` adalah **BLOCKER**. Jika salah satu role tidak tersedia/tidak terlihat atau bukti tidak dapat dibaca, hasilnya **NOT VERIFIED** di preflight dan WARNING dengan exit code nonzero di verifier.

Pada PostgreSQL 15, preflight/verifier memakai `MEMBER` dan `USAGE`. Mulai PostgreSQL 16, keduanya juga memeriksa `SET`; query `SET` terpisah tidak boleh dijalankan pada PostgreSQL 15–17 kecuali versi server telah menunjukkan `server_version_num >= 160000`. Migration menggunakan cabang versi yang sama. Tidak ada referensi kolom `pg_auth_members.inherit_option` atau `set_option` pada pemeriksaan baru ini.

## File berubah

- `database/migrations/006_harden_fairshare_database_security.sql` — gate browser-to-service membership/USAGE/SET sebelum perubahan ACL.
- `database/preflight/006_security_preflight.sql` — query isolasi browser, status per role, direct edge, dan statement SET khusus PostgreSQL 16+.
- `scripts/runtime_security_verifier_lib.php` — assessment isolasi berbasis fixture.
- `scripts/verify_fairshare_runtime_role.php` — pemeriksaan `anon`/`authenticated` ke `service_role` dalam transaksi READ ONLY; output tidak memuat konfigurasi atau secret.
- `tests/RuntimeSecurityVerificationTest.php` — simulasi sembilan kondisi yang diminta.
- `docs/G3_2_3_PREFLIGHT_GUIDE.md`
- `docs/G3_2_3_PREFLIGHT_REPORT_TEMPLATE.md`
- `docs/G3_2_3_IMPLEMENTATION_REPORT.md`
- `docs/G3_2_3_4_SERVICE_ROLE_ISOLATION_REPORT.md` — laporan ini.

Backup file yang sudah ada sebelum perubahan berada di `.local-backup/G3_2_3_4/`.

## Hasil validasi

PHP CLI 8.2.12:

- PHP lint verifier, helper, dan test files: **PASS**.
- `RuntimeSecurityVerificationTest.php`: **47 PASS, 0 FAIL**.
- `GitHubAccountLinkingTest.php`: **51 PASS, 0 FAIL**.
- `WeiContributionEngineTest.php`: **60 PASS, 0 FAIL**.
- `test_smart_assignment_helpers.php`: **11 PASS, 0 FAIL**.
- Pemeriksaan statis preflight: **35 statement**, semuanya SELECT/WITH; tidak ditemukan statement mutation/DDL/DML.
- `git diff --check`: **PASS**.

Tes isolasi mencakup sembilan kondisi yang diminta: tidak ada membership, anon membership, authenticated membership, membership tidak langsung, USAGE, SET PG16+, SET yang diabaikan pada PG15, evidence tidak tersedia, dan blocker sebelum perubahan ACL. Tes juga memastikan pemeriksaan verifier berada dalam transaksi READ ONLY.

## Blocker administrator yang tersisa

- Jalankan query preflight secara manual di project/database yang benar dan catat status per `anon` serta `authenticated`.
- Jika MEMBER, USAGE, atau SET ditemukan, administrator harus memeriksa edge langsung, rantai membership, role attributes, dan opsi membership. Jangan deploy migration 006 sebelum administrator menyelesaikan dan menyetujui temuan.
- Jika salah satu role tidak terlihat, tandai NOT VERIFIED dan selesaikan keterbatasan akses katalog sebelum membuat keputusan deploy.

## Konfirmasi batasan

- Tidak ada file `.env` yang dibuka, dibaca, dicetak, atau diubah.
- Tidak ada koneksi PostgreSQL/Supabase, query database, API eksternal, atau eksekusi migration.
- Migration 005 tidak berubah. Migration 006 hanya diedit lokal dan tidak dijalankan.
- Tidak ada perubahan database aktual, role, password, ACL, RLS, policy, atau data. Formula WEI dan integrasi Google tidak diubah.
