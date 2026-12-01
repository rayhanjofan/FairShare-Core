# G3.2.3.2 — Security Privilege and RLS Verification Hardening

## Temuan dan perbaikan

- Block `DO $preserve_service_role$` kini menyalin PUBLIC table/view privilege yang efektif bagi `service_role` beserta grant option yang sama. Preservation column-only sebelumnya tetap khusus pada kolom yang sama dan grant option hanya ikut bila ACL kolom PUBLIC grantable.
- PUBLIC `EXECUTE` pada kedua function target dipreservasi kepada `service_role`, termasuk grant option bila ACL PUBLIC efektif memilikinya.
- `$preserve_service_role_defaults$` mempertahankan grant option untuk global default `PUBLIC EXECUTE` serta default ACL schema `public` bagi TABLES, SEQUENCES, dan FUNCTIONS.
- Hak yang tidak diberikan oleh PUBLIC tidak dimaterialisasi dari ACL PUBLIC. Tidak ada privilege table-level untuk menggantikan column-only grant.
- Tidak ada grant option `service_role` yang sengaja diturunkan: setiap grant option yang memang ada di PUBLIC dipertahankan pada privilege/object scope yang sama. Grant browser tetap dicabut sesuai tujuan hardening.
- Migration tidak menggunakan `CASCADE`. REVOKE dengan perilaku RESTRICT dapat gagal jika privilege dependency chain masih ada; transaksi migration harus dibatalkan dan administrator meninjau grant chain sebelum percobaan lain. Tidak ada penghapusan dependent privilege otomatis.
- Policy `fairshare_app_backend_full_access` divalidasi sebagai PERMISSIVE, FOR ALL, roles tepat `fairshare_app`, USING `true`, WITH CHECK `true` baik di `DO $preflight$` maupun pemeriksaan ulang `DO $policies$`. Policy restrictive dengan nama yang sama menghasilkan blocker. Restrictive policy lain yang berlaku untuk `fairshare_app` menghentikan preflight migration untuk review administrator; tidak ada policy lama yang dihapus atau diubah otomatis.

## Runtime verifier

`scripts/verify_fairshare_runtime_role.php` kini memeriksa kedua browser role (`anon`, `authenticated`) terhadap 12 tabel dan 3 analytics views. Pemeriksaan efektif meliputi SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER, serta privilege kolom SELECT, INSERT, UPDATE, REFERENCES. Fungsi privilege PostgreSQL turut mendeteksi hak yang datang dari PUBLIC. Objek hilang menghasilkan FAIL; bukti privilege yang hilang/null menghasilkan WARNING dan bukan PASS. PERMISSIVE policy target harus cocok persis; restrictive policy tambahan yang berlaku menghasilkan WARNING/blocker. `MAINTAIN` hanya diperiksa bila versi PostgreSQL minimal 18. Existing sequences tetap mengikuti persetujuan administrator dari preflight.

Verifier memerlukan koneksi database ketika administrator menjalankannya. Verifier tidak dijalankan dalam pekerjaan ini.

## File yang diubah

- `database/migrations/006_harden_fairshare_database_security.sql`
- `database/preflight/006_security_preflight.sql`
- `scripts/verify_fairshare_runtime_role.php`
- `scripts/runtime_security_verifier_lib.php` (helper murni untuk logika verifier yang dapat diuji tanpa database)
- `tests/RuntimeSecurityVerificationTest.php`
- `docs/G3_2_3_PREFLIGHT_GUIDE.md`
- `docs/G3_2_3_PREFLIGHT_REPORT_TEMPLATE.md`
- `docs/G3_2_3_IMPLEMENTATION_REPORT.md`
- `docs/G3_2_3_2_SECURITY_VERIFICATION_HARDENING_REPORT.md`

Migration 005 tidak berubah. Backup file yang telah ada sebelum perubahan berada di `.local-backup/G3_2_3_2/`.

## Preflight dan validasi

Preflight berisi **30 statement READ-ONLY**: 29 query dasar SELECT/WITH yang kompatibel PostgreSQL 15–17, ditambah satu query MAINTAIN khusus PostgreSQL 18+. Policy matrix memuat `permissive`; query tambahan menilai bentuk tepat policy migration serta restrictive policies lain yang berlaku untuk `fairshare_app`.

Seluruh query SQL hanya diperiksa secara statis; tidak ada query preflight atau migration yang dijalankan. Tes memakai fixtures PHP dan pemeriksaan statis source, tanpa database/API.

## Sisa blocker administrator

- Project Supabase belum diperiksa, jadi ACL, grant option, dependency privilege, policy, membership role, dan versi server aktual belum terverifikasi.
- Administrator harus meninjau dependency grant chain sebelum REVOKE atas ACL yang grantable. Jika REVOKE gagal karena dependency, jangan menambahkan CASCADE; selesaikan review/approval secara terpisah.
- Restrictive policy lain untuk `fairshare_app`, jika ditemukan, perlu review administrator sebelum migration dapat dipertimbangkan.
- ACL sequence existing dan kebutuhan consumer tetap memerlukan keputusan administrator; verifier tidak mengasumsikan semua sequence harus dicabut.
- Consumer lintas-schema/eksternal dan status migration 005 masih harus diverifikasi manual.

## Hasil tes

| Pemeriksaan | Hasil |
|---|---|
| PHP 8.2 lint verifier/helper/tes dan tiga tes wajib | PASS — tidak ada syntax error |
| `RuntimeSecurityVerificationTest.php` | PASS — 23 lulus, 0 gagal |
| `GitHubAccountLinkingTest.php` | PASS — 51 lulus, 0 gagal |
| `WeiContributionEngineTest.php` | PASS — 60 lulus, 0 gagal |
| `test_smart_assignment_helpers.php` | PASS — 11 lulus, 0 gagal |
| Statis preflight SQL | PASS — 30 statement SELECT/WITH, 0 statement non-read-only |
| `git diff --check` | PASS — tidak ada whitespace error; Git menampilkan peringatan line-ending pada file workspace lain yang sudah berubah |

Tidak ada koneksi database/API atau eksekusi migration dalam validasi ini. Tes baru menggunakan fixtures lokal dan pemeriksaan statis source.

## Status akhir

**READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.**
