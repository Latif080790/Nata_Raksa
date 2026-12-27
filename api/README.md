# Backend API — Laravel 13 (PHP 8.5) Modular Monolith

Aplikasi backend Nata Raksa menggunakan arsitektur **Modular Monolith** di bawah `app/Modules/` dengan 10 modul bisnis (`Identity`, `Clients`, `Assets`, `Service`, `Field`, `Costs`, `Finance`, `Projects`, `Delivery`, `Integration`), masing-masing dipisahkan ke dalam lapisan `Domain`, `Application`, `Infrastructure`, dan `Http` (ditegakkan secara otomatis melalui `tests/Unit/ModuleBoundaryTest.php`).

## Prinsip Keamanan Runtime

- Koneksi runtime menggunakan peran PostgreSQL 18 `nr_runtime` (`NOBYPASSRLS`, non-superuser).
- Tidak menggunakan migrasi `users` atau `sessions` bawaan Laravel agar tidak menduplikasi skema `iam`.
- Setiap permintaan bisnis memvalidasi sesi server (`iam.app_session`), proteksi CSRF (`X-XSRF-TOKEN`), dan satu mandat aktif (`X-Mandate-Id`) dengan konteks transaksi lokal `SET LOCAL nr.person` serta `SET LOCAL nr.mandate`.
