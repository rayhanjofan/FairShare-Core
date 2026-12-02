# G3.2.3 — Template Laporan Preflight Database

> Isi hasil setelah administrator menjalankan query SELECT-only secara manual. Jangan menempelkan password, token, connection string, `.env`, atau function definition mentah.

## Identitas audit

| Field | Nilai |
|---|---|
| Waktu audit (UTC) | `NOT VERIFIED` |
| Administrator / reviewer | `NOT VERIFIED` |
| Project reference (tersamarkan) | `[redacted]` |
| Nama database | `[redacted / minimum needed]` |
| Session `current_user` | `NOT VERIFIED` |
| `session_user` | `NOT VERIFIED` |
| `transaction_read_only` | `NOT VERIFIED` |

## Versi PostgreSQL

| Pemeriksaan | Status | Hasil / catatan |
|---|---|---|
| Versi PostgreSQL dan server version number | NOT VERIFIED | |
| PostgreSQL 15 atau lebih baru | NOT VERIFIED | |
| PostgreSQL 18+ `MAINTAIN` statement dijalankan hanya bila sesuai versi | NOT VERIFIED | Lewati pada versi 15–17 |
| Role sesi memiliki kewenangan sesuai migration 006 | NOT VERIFIED | |

## Status migration 005

| Pemeriksaan | Status | Hasil / catatan |
|---|---|---|
| `github_user_accounts` — keberadaan, kind, owner | NOT VERIFIED | |
| `github_app_installations` — keberadaan, kind, owner | NOT VERIFIED | |
| `github_repositories` — keberadaan, kind, owner | NOT VERIFIED | |
| `github_sync_state` — keberadaan, kind, owner | NOT VERIFIED | |
| Kolom wajib keempat tabel | NOT VERIFIED | |
| PK/UNIQUE/FK/CHECK constraints dan validitas | NOT VERIFIED | |
| Index migration 005 dan validitas | NOT VERIFIED | |
| `tasks(id, task_type)` unique prerequisite | NOT VERIFIED | |
| FK repository dan `task_type='github'` | NOT VERIFIED | |
| Migration history mechanism | NOT VERIFIED | |
| Kesimpulan penerapan penuh migration 005 | NOT VERIFIED | Objek yang ada tidak membuktikan semua statement migration berhasil.

## `fairshare_app` role status

| Pemeriksaan | Status | Hasil / catatan |
|---|---|---|
| Role ada dan `rolcanlogin` | NOT VERIFIED | |
| `rolsuper`, `rolcreatedb`, `rolcreaterole`, `rolreplication`, `rolbypassrls` | NOT VERIFIED | |
| `rolinherit` | NOT VERIFIED | |
| Membership langsung/tidak langsung, `fairshare_app` menjadi anggota role lain | NOT VERIFIED | Catat arah, role, INHERIT/SET/ADMIN options jika tersedia. |
| Role lain menjadi anggota `fairshare_app` | NOT VERIFIED | Setiap arah membership memerlukan review administrator. |
| PostgreSQL 16+ membership `inherit_option` / `set_option` | NOT VERIFIED | Lewati query khusus pada PostgreSQL 15. |
| `service_role` tidak menjadi anggota role terdampak | NOT VERIFIED | |
| CONNECT database | NOT VERIFIED | |
| USAGE schema `public` | NOT VERIFIED | |

### Browser-to-service_role isolation

| Browser role | Browser role exists | service_role exists | MEMBER (direct/indirect) | USAGE | SET (PG16+) | Direct membership details | Status |
|---|---|---|---|---|---|---|---|
| `anon` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / BLOCKER / NOT VERIFIED |
| `authenticated` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / BLOCKER / NOT VERIFIED |

`MEMBER` atau akses `USAGE`/`SET` browser ke `service_role` adalah BLOCKER. Role yang hilang/tidak terlihat adalah NOT VERIFIED. Bedakan hasil ini dari pemeriksaan arah `service_role` menjadi anggota browser role.

## Grant matrix

