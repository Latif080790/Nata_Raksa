# Instruksi siap salin

## Sesi pertama | F00

Baca AGENTS.md, README.md dan F00 di docs/tugas.md. Kerjakan inventaris saja. Jalankan node --test tests/foundation.test.mjs, python tools/check_contract.py dan node tools/preflight.mjs. Catat versi runtime, status keluar dan berkas yang hilang. Cocokkan 13 operasi dengan YAML dan catat masalah pencarian lampiran setelah muat ulang. Tulis hanya docs/inventaris.md. Jangan membuat backend, mengubah kontrak, mengunduh rahasia atau menjalankan migrasi. Akhiri dengan keputusan terpisah untuk F01 dan F02 beserta bukti.

## Perencanaan satu perubahan | ganti bagian dalam kurung siku

Ambil kartu [ID] dan baris [ID uji] dari docs/uji-integrasi.csv. Baca acuan yang relevan. Sebutkan pemilik penulisan data, operationId, mandat, permintaan yang harus ditolak, berkas yang disentuh dan langkah pemulihan. Temukan konflik dengan YAML atau aturan akses. Jangan mengedit dulu. Jika ketidakpastian hanya memengaruhi satu jalur, pisahkan jalur itu.

## Implementasi | contoh F04

Setelah F03 diterima, kerjakan createTicket teks untuk KO berizin di outlet A pada Service. Acuan TIK01, R20 dan U07. Dilarang mengubah OpenAPI, menetapkan SLA, menerbitkan WO atau mengaktifkan kanal nyata. Tulis pengujian IT05–IT08 lebih dahulu pada PostgreSQL 18. Catat kegagalan awal. Terapkan transaksi, audit dan outbox melalui port pemilik. Ulangi permintaan sambil memutus respons dan uji dua koneksi. Berikan diff, bukti dan hasil yang belum teruji. Bila penyimpanan idempotensi belum ditinjau, berhenti pada rancangan migrasi terpisah.

## Telaah independen | tanpa menulis

Baca diff dan kriteria kartu. Telusuri permintaan dari HTTP hingga query serta respons. Periksa pertukaran lokasi, pencabutan, duplikasi, filter sebelum paginasi, akses lintas modul, data yang masuk log dan kegagalan parsial. Ulangi tes yang tersedia. Untuk tiap temuan tulis tingkat dampak, lokasi, langkah reproduksi sintetis serta uji regresi. Bedakan kesalahan terbukti dari pertanyaan desain. Jangan menggabungkan atau merilis.

## Perbaikan terarah

Reproduksi [ID uji] yang gagal tanpa data asli. Isolasi penyebab, tambahkan uji terkecil, perbaiki hanya modul pemilik dan ulangi uji terkait. Jangan mengubah aturan atau harapan uji agar lolos. Laporkan gejala sebelum dan sesudah serta sisa risiko.

## Serah terima sesi

Ringkas kartu, cabang, versi acuan, file berubah, hasil perintah dan status B/L/R. Catat keputusan yang masih kosong, risiko dan satu perintah aman untuk sesi selanjutnya. Hilangkan token, cookie, data pribadi dan isi media. Simpan ringkasan di catatan PR agar sesi baru tidak memerlukan seluruh riwayat percakapan.
