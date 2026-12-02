# G3.2.3.3 — Role Membership and Function Exposure Audit

## Hasil

Preflight dan runtime verifier sekarang memeriksa membership `fairshare_app` pada kedua arah, dengan pemeriksaan opsi membership yang mengikuti versi PostgreSQL. Preflight menyediakan inventory routine body-free untuk semua owner pada seluruh schema non-system serta query terpisah untuk definisi routine yang signature-nya dipilih manual.

Status: **READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.** Belum ada hasil katalog Supabase atau tinjauan administrator atas membership dan routine yang terekspos.

## Temuan dan perubahan

- Migration 006 sebelumnya hanya memeriksa membership ketika `fairshare_app` adalah anggota role lain. Gate lokal kini memeriksa membership langsung dan tidak langsung pada kedua arah menggunakan `pg_auth_members`, `pg_has_role(..., 'MEMBER')`, serta `pg_has_role(..., 'USAGE')`. Pada PostgreSQL 16+, gate juga memeriksa `pg_has_role(..., 'SET')`. Jika ditemukan membership, migration berhenti dengan `Preflight BLOCKER` yang meminta review administrator; migration tidak mencabut atau mengubah membership.
- Runtime verifier kini mendeteksi membership keluar dan masuk, menampilkan role langsung dan reachable, serta mencatat opsi `ADMIN`/`INHERIT`/`SET` pada PostgreSQL 16+. Temuan membership adalah FAIL; bukti yang tidak lengkap adalah WARNING. Kedua status menghasilkan exit code nonzero.
- Verifier gagal jika PostgreSQL di bawah versi 15. Dukungan `MAINTAIN` tetap hanya diaktifkan pada PostgreSQL 18+, sedangkan opsi membership hanya dibaca pada PostgreSQL 16+.
- Query preflight menampilkan inventory function/procedure di semua schema non-system tanpa filter owner, termasuk signature, jenis objek, owner, SECURITY DEFINER, `proconfig`/search_path, volatility, language, ACL/PUBLIC EXECUTE, dan EXECUTE efektif untuk `anon`, `authenticated`, `service_role`, serta `fairshare_app`.
- Routine SECURITY DEFINER yang efektif dapat dijalankan oleh `anon` atau `authenticated` ditandai `NEEDS ADMIN REVIEW`. Ini merupakan indikator review, bukan kesimpulan bahwa routine tersebut pasti berbahaya. Review manual perlu mempertimbangkan body, search_path, schema qualification, hak owner, input/parameter, tujuan routine, dan apakah routine memang perlu terekspos melalui RPC/API.
- Query `pg_get_functiondef()` terpisah hanya membaca routine yang signature-nya dipilih dari inventory. Tidak ada routine yang dipanggil atau dieksekusi.

## File berubah

- `database/migrations/006_harden_fairshare_database_security.sql` — gate membership dua arah dan opsi versi terbaru.
- `database/preflight/006_security_preflight.sql` — membership dua arah, opsi PG16+, inventory routine lintas-owner, dan query detail terpisah.
- `scripts/runtime_security_verifier_lib.php` — helper evaluasi versi dan membership.
- `scripts/verify_fairshare_runtime_role.php` — pemeriksaan membership dan versi pada verifier read-only.
- `tests/RuntimeSecurityVerificationTest.php` — simulasi membership, version gates, dan inventory routine.
- `docs/G3_2_3_PREFLIGHT_GUIDE.md`
- `docs/G3_2_3_PREFLIGHT_REPORT_TEMPLATE.md`
- `docs/G3_2_3_IMPLEMENTATION_REPORT.md`
- `docs/G3_2_3_3_ROLE_MEMBERSHIP_AND_FUNCTION_AUDIT_REPORT.md` — laporan ini.

Backup file yang sudah ada sebelum diedit tersimpan di `.local-backup/G3_2_3_3/`.

## Jumlah dan sifat query

`database/preflight/006_security_preflight.sql` memuat 33 statement SELECT/CTE:

- 31 statement dasar kompatibel dengan PostgreSQL 15+.
- Satu statement opsi membership khusus PostgreSQL 16+; jalankan hanya setelah `server_version_num >= 160000`.
- Satu statement `MAINTAIN` khusus PostgreSQL 18+; jalankan hanya setelah `server_version_num >= 180000`.

Pemeriksaan statis terhadap teks SQL mengonfirmasi 33/33 statement diawali `SELECT` atau `WITH`, tanpa statement DDL/DML, transaction control, `CALL`, atau `DO`. Statement bersyarat PostgreSQL 16+ mengakses kolom `inherit_option`/`set_option` hanya setelah versi dikonfirmasi. Query PG15 tidak memuat referensi kolom tersebut ataupun privilege `MAINTAIN`.

## Validasi lokal

PHP CLI 8.2.12:

- Lint verifier, helper, dan tiga test PHP yang diminta: **PASS**.
- `RuntimeSecurityVerificationTest.php`: **34 PASS, 0 FAIL**.
- `GitHubAccountLinkingTest.php`: **51 PASS, 0 FAIL**.
- `WeiContributionEngineTest.php`: **60 PASS, 0 FAIL**.
- `test_smart_assignment_helpers.php`: **11 PASS, 0 FAIL**.
- SQL read-only static check: **33 statement; 0 invalid starts; 0 mutation tokens**.
- `git diff --check`: **PASS** (Git hanya melaporkan peringatan normal konversi line ending LF/CRLF).

Semua tes PHP yang dijalankan menggunakan fixtures lokal; verifier runtime sendiri tidak dijalankan karena membutuhkan koneksi database.

## Belum terverifikasi / tindakan administrator

- Membership aktual `fairshare_app`, role attributes, rantai membership, dan opsi membership hanya dapat dipastikan dari katalog database target.
- Inventory rutin, privilege EXECUTE aktual, serta apakah SECURITY DEFINER yang browser-executable memang dibutuhkan harus ditinjau oleh administrator. Untuk tiap routine yang ditandai, periksa body dan kontrol akses secara manual tanpa membagikan definisi mentah.
- Dampak lintas-schema dan consumer RPC/API eksternal tidak dapat dibuktikan lengkap dari katalog PostgreSQL saja; konfirmasi Dashboard Supabase, pipeline, job runner, extension, dan layanan pemanggil.
- Persetujuan administrator dan hasil preflight Supabase belum tersedia. Temuan SECURITY DEFINER browser-executable yang belum ditinjau atau membership yang ditemukan adalah BLOCKER sebelum migration 006.

## Konfirmasi batasan

- Tidak ada file `.env` yang dibuka, dibaca, dicetak, atau diubah.
- Tidak ada koneksi PostgreSQL/Supabase, query database, request API eksternal, atau eksekusi migration.
- Migration 005 tidak diubah. Migration 006 hanya berubah sebagai source lokal dan tidak dijalankan.
- Tidak ada perubahan database, data, role, privilege, ACL, RLS, policy, formula WEI, integrasi Google, atau integrasi GitHub.