Status berikut adalah **baseline sebelum migration 006**. Isi ringkasan grant efektif dari query; bandingkan target final dengan matrix pada [panduan preflight](G3_2_3_PREFLIGHT_GUIDE.md#5-cara-membandingkan-hasil-dengan-target-migration-006).

| Role | Objek (satu baris per target) | SELECT | INSERT | UPDATE | DELETE | TRUNCATE | REFERENCES | TRIGGER | Status/catatan |
|---|---|---|---|---|---|---|---|---|---|
| `fairshare_app` / `anon` / `authenticated` / `service_role` | `[public.<object>]` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | Tambahkan baris untuk setiap role dan objek.

### Browser runtime verification

| Browser role | Target objek | Hak tabel/view SELECT/INSERT/UPDATE/DELETE/TRUNCATE/REFERENCES/TRIGGER | Hak kolom SELECT/INSERT/UPDATE/REFERENCES | Objek hilang / tidak terverifikasi | Status |
|---|---|---|---|---|---|
| `anon` | 12 tabel + 3 analytics views | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |
| `authenticated` | 12 tabel + 3 analytics views | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |

Verifier memakai privilege efektif PostgreSQL sehingga privilege yang berasal dari PUBLIC ikut terdeteksi. WARNING/FAIL membuat exit code nonzero.

## Column-level ACL review

Catat hasil query detail untuk 12 tabel dan 3 analytics views. PUBLIC column grants yang efektif untuk `service_role` dicabut oleh table-level `REVOKE` migration 006, lalu harus dipertahankan pada kolom yang sama oleh preservation block.

| Objek | Kolom | Privilege | ACL scope/grantor/grantee | Grant option | Efektif service_role | Preservation candidate | Status / bukti |
|---|---|---|---|---|---|---|---|
| `[public.<object>]` | `[column]` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |

| Pemeriksaan preservation | Status | Catatan |
|---|---|---|
| Hak PUBLIC column-only efektif service_role dipetakan | NOT VERIFIED | |
| Hak dipertahankan pada kolom dan privilege yang sama | NOT VERIFIED | |
| Grant option hanya dipertahankan bila PUBLIC memberi option pada privilege yang sama | NOT VERIFIED | |
| Ada hak yang tidak dapat dipastikan / tidak tercakup | NOT VERIFIED | Jika ya: BLOCKER sebelum migration 006 |

## RLS dan policy matrix

| Tabel | Ada | RLS | FORCE RLS | Nama policy | Permissive | Command | Roles | USING | WITH CHECK | Status |
|---|---|---|---|---|---|---|---|---|---|---|
| Setiap tabel target migration 006 | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| Tabel public lain dari supplemental inventory | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |

### Bentuk policy migration 006

Policy `fairshare_app_backend_full_access` valid hanya bila PERMISSIVE, FOR ALL, target roles tepat `fairshare_app`, USING=`true`, dan WITH CHECK=`true`. Policy restrictive bernama sama berstatus BLOCKER. Policy RESTRICTIVE lain yang berlaku untuk `fairshare_app` wajib ditinjau administrator; migration tidak menghapus atau mengubah policy tersebut.

| Objek | Ada | Permissive | Target roles tepat | Command ALL | USING true | WITH CHECK true | Policy restrictive lain berlaku | Status |
|---|---|---|---|---|---|---|---|---|
| Setiap dari 12 tabel target | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |

RLS aktif tidak berarti data otomatis aman. Catat ACL, owner, membership dan policy bersama-sama.

## Function security review

### Broad routine inventory (semua owner, schema non-system)

| Signature | Kind | Owner | SECURITY DEFINER | `proconfig` / `search_path` | Volatility / language | PUBLIC EXECUTE | EXECUTE anon | EXECUTE authenticated | EXECUTE service_role | EXECUTE fairshare_app | Browser SECURITY DEFINER review | Status |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| `[schema.routine(args)]` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / NEEDS ADMIN REVIEW / NOT VERIFIED | |

Untuk setiap routine SECURITY DEFINER yang executable oleh `anon` atau `authenticated`, catat tinjauan administrator terhadap body, search_path, schema qualification, hak owner, input/parameter, dan kebutuhan RPC/API. `NEEDS ADMIN REVIEW` adalah indikator pemeriksaan, bukan temuan otomatis bahwa routine berbahaya. Inventory umum tidak memuat body; definisi hanya dibaca melalui query detail untuk signature yang dipilih.

| Signature | Ada | Owner | SECURITY DEFINER | `search_path` / `proconfig` | Volatility / language | ACL dan EXECUTE efektif | Status |
|---|---|---|---|---|---|---|---|
| `public.fn_task_progress(uuid)` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| `public.fn_group_wei_summary(uuid)` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |

### Review manual `fn_task_progress(uuid)`

- Search path eksplisit dan aman: `NOT VERIFIED`
- Referensi object menggunakan schema yang jelas: `NOT VERIFIED`
- Dynamic SQL / side effect / input handling ditinjau: `NOT VERIFIED`
- Akses data dibatasi sesuai kebutuhan: `NOT VERIFIED`
- Function definition mentah tidak disertakan: `PASS / WARNING`

## Default ACL review

| Creator | Scope | Object type | Grantor | Grantee | Privilege | Grantable | Status / catatan |
|---|---|---|---|---|---|---|---|
| `postgres` | Global | Tables / sequences / functions | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| `postgres` | `public` | Tables / sequences / functions | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| Creator/schema lain | Lintas-schema | Tables / sequences / functions | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |

| Scope preservation `service_role` | PUBLIC privilege | PUBLIC grant option | Efektif sebelum REVOKE | Dipertahankan identik | Status / dependency review |
|---|---|---|---|---|---|
| Table/view ACL | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |
| Function EXECUTE | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |
| Global default function ACL | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |
| Schema `public` default TABLES / SEQUENCES / FUNCTIONS | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | PASS / WARNING / BLOCKER / NOT VERIFIED |

`pg_default_acl` hanya menyimpan perubahan dari default bawaan PostgreSQL. Default ACL sequence migration 006 berlaku untuk sequence baru milik creator `postgres`, bukan sequence existing.

## Existing sequence ACL review

| Schema.sequence | Owner | ACL grantor/grantee/privilege | Grant option | Role | USAGE | SELECT | UPDATE | Status / kebutuhan consumer |
|---|---|---|---|---|---|---|---|---|
| `[sequence]` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | `service_role` / `anon` / `authenticated` / `fairshare_app` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED |

| Keputusan existing sequence | Status | Administrator / catatan |
|---|---|---|
| PUBLIC/browser ACL sequence existing telah dinilai | NOT VERIFIED | |
| Dampak perubahan 006 pada sequence existing | PASS / WARNING / BLOCKER / NOT VERIFIED | 006 mengubah default untuk sequence baru, bukan ACL existing |
| Akses service_role yang dibutuhkan dipastikan | NOT VERIFIED | |
| Remediasi tambahan diperlukan sebelum migration 006 | NOT VERIFIED | Jangan menebak target ACL; persetujuan administrator diperlukan |

Default ACL custom yang tidak memiliki baris tidak membuktikan tidak ada built-in `PUBLIC EXECUTE`. Migration 006 mencabut default `PUBLIC EXECUTE` secara global untuk function baru yang dibuat `postgres` pada semua schema.

| Persetujuan global `PUBLIC EXECUTE` administrator | Status | Reviewer / waktu / catatan |
|---|---|---|
| Inventaris seluruh schema dan consumer selesai | NOT VERIFIED | |
| Dampak Supabase-managed, extension, job, RPC/Data API, pipeline, dan external consumer ditinjau | NOT VERIFIED | |
| Perubahan default global disetujui atau migration ditunda | NOT VERIFIED | |

## Analytics view review

| View | Ada | Jenis | Owner | `reloptions` / `security_invoker` | Definisi ditinjau | SELECT efektif role | Status |
|---|---|---|---|---|---|---|---|
| `v_class_overview` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| `v_task_activity_summary` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |
| `v_team_contribution_summary` | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | NOT VERIFIED | |

## Cross-schema consumer review

| Area | Status | Reviewer / bukti / catatan |
|---|---|---|
| Schema non-system terinventarisasi | NOT VERIFIED | |
| Function milik `postgres` dan EXECUTE efektif ditinjau | NOT VERIFIED | |
| Extension terpasang ditinjau | NOT VERIFIED | |
| `pg_cron` / scheduler katalog opsional diperiksa | NOT VERIFIED | |
| Supabase Dashboard / Data API / RPC / Edge Functions / jobs ditinjau | NOT VERIFIED | |
| Deployment pipeline dan consumer eksternal dikonfirmasi dengan owner | NOT VERIFIED | |
| Batasan: audit katalog tidak menemukan seluruh caller | WARNING | |

## Persetujuan administrator

| Keputusan | Status | Nama / waktu / catatan |
|---|---|---|
| Risiko baseline browser grants diterima dan consumer ditangani | NOT VERIFIED | |
| Effective access `service_role` dipertahankan sesuai kebutuhan | NOT VERIFIED | |
| Dampak global default function ACL disetujui secara eksplisit | NOT VERIFIED | |
| Migration 005 status dan prasyarat dikonfirmasi | NOT VERIFIED | |
| Migration 006 boleh dipertimbangkan untuk review deploy terpisah | NOT VERIFIED | |

## Keputusan akhir preflight

- **Status:** `NOT VERIFIED`
- **Blocker terbuka:** `NOT VERIFIED`
- **Warning terbuka:** `NOT VERIFIED`
- **Langkah selanjutnya dan owner:** `NOT VERIFIED`

Status ini bukan persetujuan penerapan migration. Keputusan fase lokal: **READY FOR MANUAL READ-ONLY PREFLIGHT — NOT READY TO DEPLOY.**
