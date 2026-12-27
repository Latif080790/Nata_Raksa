# F00–F07 • Inventaris dan Bukti Verifikasi Sprint 0

Pembaruan eksekusi lokal 27 Desember 2026 sesuai penguncian arsitektur `NR-DOC-012`. Kontrak `NR-DOC-009` versi `1.0.0` dipertahankan utuh tanpa perubahan sidik SHA-256 pada `contracts/baseline.json`, didampingi ekstensi `ADR-001` Opsi 1 di `contracts/openapi-v1.1-adr001-extension.yaml`.

| Langkah Pemeriksaan | Status Keluar | Bukti / Cakupan Aktual |
|---|---:|---|
| `node --test tests/foundation.test.mjs` | `0` | 26/26 lulus (`evidence/node.txt`) |
| `python tools/check_contract.py` | `0` | 119 path, 128 operationId, 13 operasi cocok, 7 contoh inline valid (`evidence/contract.txt`) |
| `node tools/preflight.mjs` | `0` | 6/6 berkas fondasi tersedia (`evidence/preflight.txt`) |
| `npm run typecheck && npm run lint && npm run test:unit && npm run build` (`web/`) | `0` | `vue-tsc`, ESLint 9, Vitest (3/3), dan Vite PWA build (`dist/sw.js`) lulus |
| `./vendor/bin/pint --test && php artisan test` (`api/` + PostgreSQL 18.7) | `0` | Pint (46 berkas), `ModuleBoundaryTest` (2/2), dan `Sprint0FoundationIntegrationTest` (8 kelompok mencakup `IT01–IT16`, `U01–U05`, `U07`, `ADR-001`; 10/10 tes, 224+ assertion) lulus |

## Lingkungan Terverifikasi

- **Backend:** PHP 8.5.14, Composer 2.11.4, Laravel 13.49.0, Fortify 1.45.0, Sanctum 4.5.0, Flysystem AWS S3 v3 3.35.3.
- **Database & Storage:** PostgreSQL 18.7 (`postgres:18-alpine`) dengan pemisahan pemilik skema (`nr_owner`) dan peran runtime terbatas tanpa `BYPASSRLS` (`nr_runtime`), RLS aktif pada seluruh 66 tabel (62 tabel baseline `01_schema.sql`/`02_controls.sql` + 4 tabel ekstensi `db/migrations/03_sprint0_foundation.sql`), serta container penyimpanan objek S3 lokal (`adobe/s3mock`).
- **Frontend:** Node.js 24.10.0, Vue 3.5, TypeScript 5.7, Vite 6.4, `vite-plugin-pwa` 0.21, Vitest 3.2, `vue-tsc` 2.2.

## Status Kesiapan Tahap Berikutnya

- **Sprint 0 (`F00–F06` & integrasi otomatis `IT01–IT16`) telah tuntas.**
- **`IT17–IT20`** (pengukuran UAT lapangan 5 Kepala Outlet `NFA01`, uji beban 5.000 tiket/20 sesi `NFA02`, uji perangkat fisik iPhone/Android `NFA04`, dan latihan *Disaster Recovery* `NFB05`) tetap berstatus `B` (*Belum Diuji*) untuk dieksekusi sesuai jadwal pada `Sprint 1` dan `Sprint 4`.
- **`K01–K06` dan `I01–I06`** tetap berada dalam mode *fail-safe* (`0` baris aktif di `nr.setting`) hingga pengesahan resmi manajemen dan klien.
- **Siap melanjutkan ke `Sprint 1` (`Clients`, `Assets`, `Service` lanjutan: 22 kebutuhan P0).**
