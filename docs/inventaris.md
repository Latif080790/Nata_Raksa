# Inventaris dan Bukti Verifikasi Sprint 0 & Sprint 1

Pembaruan eksekusi lokal 27 Desember 2026 sesuai penguncian arsitektur `NR-DOC-012`. Kontrak `NR-DOC-009` versi `1.0.0` dipertahankan utuh tanpa perubahan sidik SHA-256 pada `contracts/baseline.json`, didampingi ekstensi `ADR-001` Opsi 1 di `contracts/openapi-v1.1-adr001-extension.yaml`.

| Langkah Pemeriksaan | Status Keluar | Bukti / Cakupan Aktual |
|---|---:|---|
| `node --test tests/foundation.test.mjs` | `0` | 26/26 lulus (`evidence/node.txt`; berkas `web/src/api/contract.ts` & `client.ts` utuh) |
| `python tools/check_contract.py` | `0` | 119 path, 128 operationId, 13 operasi fondasi cocok, 7 contoh inline valid (`evidence/contract.txt`) |
| `node tools/preflight.mjs` | `0` | 6/6 berkas fondasi tersedia (`evidence/preflight.txt`) |
| `npm run typecheck && npm run lint && npm run test:unit && npm run build` (`web/`) | `0` | `vue-tsc`, ESLint 9, Vitest (`6/6`: `ui.spec.ts` + `sprint1.spec.ts` 37 operasi Tahap 1), dan Vite PWA build (`dist/sw.js`) lulus |
| `./vendor/bin/pint --test && php artisan test` (`api/` + PostgreSQL 18.7) | `0` | Pint (`62` berkas), `ModuleBoundaryTest` (`2/2`), `Stage1DomainPoliciesTest` (`2/2`), `Sprint0FoundationIntegrationTest` (`8/8`), dan `Sprint1OperationsIntegrationTest` (`4/4`) — total **`16/16` tes (`526` assertion)** lulus dengan peran `nr_runtime` (`NOBYPASSRLS`) |

## Cakupan Kebutuhan P0 yang Telah Terverifikasi

1. **Sprint 0 (`F00–F07` — `Identity` 5 P0 + Fondasi `Service`/`Delivery`):**
   - `AKS01–AKS05`, `TIK01`, `INT01` (`ADR-001`), serta `IT01–IT16`, `U01–U05`, `U07`, `T12`.
2. **Sprint 1 (`S1-T01` s.d. `S1-T06` — 22 Kebutuhan P0 & 39 Operasi API Baru):**
   - **`Clients` (`KLI01–KLI03`):** Direktori & verifikasi outlet (`sites`, `createSite`, `verifySite`), kontrak berversi & tanda tangan ganda `OW` + `PK` tanpa menimpa histori maupun hardcode tarif (`contractTerms`, `createTerms`, `signTerms`), serta pesanan insidental non-kontrak (`createOrder`, `acceptOrder`).
   - **`Assets` (`AUD01–AUD05`, `AST01–AST04`):** Survei 4 disiplin MEP/Sipil & rilis independen `TP` (`survey`, `addFinding`, `releaseSurvey`), uji ulang temuan merah tanpa menimpa bukti awal (`retest`, `inspectRetest`), BAST tanda tangan dua pihak (`handover`, `signHandover`), mesin aktivasi `K05` (`startCoverage`: bukti `E01` & `T16` untuk 5 dari 8 outlet siap → mode bertahap `5` aktif, mode serentak `0` aktif, *fail-safe* bila `K05` belum ditetapkan), register & penggantian unit aset ber-QR tanpa mencampur garansi lama (`assetList`, `createAsset`, `scanAsset`, `U06`, `BP-04 Uji 04`), serta jadwal pemeliharaan berkala dan pembukaan tiket korektif terpisah atas temuan kerusakan baru (`schedule`, `confirmSchedule`, `maintenance`, `reviewMaintenance`, `R19`, `BP-07 Uji 07`).
   - **`Service` & `SLA` (`TIK02–TIK05`, `SLA01–SLA05`):** Webhook HMAC WhatsApp Cloud API & karantina pengirim tak dikenal tanpa membocorkan data outlet (`waVerify`, `waReceive`, `pendingMessages`, `verifySender`, `U08`), penggabungan tiket lintas kanal terkonfirmasi `TP` dengan pelestarian `first_report_at` terawal dan seluruh baris `svc.report` (`mergeTickets`, `T13`), pengulangan outbox (`retryMessage`), triase & penutupan (`triage`, `resolveTicket`), pengesahan SLA `K03` dua pihak (`approveSla`), linimasa operasional manusia (`recordTime`, `timeline`), kalkulator gabungan (union) jeda SLA tumpang-tindih satu kali (`pause`, `reviewPause`, `T17`), eskalasi tanpa perluasan batas biaya (`escalate`), dan klaim garansi 30/90 hari pada unit & titik kerja yang sama (`claimWarranty`, `warrantyDecision`).

## Lingkungan Terverifikasi

- **Backend:** PHP 8.5.14, Composer 2.11.4, Laravel 13.49.0, Fortify 1.45.0, Sanctum 4.5.0, Flysystem AWS S3 v3 3.35.3.
- **Database & Storage:** PostgreSQL 18.7 (`postgres:18-alpine`) dengan pemisahan pemilik skema (`nr_owner`) dan peran runtime terbatas tanpa `BYPASSRLS` (`nr_runtime`), RLS aktif & dipaksa (`FORCE ROW LEVEL SECURITY`) pada seluruh **69 tabel** (62 tabel baseline + 4 tabel Sprint 0 + 3 tabel Sprint 1 di `db/migrations/04_sprint1_foundation.sql`), serta container S3 lokal (`adobe/s3mock`).
- **Frontend:** Node.js 24.10.0, Vue 3.5, TypeScript 5.7, Vite 6.4, `vite-plugin-pwa` 0.21, Vitest 3.2, `vue-tsc` 2.2.

## Status Kesiapan Tahap Berikutnya

- **Sprint 0 dan Sprint 1 (total 27 dari 69 kebutuhan P0) telah tuntas dan terverifikasi otomatis.**
- **Siap melanjutkan ke `Tahap 2 / Sprint 2` (`Field`, `Costs`, `Finance`: WO lapangan, PWA Offline IndexedDB, RAB bertingkat, stok/belanja material, dan integrasi dompet deposit atomik `fin.process` — 22 kebutuhan P0).**
