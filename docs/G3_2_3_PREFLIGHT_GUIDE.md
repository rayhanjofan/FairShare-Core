# G3.2.3 — Panduan Preflight Keamanan Database

## 1. Tujuan

Panduan ini membantu administrator mengambil baseline READ-ONLY sebelum mempertimbangkan migration `005_github_app_integration.sql` dan `006_harden_fairshare_database_security.sql`. Query berada di [006_security_preflight.sql](../database/preflight/006_security_preflight.sql) dan membaca identitas, katalog, ACL, policy, definisi view, serta definisi dua fungsi yang diminta.

Preflight ini bukan persetujuan deploy dan tidak membuktikan semua consumer telah ditemukan. Pemeriksaan manual consumer lintas-schema di Supabase dan layanan eksternal tetap diperlukan.

## 2. Prasyarat

- Minta administrator database yang berwenang menjalankan pemeriksaan pada project dan database yang benar.
- Tentukan apakah migration 005 sudah diterapkan melalui mekanisme migration history tim, jika mekanisme tersebut tersedia.
- Simpan hasil hanya di lokasi review administrator dengan akses terbatas. Jangan menyertakan password, token, nilai `.env`, atau function definition mentah di laporan umum.
- Sediakan waktu untuk memeriksa semua schema, extension, jobs, consumer Data API/RPC, dan proses deployment yang membuat fungsi sebagai role `postgres`.

Query file ini hanya `SELECT`/`WITH` atas katalog PostgreSQL. Tidak ada statement DDL/DML, transaction-control, atau pemanggilan fungsi aplikasi. Nilai `transaction_read_only` pada bagian 1 hanya melaporkan status sesi saat itu; file tidak mengubah mode sesi. Ada 30 statement: 29 statement dasar yang kompatibel dengan PostgreSQL 15+ dan 1 statement `MAINTAIN` tambahan yang hanya dijalankan pada PostgreSQL 18+.

## 3. Membuka Supabase SQL Editor

1. Masuk ke Supabase Dashboard dan pilih project yang sedang diaudit.
2. Buka **SQL Editor**, lalu pilih **New Query**.
3. Pastikan project dan database target benar sebelum menjalankan query.

