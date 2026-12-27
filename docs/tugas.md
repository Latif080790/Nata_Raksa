# Urutan kerja NR-DOC-011

Setiap kartu dapat dipecah menjadi beberapa PR kecil. Pisahkan perubahan kebijakan dan migrasi.

## F00 • Inventaris acuan

Prasyarat — Mulai

Catat versi, sidik YAML, hasil lokal dan sumber yang hilang. Pisahkan isu dokumen dari perubahan API.

Bukti — docs/inventaris.md dan keputusan kesiapan F01/F02.

## F01 • Kerangka aplikasi

Prasyarat — F00

Siapkan Laravel dan Vue di area kerja terpisah. Tambahkan lockfile, pemeriksaan batas modul, HTTPS lokal dan CI. Gabungkan adaptor tanpa menimpa proyek.

Bukti — Instalasi bersih, build dan proses uji terisolasi dapat diulang.

## F02 • Skema dan data uji

Prasyarat — F01 + SQL asli

Tinjau peran DB, jalankan dua migrasi asli pada basis kosong. Cocokkan skema dan buat data sintetis. Ajukan ekstensi sesi, idempotensi dan tautan foto per perubahan.

Bukti — IT01–IT02 dan hasil review migrasi. Tahan bila acuan belum ada.

## F03 • Sesi dan mandat

Prasyarat — F02

Bangun adaptor Fortify/Sanctum, pemilihan satu mandat per aksi, pembatasan percobaan serta pencabutan. Uji dengan akun sintetis. Pisahkan perubahan IAM dari halaman masuk.

Bukti — IT03–IT04 dan IT13–IT14 pada sesi, audit tercatat.

## F04 • Tiket teks

Prasyarat — F03

Implementasikan createTicket melalui Service. Kaitkan pelapor, sumber, waktu, idempotensi, audit dan outbox. Simulasikan respons hilang dan dua koneksi.

Bukti — IT05–IT08 tanpa tiket atau efek ganda.

## F05 • Daftar dan rincian

Prasyarat — F04

Hubungkan listTickets dan getTicket ke tampilan KO. Pisahkan TIK01 dari TIK05. Filter, paginasi, pencarian dan rincian tunduk pada izin masing-masing.

Bukti — IT09–IT10 serta pengujian ulang IT13–IT14 pada tiket.

## F06 • Satu foto privat

Prasyarat — F05 + desain relasi ditinjau

Batasi ke foto pratiket. Tambahkan karantina, pemeriksaan isi, penautan atomik dan unduhan terotorisasi. Jangan menambah field Ticket. Catat kebutuhan pencarian ulang dalam ADR.

Bukti — IT11–IT16, termasuk uji URL lama. Tunda pencarian ulang sampai kontrak memadai.

## F07 • Pembuktian di lingkungan uji

Prasyarat — F06

Ulangi IT01–IT16 dari instalasi bersih. Ukur IT17–IT20. Catat kegagalan, penguji dan bukti. Pastikan operasi lain tetap tertutup.

Bukti — Berita acara uji per skenario dan keputusan lanjut atau perbaiki. Bukan persetujuan pilot.
