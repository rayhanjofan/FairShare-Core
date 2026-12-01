# G3.2.3 — Laporan Implementasi Database Security Preflight

## Hasil

Disiapkan paket query katalog READ-ONLY untuk pemeriksaan manual sebelum migration 005 dan 006. Query hanya membaca identitas sesi, system catalog, ACL, relasi, view, extension, dan metadata scheduler. Query tidak dijalankan.

Keputusan akhir: **READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.** Hasil Supabase belum tersedia dan persetujuan administrator atas dampak lintas-schema belum diberikan.

## File dibuat

- `database/preflight/006_security_preflight.sql` — 30 statement SELECT/CTE di dalam 9 bagian berjudul (29 dasar untuk PostgreSQL 15+, 1 MAINTAIN bersyarat PostgreSQL 18+).
- `docs/G3_2_3_PREFLIGHT_GUIDE.md` — urutan menjalankan query secara manual, interpretasi output, status temuan, batasan, dan persetujuan administrator.
- `docs/G3_2_3_PREFLIGHT_REPORT_TEMPLATE.md` — template status `PASS / WARNING / BLOCKER / NOT VERIFIED`.
- `docs/G3_2_3_IMPLEMENTATION_REPORT.md` — laporan implementasi ini.
- `scripts/verify_fairshare_runtime_role.php` dan `scripts/runtime_security_verifier_lib.php` — verifier runtime privilege efektif browser serta helper evaluasi fixture.
- `tests/RuntimeSecurityVerificationTest.php` — tes lokal grant option, browser effective privileges, policy permissive/restrictive, missing evidence, dan MAINTAIN version gate.
- `docs/G3_2_3_2_SECURITY_VERIFICATION_HARDENING_REPORT.md` — laporan remediasi G3.2.3.2.

## File diperiksa

- `database/migrations/005_github_app_integration.sql`
- `database/migrations/006_harden_fairshare_database_security.sql`
- `scripts/verify_fairshare_runtime_role.php`
- `docs/G3_2_DATABASE_SECURITY_REMEDIATION.md`
- `docs/G3_2_RUNTIME_ROLE_CUTOVER.md`
- `config/environment.php`
- `config/db.php`

Migration 005 tidak diubah. Migration 006 diperbarui secara lokal: grant option PUBLIC yang efektif bagi `service_role` dipertahankan identik untuk table/view, function EXECUTE, global default function ACL, dan schema `public` default ACL; column-only grants tetap column-only. Policy migration diwajibkan PERMISSIVE dengan bentuk persis; restrictive policy lain yang berlaku memblokir migration sampai ditinjau. Runtime verifier diperluas tetapi tidak dijalankan. Database tidak disentuh.

## Query yang disediakan

1. Database identity/version, versi minimum PostgreSQL 15, status `transaction_read_only`, role saat ini dan indikator kewenangannya.
2. Objek, kolom, constraints, index, prerequisite unique `tasks(id, task_type)`, hubungan `github_repositories` dengan `task_type='github'`, dan inventory relation untuk membantu menemukan migration history tanpa mengasumsikan nama.
3. Role `fairshare_app`, role membership langsung dan reachable, atribut role Supabase, `CONNECT`, `public.USAGE`, serta membership `service_role` yang menjadi gate migration 006.
4. Owner/kind seluruh target 006 dan effective privilege matrix tujuh privilege untuk tabel/view dan empat role; detail ACL kolom memeriksa attacl, grantor/grantee, SELECT/INSERT/UPDATE/REFERENCES, grant option, privilege efektif empat role, PUBLIC column grants, serta preservation candidate service_role.
5. RLS flags serta definisi/permissive state seluruh policy target, validasi bentuk policy migration 006, daftar restrictive policy yang perlu review, dan supplemental inventory semua table-like relation public.
6. Metadata keamanan, ACL, EXECUTE efektif dan definisi `fn_task_progress(uuid)` serta `fn_group_wei_summary(uuid)`, tanpa memanggil fungsi.
7. Default ACL global/schema `public` untuk `postgres`, inventory lintas creator/schema, grantor/grantee/privilege/grantable, indikasi ACL `PUBLIC EXECUTE`, dan ACL seluruh sequence existing pada schema non-system beserta effective USAGE/SELECT/UPDATE empat role.
8. Keberadaan, kind, owner, opsi, definisi dan SELECT efektif tiga analytics view.
9. Schema non-system, function milik `postgres` beserta EXECUTE efektif, extension terpasang, dan pemeriksaan keberadaan scheduler opsional tanpa referensi langsung ke tabel extension yang belum tentu ada.

Migration source tidak menetapkan migration-history table. Inventory relation membantu administrator mengidentifikasi mekanisme yang dipakai; keberadaan objek saja bukan bukti mutlak migration berhasil. Jika history tidak tersedia atau tidak dikenali, catat sebagai `NOT VERIFIED`.