Dokumentasi Supabase menjelaskan SQL Editor sebagai tempat menjalankan query melalui Dashboard, termasuk alur **SQL Editor → New Query** ([Database overview](https://supabase.com/docs/guides/database/overview), [Database functions](https://supabase.com/docs/guides/database/functions)).

## 4. Urutan menjalankan query

Buka file `database/preflight/006_security_preflight.sql` dari workspace. Salin satu statement `SELECT` yang berada di bawah judul bagian, termasuk seluruh CTE bila ada, ke SQL Editor lalu jalankan. Simpan setiap hasil dengan nomor bagian dan waktu pengambilan. Jangan menyalin atau menjalankan migration 005/006 untuk pekerjaan preflight ini.

Jalankan berurutan:

1. **Database Identity dan Version** — catat identitas database/sesi, versi, status read-only sesi, versi minimal PostgreSQL 15, atribut role saat ini, dan apakah role saat ini tampak berwenang mengelola objek milik `postgres`.
2. **Status Migration 005** — jalankan setiap subquery 2a–2h. Cocokkan empat tabel, seluruh kolom, constraints, index, composite unique key `tasks(id, task_type)`, serta constraint relasi `github_repositories` dengan `task_type='github'`.
3. **Role `fairshare_app`** — periksa keberadaan role, atribut, `CONNECT`, `public.USAGE`, membership langsung dan rantai membership. Rantai menunjukkan reachability membership, bukan otomatis privilege inheritance; evaluasi `rolinherit` dan aturan versi server. Subquery membership `service_role` menunjukkan apakah role tersebut menjadi anggota `anon`, `authenticated`, atau `fairshare_app`.
4. **Effective Privileges** — catat hasil ownership/relation-kind dan matrix hak efektif per role, objek, dan privilege. Jalankan detail ACL kolom. Jika versi server 18 atau lebih baru, jalankan statement `MAINTAIN` bersyarat; lewati pada PostgreSQL 15–17.
5. **RLS dan Policy** — simpan flags RLS/force, permissive/restrictive, roles, command, USING, dan WITH CHECK untuk seluruh target migration 006. Jalankan validasi bentuk policy migration 006; policy bernama sama tetapi `RESTRICTIVE` bukan policy yang valid. Catat restrictive policy lain yang berlaku bagi `fairshare_app` sebagai BLOCKER hingga ditinjau administrator. Query tambahan menginventarisasi semua table-like relation di schema `public`.
6. **Function Security** — periksa signature, owner, `SECURITY DEFINER`, `proconfig`/`search_path`, volatility, language, ACL, dan EXECUTE efektif. Query pertama mengambil definisi fungsi; lihat peringatan khusus di bawah.
7. **Default Privileges dan Existing Sequence ACL** — periksa seluruh baris custom default ACL dan matriks scope global/schema `public` untuk creator `postgres`, mencakup tabel, sequence, dan function. Jalankan inventaris ACL sequence existing pada semua schema non-system.
8. **Analytics Views** — periksa keberadaan, jenis, owner, `reloptions`, definisi, `security_invoker`, dan SELECT efektif pada tiga view.
9. **Potensi Dampak Lintas-Schema** — periksa schema non-system, function milik `postgres`, privilege EXECUTE efektif, extension, dan keberadaan katalog scheduler opsional.

Jalankan satu statement per eksekusi supaya setiap result set dapat dicatat dengan jelas. Bila SQL Editor menolak akses katalog atau query, hentikan bagian tersebut dan tandai `NOT VERIFIED`; jangan mengganti query dengan statement yang mengubah database.

### Pembacaan status migration 005

Migration 005 membuat `github_user_accounts`, `github_app_installations`, `github_repositories`, dan `github_sync_state`. Bila query 2a menunjukkan objek hilang, migration 005 belum terbukti terpasang. Migration 006 mensyaratkan keempat tabel tersebut. Keberadaan objek yang sesuai saja tidak membuktikan tanpa keraguan bahwa seluruh migration berhasil diterapkan.

Migration 005 juga membutuhkan kolom `public.tasks(id, task_type)`, unique key ekuivalen pada pasangan kolom tersebut, foreign key gabungan dari `github_repositories(task_id, task_type)`, serta check bahwa `task_type='github'`. Query 2f menyalin kriteria pemeriksaan unique index dari migration 005.

Query index membandingkan index bernama `idx_github_user_accounts_active`, `idx_github_app_installations_status`, `idx_github_repositories_installation_status`, `idx_github_sync_retry`, dan `idx_github_sync_lock_expiry`, selain menginventarisasi index PK/UNIQUE yang ikut dibuat constraint.

Migration source tidak menetapkan nama migration-history table. Query 2h menginventarisasi relation non-system tanpa mengasumsikan nama; administrator/deployer harus mengidentifikasi mekanisme history dan memeriksa status migration menggunakan schema yang benar. Jika mekanisme tidak tersedia/teridentifikasi, statusnya `NOT VERIFIED`. Keberadaan objek yang sesuai saja tidak membuktikan seluruh migration berhasil diterapkan.

## 5. Cara membandingkan hasil dengan target migration 006

Migration 006 menargetkan objek berikut di schema `public`:

- Tabel: `users`, `groups`, `group_members`, `tasks`, `telemetry_logs`, `notifications`, `otp_codes`, `user_integrations`, `github_user_accounts`, `github_app_installations`, `github_repositories`, `github_sync_state`.
- View: `v_class_overview`, `v_task_activity_summary`, `v_team_contribution_summary`.
- Fungsi: `fn_group_wei_summary(uuid)` dan `fn_task_progress(uuid)`.

Target ACL tabel untuk `fairshare_app` pada migration 006:

| Objek | SELECT | INSERT | UPDATE | DELETE | Catatan |
|---|---:|---:|---:|---:|---|
| `users` | Ya | Ya | Ya | Tidak | |
| `groups` | Ya | Ya | Tidak | Tidak | |
| `group_members`, `tasks`, `telemetry_logs` | Ya | Ya | Ya | Ya | |
| `notifications`, `otp_codes` | Ya | Ya | Ya | Tidak | |
| `user_integrations` | Ya | Ya | Ya | Ya | |
| `github_user_accounts` | Ya | Ya | Ya | Tidak | Account-linking saat ini |
| `github_app_installations`, `github_repositories`, `github_sync_state` | Tidak | Tidak | Tidak | Tidak | Belum digunakan PHP; tidak diberi table ACL |
| Tiga analytics view | SELECT saja | — | — | — | View harus `security_invoker=true` |

`fairshare_app` juga ditargetkan memiliki `CONNECT` dan `USAGE` pada schema `public`, tanpa membership role, `LOGIN=true`, serta `SUPERUSER`, `CREATEDB`, `CREATEROLE`, `REPLICATION`, dan `BYPASSRLS` bernilai false. Migration menyalakan RLS pada 12 tabel dan membuat policy backend `fairshare_app_backend_full_access` dengan `USING (true)` serta `WITH CHECK (true)`; policy ini tidak menggantikan authorization aplikasi.

Migration mencabut ACL table/view dari `PUBLIC`, `anon`, dan `authenticated`, lalu memberikan EXECUTE dua fungsi hanya kepada `fairshare_app`. Ia mempertahankan effective privilege `service_role` yang sudah ada. Matrix yang diambil sebelum migration adalah baseline saat ini; perbedaan ACL browser saat ini tidak otomatis berarti migration gagal, tetapi semua consumer yang terdampak harus diidentifikasi.

### ACL kolom dan sequence

Statement ACL kolom menampilkan grant dari `pg_attribute.attacl` dan table/view ACL, grantor, grantee, privilege, serta grant option. `service_role_public_column_preservation_candidate=true` menandai hak kolom dari PUBLIC yang efektif bagi `service_role` dan akan terpengaruh oleh table-level REVOKE. Migration 006 lokal mempertahankan privilege yang sama pada kolom yang sama sebelum REVOKE; grant option hanya ikut dipertahankan bila ACL PUBLIC kolom itu memang grantable. Pastikan source migration yang akan direview memuat preservation ini. Kandidat yang tidak dapat dipastikan atau tidak tercakup berstatus **BLOCKER**.

Inventaris sequence melaporkan ACL eksplisit dan privilege efektif untuk `service_role`, `anon`, `authenticated`, serta `fairshare_app`. Migration 006 hanya mengubah default privilege sequence untuk objek baru yang dibuat `postgres`; `ALTER DEFAULT PRIVILEGES` tidak mengubah ACL sequence yang sudah ada. Karena migration tidak menetapkan target ACL sequence existing, sequence existing dengan akses PUBLIC/browser atau kebutuhan service_role yang belum dipastikan adalah **BLOCKER** sampai administrator memutuskan kebutuhan consumer dan remediasi lokal yang tepat. Jangan menganggap perubahan default ACL sebagai perbaikan untuk sequence existing.

Statement PostgreSQL 18+ menggunakan `has_table_privilege(..., 'MAINTAIN')`, sesuai perlakuan khusus migration 006. Jangan jalankan statement tersebut bila `server_version_num` di bawah `180000`.

### Runtime role verifier

Setelah preflight dan persetujuan administrator, `scripts/verify_fairshare_runtime_role.php` dapat dijalankan secara terpisah untuk memeriksa role koneksi aplikasi. Verifier memeriksa `anon` dan `authenticated` terhadap semua 12 tabel dan 3 analytics views, semua tujuh privilege relasi, serta SELECT/INSERT/UPDATE/REFERENCES tingkat kolom. Ia juga memvalidasi bentuk tepat policy PERMISSIVE dan memberi WARNING/blocker untuk restrictive policy lain yang berlaku. Pemeriksaan privilege efektif PostgreSQL mencakup grant dari PUBLIC. Pada PostgreSQL 18+, verifier menambah pemeriksaan MAINTAIN; versi 15–17 melewatinya. Objek hilang adalah FAIL; privilege yang tidak terverifikasi adalah WARNING. Kedua status menghasilkan exit code nonzero. Jalankan verifier hanya pada sesi yang diotorisasi karena ia membuat koneksi baca-saja.

### Grant option dan dependent grants

Migration 006 mematerialisasi privilege PUBLIC yang efektif bagi `service_role` dengan grant option yang sama untuk table/view, function EXECUTE, default function ACL global, dan default ACL schema `public` untuk tables/sequences/functions. Grant column-only tetap diberikan hanya pada kolom yang sama. ACL browser/PUBLIC tetap dicabut sesuai tujuan migration.

Pencabutan tidak memakai `CASCADE`. PostgreSQL dapat menolak REVOKE bila ada dependent privilege grant yang berasal dari grant option tersebut; transaction migration akan gagal dan rollback, sehingga dependent grant tidak dihapus otomatis. Perlakukan kegagalan itu sebagai **BLOCKER**: administrator perlu meninjau grant chain dan menyetujui langkah terpisah sebelum mencoba ulang. Jangan menambahkan `CASCADE` untuk melewati blocker.

## 6. PASS, WARNING, BLOCKER, NOT VERIFIED

- **PASS** — query selesai; target migration, hak efektif, preservation privilege/grant option `service_role`, policy PERMISSIVE yang tepat, restrictive policy, dan sequence ACL ditinjau; tidak ada perubahan yang belum disetujui.
- **WARNING** — delta baseline dipahami dan disetujui atau risiko residual memiliki owner/tindak lanjut. PUBLIC/browser ACL pada sequence existing tetap memerlukan keputusan eksplisit karena migration 006 tidak mengubahnya.
- **BLOCKER** — syarat migration tidak terpenuhi atau dampak keamanan belum disetujui. Termasuk grant option service_role yang tidak terbukti dipertahankan, dependency grant yang membuat REVOKE gagal, policy target hilang/salah termasuk RESTRICTIVE bernama sama, restrictive policy lain untuk `fairshare_app` yang belum ditinjau, ACL sequence existing yang belum diputuskan, versi di bawah PostgreSQL 15, role berisiko, prasyarat migration 005, dan dampak default ACL global yang belum disetujui. Selesaikan blocker sebelum migration 006.
- **NOT VERIFIED** — query tidak dapat dijalankan, objek/role tidak terlihat oleh sesi, history tidak tersedia, atau consumer/efek ACL tidak dapat dipastikan. Jangan ubah status ini menjadi PASS berdasarkan asumsi.

Catatan interpretasi:

- Hak browser yang masih ada pada baseline ditampilkan sebagai risiko/perubahan yang direncanakan, bukan kondisi final target 006.
- `RLS=true` sendiri tidak membuktikan data aman. Evaluasi table/view privilege, policy, role membership, dan owner secara bersamaan.
- View dengan `security_invoker=false` sebelum migration adalah delta yang direncanakan bila objek berupa regular view dan owner sesuai; setelah migration, targetnya `true`.
- Migration 006 berhenti bila mendapati global custom table/sequence ACL tertentu atau direct global ACL browser/backend untuk function. Catat grantor/grantee/privilege dan minta penilaian administrator sebelum mempertimbangkan tindak lanjut.
- Tidak adanya baris custom pada `pg_default_acl` **tidak** berarti PostgreSQL tidak memberi default `PUBLIC EXECUTE` kepada function baru. Perubahan `ALTER DEFAULT PRIVILEGES FOR ROLE postgres REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC` bersifat global untuk function baru yang dibuat role `postgres` pada seluruh schema dalam database. Dapatkan inventaris dan persetujuan administrator untuk consumer lintas-schema sebelum migration 006 dipertimbangkan.

## 7. Function review dan batas akses output

Query fungsi tidak memanggil `fn_task_progress(uuid)` ataupun `fn_group_wei_summary(uuid)`. `pg_get_functiondef()` hanya membaca definisi. Jalankan bagian ini hanya dalam sesi review DBA yang dibatasi, karena definisi function dapat saja mengandung literal sensitif.

Untuk `fn_task_progress(uuid)`, administrator perlu membaca dan menilai secara manual:

1. Apakah `SECURITY DEFINER` aktif. Jika aktif, pastikan elevation memang disengaja dan owner tidak memiliki privilege berlebihan.
2. Apakah `search_path` eksplisit dan dibatasi pada schema tepercaya; periksa `pg_temp` bila digunakan.
3. Apakah semua tabel/function/type direferensikan dengan schema yang jelas dan tidak ada dynamic SQL yang tidak aman.
4. Apakah filter data membatasi akses sesuai argumen dan kebutuhan pemanggil; periksa efek samping dan akses di luar grup yang dimaksud.
5. Apakah ACL efektif EXECUTE untuk `fairshare_app`, `anon`, `authenticated`, dan `service_role` sesuai consumer yang disetujui.

Query katalog tidak dapat membuktikan seluruh semantik pembatasan data secara otomatis. Catat kesimpulan manual dan jangan menyalin definisi mentah ke template laporan.

## 8. Menyimpan hasil tanpa secret

- Simpan output katalog pada workspace review internal dengan project reference disamarkan, akses terbatas, dan masa retensi sesuai kebijakan administrator.
- Isi report template dengan status, ringkasan, object names, dan temuan yang sudah ditinjau.
- Jangan menaruh password, token, isi `.env`, connection string, atau function definition mentah pada laporan, tiket, chat, atau commit.
- Bila function definition mengandung secret, jangan salin definisinya. Catat bahwa temuan ditemukan dan lakukan secret remediation melalui prosedur organisasi.
- Redaksi alamat/IP, identitas pengguna, atau detail operasional lain sebelum hasil dibagikan di luar tim DBA.

## 9. Persetujuan administrator yang diperlukan

Sebelum mempertimbangkan migration 006, administrator perlu mencatat persetujuan untuk:

- dampak global pencabutan default `PUBLIC EXECUTE` pada function baru yang dibuat oleh `postgres`, termasuk Supabase-managed, extension, job, RPC/Data API, deployment/migration, dan consumer eksternal;
- dampak penghapusan table/view ACL `PUBLIC`, `anon`, dan `authenticated` pada semua consumer saat ini;
- baseline dan target ACL `service_role`, termasuk hak yang sebelumnya berasal dari `PUBLIC`;
- preservation hak column-only `service_role` pada kolom yang sama, termasuk grant option yang memang diberikan PUBLIC, serta kebutuhan semua sequence existing;
- grant option table/view, function, global default function, dan schema default ACL yang dipertahankan sama persis untuk `service_role`; tinjau dependent grant chain karena REVOKE berjalan tanpa CASCADE;
- bentuk policy `fairshare_app_backend_full_access` yang harus PERMISSIVE serta semua restrictive policy yang berlaku bagi `fairshare_app`;
- owner objek `postgres`, syarat role `fairshare_app`, versi server, status migration 005, policy/RLS, dan security option view;
- ketidakpastian scheduler dan consumer yang tidak tampak melalui katalog PostgreSQL.

Daftar fungsi dari katalog bukan inventaris lengkap caller. Konfirmasi juga di Supabase Dashboard (Database/Integrations, scheduled triggers, Edge Functions, Data API/API settings dan logs sesuai konfigurasi project), deployment pipeline, job runner, extension, serta layanan eksternal/pemilik aplikasi. Jangan mengeksekusi job atau function sebagai bagian dari preflight.

## 10. Batasan preflight

Query tidak mengubah database dan tidak menggantikan audit manual semua consumer lintas-schema. Hasil yang lengkap pun hanya mendukung keputusan review administrator; hasil tersebut bukan izin untuk menerapkan migration. Keputusan akhir pada fase ini tetap **READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY**.
