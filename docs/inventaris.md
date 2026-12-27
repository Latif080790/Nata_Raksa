# F00 • Hasil inventaris awal pada paket 011

Pemeriksaan lokal 27 Desember 2026. Ulangi inventaris saat memindahkan paket ke repositori organisasi. Baca hasil mentah dalam evidence/. Kontrak NR-DOC-009 versi 1.0.0 disalin tanpa perubahan. Sidik SHA-256 tercatat pada contracts/baseline.json.

| Langkah | Status keluar | Bukti | Batas |
|---|---:|---|---|
| node --test tests/foundation.test.mjs | 0 | evidence/node.txt | 26 lulus, transport tiruan |
| python tools/check_contract.py | 0 | evidence/contract.txt | 13 operasi, 7 contoh inline, resolusi rujukan lokal |
| node tools/preflight.mjs | 2 | evidence/preflight.txt | Enam berkas target integrasi belum tersedia |

Node.js 24.24.0, PyYAML 6.0.3 dan jsonschema 4.26.0 digunakan untuk pengujian. PHP, Composer, Docker, klien PostgreSQL dan compiler tsc tidak tersedia pada sesi ini. Tidak ada hasil uji HTTP, pengujian tipe statis, integrasi, E2E maupun pemulihan aktual.

## Kesiapan

- F01 dapat direncanakan dan dimulai di lingkungan pengembangan dengan alat target. Gunakan Laravel 13, PHP 8.4, Vue 3, TypeScript dan Vite sebagai usulan arsitektur, dengan lockfile yang diperiksa. Jangan menimpa web/src/api/.
- F02 tertahan hingga kedua SQL asli NR-DOC-008 tersedia, ditinjau dan F01 siap. Periksa perluasan sesi, kunci permintaan, hubungan privat laporan dengan lampiran serta kebijakan baca khusus tiket.
- F06 perlu keputusan kontrak untuk penemuan kembali foto. CreateTicketInput menerima attachment_ids. Ticket tidak membawa daftar lampiran. Gunakan ID dari upload untuk uji langsung saja. Lihat ADR-001.md.
- K01–K06 dan I01–I06 tetap terbuka. Klaim kesiapan pilot memerlukan bukti tambahan sesuai NR-DOC-005 dan NR-DOC-006.

## Bahan acuan

Rencana Induk dan PDF NR-DOC-003 sampai NR-DOC-010 digunakan untuk menyusun panduan. Hanya YAML yang disertakan ulang untuk pengujian. Berikan bagian PDF yang relevan kepada pengulas internal sesuai kebutuhan. Bahan SQL pendamping dan sumber prototipe sebelumnya tidak ada di lampiran sesi ini.
