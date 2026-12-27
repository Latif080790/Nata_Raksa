# Sasaran F01

Buat compose.yaml untuk uji lokal satu origin HTTPS. Pisahkan proksi Caddy, API, pekerja, satu penjadwal, PostgreSQL 18 dan penyimpanan privat. Pakai konfigurasi lokal terisolasi, tanpa kunci produksi. Periksa kesiapan proses, antrean, akses privat dan log tersaring. Jalankan pemeriksaan sebelum menjalankan layanan.

    docker compose -f ops/compose.yaml config --quiet

Jangan menerbitkan port database atau penyimpanan ke internet. Siapkan bukti pemulihan data dan objek pada lingkungan terpisah sebelum pilot.
