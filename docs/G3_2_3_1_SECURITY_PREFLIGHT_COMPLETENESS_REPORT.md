# G3.2.3.1 — Security Preflight Completeness Report

## Temuan dan remediasi

- Migration 006 sebelumnya hanya mematerialisasi privilege table-level yang efektif bagi `service_role`. PostgreSQL menjelaskan bahwa table-level `REVOKE` juga menghapus privilege kolom terkait. Block `DO $preserve_service_role$` kini memeriksa PUBLIC ACL pada `pg_attribute.attacl`, lalu memberikan privilege yang sama pada kolom yang sama hanya bila privilege tersebut efektif untuk `service_role` sebelum PUBLIC dicabut. Identifier schema, tabel, kolom, dan role di dynamic SQL memakai quoting `%I`; nama privilege berasal dari ACL privilege yang dibatasi ke SELECT/INSERT/UPDATE/REFERENCES.
- Grant option pada privilege kolom hanya dipertahankan bila entry PUBLIC yang sama pada kolom tersebut berstatus grantable. Preservation tidak memberikan table-level grant untuk mengganti column-only grant.
- Preflight kini mengeluarkan ACL per kolom untuk 12 tabel dan 3 analytics views, termasuk ACL scope, grantor, grantee, privilege, grant option, privilege efektif untuk empat role, PUBLIC column grants, serta kandidat preservation `service_role`.
- Migration 006 tidak mencabut ACL sequence existing. Ia hanya mengubah default privilege sequence untuk objek baru yang dibuat `postgres`. Inventaris sequence existing kini mencakup seluruh schema non-system dan effective USAGE/SELECT/UPDATE untuk empat role. Jika output menunjukkan PUBLIC/browser access atau kebutuhan service_role yang belum dipastikan, statusnya BLOCKER sampai administrator menyetujui kebutuhan dan remediasi. Migration tidak ditambah revoke sequence tanpa target akses yang pasti.
- Preflight menyediakan statement `MAINTAIN` terpisah, yang hanya boleh dijalankan setelah versi menunjukkan PostgreSQL 18+. Statement dasar tidak menyebut privilege MAINTAIN dan kompatibel dengan PostgreSQL 15–17.

Rujukan semantik REVOKE: [PostgreSQL 15 REVOKE](https://www.postgresql.org/docs/15/sql-revoke.html) menyatakan table revoke turut mencabut privilege kolom terkait.

## File berubah

- `database/preflight/006_security_preflight.sql`
- `database/migrations/006_harden_fairshare_database_security.sql` (perubahan lokal; migration tidak dijalankan)
- `docs/G3_2_3_PREFLIGHT_GUIDE.md`
- `docs/G3_2_3_PREFLIGHT_REPORT_TEMPLATE.md`
- `docs/G3_2_3_IMPLEMENTATION_REPORT.md`
- `docs/G3_2_3_1_SECURITY_PREFLIGHT_COMPLETENESS_REPORT.md`

Backup sebelum perubahan tersimpan di `.local-backup/G3_2_3_1/` untuk lima file yang telah ada. File laporan ini baru dibuat.

## Statement dan validasi read-only

- Jumlah statement SQL preflight: **29** — 28 statement dasar `SELECT`/`WITH` dan 1 statement bersyarat PostgreSQL 18+ untuk `MAINTAIN`.
- Seluruh statement dirancang sebagai `SELECT` atau `WITH`; tidak ada DDL, DML, transaction-control, pemanggilan fungsi aplikasi, atau perubahan transaction state.
- Query objek/sequence optional menggunakan katalog dan outer join sehingga objek yang hilang atau tidak adanya sequence tidak menyebabkan asumsi keberadaan.
- Statement PostgreSQL 18+ tidak boleh dijalankan pada PostgreSQL 15–17.
- Pemeriksaan sintaks server tidak dilakukan agar tidak menjalankan query. Validasi SQL di sini bersifat statis dan bukan jaminan runtime katalog.

## Objek yang diperiksa

- Database/session identity dan versi PostgreSQL.
- Empat tabel dan constraint/index migration 005 serta prerequisite relasi `tasks`.
- Role, membership, privilege tabel/view, RLS dan policy migration 006.
- ACL kolom 12 tabel + 3 analytics views untuk SELECT/INSERT/UPDATE/REFERENCES, PUBLIC ACL, grantor/grantee, grant option dan efektif role `service_role`, `fairshare_app`, `anon`, `authenticated`.
- Dua function security review, default ACL creator/schema, tiga analytics views, schema/function/extension/scheduler metadata.
- Semua sequence dalam schema non-system: owner, ACL grantor/grantee, USAGE/SELECT/UPDATE, grant option, dan effective privilege untuk empat role.
- `MAINTAIN` efektif pada objek target hanya pada PostgreSQL 18+.

## Hasil pengujian

| Pemeriksaan | Hasil |
|---|---|
| Statis semua statement read-only dan hitung statement | PASS — 29 statement; seluruhnya SELECT/WITH; 28 dasar + 1 bersyarat PG18+ |
| PHP lint file test relevan | PASS — ketiga file test tanpa syntax error; tidak ada file PHP runtime yang diubah |
| `GitHubAccountLinkingTest.php` | PASS — 51 lulus, 0 gagal |
| `WeiContributionEngineTest.php` | PASS — 60 lulus, 0 gagal |
| `test_smart_assignment_helpers.php` | PASS — 11 lulus, 0 gagal |
| `git diff --check` | PASS — tidak ada whitespace error; Git menampilkan peringatan normal LF-to-CRLF pada file workspace lain yang sudah berubah |

## Blocker tersisa / belum diverifikasi

- Tidak ada output Supabase. Belum diketahui apakah column PUBLIC ACL yang perlu dipreservasi ada pada project, apakah sequence existing memiliki ACL PUBLIC/browser, atau hak apa yang diperlukan consumer sequence. Evaluasi hasil manual dan tandai ACL existing yang efeknya belum disetujui sebagai BLOCKER.
- Belum diverifikasi server-side bahwa migration SQL valid pada database target; tidak ada SQL dijalankan sesuai batasan.
- Belum ditinjau konsumen eksternal/lintas-schema dan persetujuan administrator yang diperlukan oleh paket G3.2.3.

## Konfirmasi batasan

- Tidak ada file `.env` yang dibuka, dibaca, dicetak, atau diubah.
- Tidak ada koneksi PostgreSQL/Supabase dan tidak ada query database dijalankan.
- Migration 005/006 tidak dijalankan. Perubahan migration 006 hanya berada pada file lokal repository.
- Tidak ada database, data, role, ACL, RLS, policy, formula WEI, integrasi Google, atau source runtime yang diubah.
- Unit test yang diminta dijalankan secara lokal tanpa koneksi database/API. GitHub test menggunakan stubs/fakes.

## Status akhir

**READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.**