## Validasi READ-ONLY

- Pemeriksaan statis memisahkan komentar dan literal SQL, lalu memeriksa 30 statement: semuanya dimulai dengan `SELECT` atau `WITH`; tidak ditemukan statement DDL, DML, transaction-control, `CALL`, atau `DO`.
- Pencarian statement mutation/control langsung tidak menemukan statement tersebut. Kata privilege seperti `INSERT` dan `UPDATE` muncul hanya sebagai nilai yang diperiksa di query matrix, bukan sebagai operasi database.
- Statement MAINTAIN terpisah hanya untuk PostgreSQL 18+; query dasar tidak menyebut privilege tersebut sehingga tetap kompatibel dengan PostgreSQL 15–17.
- Migration 006 mengubah default sequence ACL bagi sequence baru, bukan sequence yang telah ada. Karena migration tidak menetapkan target ACL sequence existing, review sequence yang menunjukkan PUBLIC/browser access atau kebutuhan service_role yang belum jelas harus BLOCKER sampai administrator menyetujui remediasi.
- REVOKE table-level menghapus privilege kolom terkait menurut dokumentasi PostgreSQL. Preservation lokal di migration 006 sekarang materializes hanya PUBLIC column grants efektif untuk service_role, pada kolom/privilege identik; grant option dipertahankan hanya jika grant PUBLIC pada kolom itu grantable.
- `git diff --check`: lulus. Git mencetak peringatan line-ending LF-to-CRLF pada file workspace lain yang sudah berubah; tidak ada error whitespace dari `git diff --check`.
- PHP 8.2 lint lulus untuk verifier, helper, tes baru, dan tiga test PHP yang diminta. `RuntimeSecurityVerificationTest.php`: 23 lulus; `GitHubAccountLinkingTest.php`: 51 lulus; `WeiContributionEngineTest.php`: 60 lulus; `test_smart_assignment_helpers.php`: 11 lulus. Semua tes berjalan lokal dengan fixtures tanpa database.
- Migration 005 tetap tidak disentuh. Migration 006 diubah secara lokal untuk preservation privilege/grant option dan validasi policy; tidak dieksekusi. Tidak ada staging/commit.

Pemeriksaan sintaks SQL oleh server tidak dilakukan agar tidak menjalankan query. Ini adalah validasi statis teks, bukan jaminan runtime terhadap versi katalog tertentu.

## Objek dan risiko penting

Preflight membandingkan empat tabel GitHub dan prerequisite task dari migration 005, serta 12 tabel, 3 view, 2 fungsi dan role/grant/RLS/default-ACL targets yang didefinisikan migration 006.

Statement `ALTER DEFAULT PRIVILEGES FOR ROLE postgres REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC` mengubah default untuk function baru yang dibuat oleh `postgres` di semua schema database. Tidak adanya row `pg_default_acl` untuk default global tidak menghilangkan built-in default `PUBLIC EXECUTE`. Administrator perlu menginventarisasi consumer lintas-schema dan menyetujui dampak itu sebelum deployment dipertimbangkan.

Query yang mengeluarkan `pg_get_functiondef()` hanya mengambil definisi dua fungsi yang diminta; query tidak mengeksekusinya. Karena function body dapat saja memiliki literal sensitif, panduan membatasi pemeriksaan ke sesi DBA dan melarang penyalinan body mentah ke laporan umum.

## Belum dapat diverifikasi tanpa Supabase

- PostgreSQL version, session role, role attributes/membership, database/schema privileges.
- Apakah migration 005 sudah lengkap diterapkan dan objek memenuhi definisi/owner yang diharapkan.
- Effective privilege, RLS/policy, view options, function body/ACL, serta default ACL aktual.
- Apakah ada PUBLIC column ACL atau sequence ACL pada Supabase, apakah preservation block akan mengambil jalur tersebut, dan apakah consumer memerlukan hak tertentu pada sequence existing.
- Migration-history mechanism yang digunakan deployment.
- Consumer RPC/Data API, extension, scheduler, pipeline dan layanan eksternal yang tidak bisa dipastikan dari source repository atau katalog saja.
- Persetujuan administrator atas global default `PUBLIC EXECUTE` dan dampak pencabutan browser table/view ACL.

## Konfirmasi batasan

- Tidak ada file `.env` yang dibuka, dibaca, dicetak, atau diubah. Tidak ada password, token, atau kredensial yang diakses.
- Tidak ada koneksi PostgreSQL/Supabase atau query database.
- Migration 005 tidak diubah. Migration 006 hanya diubah sebagai source lokal; tidak dijalankan.
- Tidak ada perubahan pada database, data, role, ACL, RLS, policy, view, function, formula WEI, atau integrasi Google/GitHub. Perubahan terhadap preservation block migration hanya berupa file lokal dan tidak dijalankan.
- Query preflight hanya disiapkan sebagai file untuk dijalankan manual oleh administrator.
