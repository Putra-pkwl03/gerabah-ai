# Gerabah AI

Monorepo untuk project **Gerabah AI**, berisi aplikasi backend (Laravel) dan frontend (Next.js).

## Struktur

```
gerabah-ai/
├── backend-gerabah-ai/    # Laravel 13 API (PHP 8.4)
└── frontend-gerabah-ai/   # Next.js 16 + React 19 + TypeScript + Tailwind 4
```

## Prasyarat

- PHP 8.3+ (di sini dipakai PHP 8.4) dan Composer
- Node.js 20+ dan npm
- (Opsional) Laragon sebagai web server lokal

## Setup Awal

### Backend (Laravel)

```powershell
cd backend-gerabah-ai
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8000
```

### Frontend (Next.js)

```powershell
cd frontend-gerabah-ai
npm install
copy .env.example .env.local
npm run dev
```

Frontend berjalan di http://localhost:3000, backend di http://localhost:8000.

## Environment

| Variable | Lokasi | Nilai default |
| --- | --- | --- |
| `APP_URL` | `backend-gerabah-ai/.env` | `http://localhost:8000` |
| `FRONTEND_URL` | `backend-gerabah-ai/.env` | `http://localhost:3000` |
| `DB_CONNECTION` | `backend-gerabah-ai/.env` | `postgreeSQL` |
| `NEXT_PUBLIC_API_URL` | `frontend-gerabah-ai/.env.local` | `http://localhost:8000/api` |

Database memakai postgreeSQL (`backend-gerabah-ai/database/database.postgreeSQL`). 
dengan mengubah `DB_CONNECTION` dan variabel `DB_*` bila diperlukan.

## API yang Sudah Ada

| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| GET | `/api/health` | Status service |
| GET | `/api/version` | Versi Laravel dan PHP |
| GET | `/up` | Health check bawaan Laravel |

Autentikasi API memakai **Laravel Sanctum** (token-based). Model `User` sudah memakai
`HasApiTokens`, dan middleware stateful API sudah aktif.

## Menjalankan Keduanya Sekaligus

Buka dua terminal terpisah, lalu:

```powershell
# Terminal 1
cd backend-gerabah-ai; php artisan serve --port=8000

# Terminal 2
cd frontend-gerabah-ai; npm run dev
```

Halaman utama frontend akan menampilkan status koneksi ke backend secara langsung.

Flow diagram sebagai acuan pengembangan
![alt text](<flow chart.png>)

flowchart
![alt text](<flow chart-1.png>)

System Overview Diagram
![alt text](<WhatsApp Image 2026-12-05 at 10.26.24.jpeg>)

SELAMAT MENGERJAKAN !!!