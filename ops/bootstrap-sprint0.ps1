# Bootstrap Sprint 0 — Aplikasi Nata Raksa
# Jalankan skrip ini dari PowerShell saat Docker Desktop aktif & koneksi internet tersedia.

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent $PSScriptRoot

Write-Host "==> [1/4] Memverifikasi ketersediaan Docker & Node.js..." -ForegroundColor Cyan
docker --version
node --version
npm --version

Write-Host "==> [2/4] Memasang Laravel 13 (PHP 8.5) di folder api/ melalui Docker Composer..." -ForegroundColor Cyan
if (-not (Test-Path "$RepoRoot\api\artisan")) {
  docker run --rm -v "${RepoRoot}\api:/app" -w /app composer:2 `
    create-project laravel/laravel:^13.0 . --prefer-dist --no-interaction
  Write-Host "    Memasang Laravel Fortify & Sanctum..." -ForegroundColor Cyan
  docker run --rm -v "${RepoRoot}\api:/app" -w /app composer:2 `
    require laravel/fortify laravel/sanctum --no-interaction
} else {
  Write-Host "    api/artisan sudah tersedia, melewati create-project." -ForegroundColor Yellow
}

Write-Host "==> [3/4] Memasang dependensi Vue 3 + TypeScript + PWA di folder web/..." -ForegroundColor Cyan
Push-Location "$RepoRoot\web"
npm install
Pop-Location

Write-Host "==> [4/4] Menjalankan preflight & menyalakan stack Docker Compose..." -ForegroundColor Cyan
Push-Location $RepoRoot
node tools/preflight.mjs
docker compose -f ops/compose.yaml up -d --build
Pop-Location

Write-Host "`nSelesai! Aplikasi dapat diakses di http://localhost:8080 (MinIO Console :9001, Mailpit :8025)." -ForegroundColor Green
