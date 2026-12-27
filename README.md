# Nata Raksa • NR-DOC-011 v1.0

Paket awal untuk tinjauan internal, 27 Desember 2026. Ekstrak ke folder baru. Periksa perubahan sebelum menggabungkannya ke repositori organisasi. Jangan menimpa kebijakan atau lockfile proyek yang sudah ada.

## Mulai di folder yang memuat README.md

1. Gunakan Node.js 24 (diuji pada 24.24.0). Perintah berikut menggunakan pustaka bawaan, data sintetis dan transport tiruan. Tidak ada permintaan ke server.

    node --test tests/foundation.test.mjs

2. Untuk memeriksa YAML, gunakan Python dalam lingkungan virtual terpisah dengan paket dari tools/requirements.txt. Pemasangan membutuhkan registri yang diizinkan. Jika paket sudah tersedia, jalankan baris terakhir saja.

    python -m venv .venv

    # macOS / Linux
    . .venv/bin/activate
    # Windows PowerShell sebagai pilihan lain
    .\.venv\Scripts\Activate.ps1

    python -m pip install -r tools/requirements.txt
    python tools/check_contract.py

3. Periksa kesiapan integrasi.

    node tools/preflight.mjs

Kode keluar 2 memang menandakan prasyarat belum lengkap. Periksa daftar di evidence/preflight.txt. Kode 0 kelak hanya menyatakan berkas ada. Jangan membuat berkas kosong demi meloloskan pemeriksaan. Lihat inventaris awal dalam docs/inventaris.md dan ADR-001 di folder yang sama. Ulangi F00 di repositori tujuan. Buka docs/prompt.md untuk instruksi pertama. Perintah pemeriksaan tipe setelah compiler TypeScript tersedia di web adalah tsc -p web/tsconfig.json dari akar paket.

## Isi dan batas

- contracts/ menyimpan salinan YAML asli dan snapshot pemetaan yang dikunci. Bandingkan perubahan lewat PR kontrak. Jangan mengubah hash untuk meloloskan uji.
- web/src/api/ memuat tipe awal dan adaptor 13 operasi. Cocokkan metode dengan docs/operasi.csv. Adaptor menerima input tepercaya dari tampilan yang memvalidasi formulir. Tipe TypeScript tidak memvalidasi badan JSON pada runtime. Tambahkan validasi runtime sebelum menghubungkan UI. Tidak ada server, halaman Vue, service worker atau database di sini.
- tests/ memeriksa bentuk permintaan dan perilaku pada respons simulasi. evidence/ menyimpan hasil lokal, tanpa klaim integrasi. Node menjalankan TypeScript dengan penghapusan anotasi tipe. Pemeriksaan tipe statis belum dilakukan.
- docs/uji-integrasi.csv merupakan lembar kosong untuk bukti nyata. Status B = belum diuji, L = lulus, R = perlu revisi. Isi hanya sesudah menjalankan skenario. Simpan bukti tanpa data pribadi.
- docs/panduan.md menjabarkan strategi lengkap. AGENTS.md berlaku bagi pekerjaan di repositori ini. Semua perintah instalasi atau migrasi yang dijelaskan sebagai target menunggu lingkungan pengembangan yang sesuai.

## Cara memakai adaptor di Vue

Buat satu instance client() per sesi browser. Panggil csrfCookie(), login(input), challenge(input) jika diminta, kemudian me(). Gunakan satu mandat valid per aksi sesuai pemetaan server. Jangan memilih roles[0] secara otomatis. Adaptor membaca ulang cookie XSRF-TOKEN pada setiap POST. Client tidak menguji sendiri kewenangan pengguna.

Sediakan UUID operasi yang stabil dari draf sebelum memanggil createTicket(mandatBuat, kunci, input). Untuk foto baru panggil upload(mandatUnggah, kunciFoto, {site_id, sha256, file}) dan fileStatus(mandatBacaFoto, id). Gunakan attachment_ids hanya jika sudah verified. ID foto perlu disimpan sementara di konteks pengguna untuk uji buka setelah penautan. Tidak ada daftar lampiran pada Ticket v1. Jangan menambahkan field di luar kontrak.

Panggil reset() saat konteks berubah, cabut URL Blob dan tutup rincian. reset() hanya mengabaikan respons lama, tidak membatalkan transaksi yang sudah terkirim. Periksa hasil sebelum mencoba ulang. logout() juga perlu dipanggil untuk menutup sesi server. Bila logout gagal, kunci tampilan lokal dan beri tahu pengguna bahwa status server belum terkonfirmasi.
