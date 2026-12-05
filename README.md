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
| GET | `/api/public/catalog` | Katalog produk aktif + info bengkel |
| POST | `/api/public/designs/generate` | Generate desain 3D dari prompt |
| GET | `/api/public/designs/{code}` | Detail satu desain (halaman pratinjau) |
| POST | `/api/webhook/whatsapp?key=...` | Webhook Fonnte (bot WhatsApp) |

Autentikasi API memakai **Laravel Sanctum** (token-based). Model `User` sudah memakai
`HasApiTokens`, dan middleware stateful API sudah aktif.

## Alur WhatsApp (Bot Fonnte)

Satu nomor bengkel melayani pelanggan dan Pak Darno. Sumber angka untuk semua balasan
adalah `App\Services\CapacityPlanner`, sehingga jadwal yang dijanjikan bot selalu sama
dengan angka pada dashboard.

| Alur | Pengirim | Contoh pesan | Yang dilakukan bot |
| --- | --- | --- | --- |
| **A** | Pelanggan | `katalog`, `slot`, `pengiriman`, `alamat`, `bayar`, `menu` | Menjawab dari database katalog + `shop_settings` (termasuk kebijakan **tanpa garansi pecah**) |
| **A** | Pelanggan | Pesan dari tombol katalog (`Slug produk: vas-lembah`, `Jumlah: 30`) | Mencatat pesanan, membagi alokasi tim inti vs perajin tetangga, menyebut perkiraan selesai |
| **B** | Pelanggan | Pesan dari halaman `/preview/{code}` | Mengenali kode desain, mencatat pesanan, menyusun jadwal (termasuk pembagian tim untuk jumlah besar) |
| **B** | Pelanggan | Deskripsi bebas (`vas tinggi 45 cm warna terakota`) | Generate desain 3D baru + kirim tautan pratinjau |
| **D** | Pak Darno | `slot`, `rekap`, `pesanan`, `order ORD-XXXXXX` | Memantau kapasitas, rekap status, dan antrean tanpa membuka dashboard |
| **D** | Pak Darno | `proses ORD-XXXXXX`, `selesai ORD-XXXXXX`, `tolak ORD-XXXXXX` | Mengubah status pesanan langsung dari chat |
| **D** | Pak Darno | `kapasitas inti 30`, `kapasitas tetangga 20` | Mengubah kuota harian kelompok kerja |

Nomor Pak Darno diatur lewat `ShopSetting` `admin_wa_number` (kolom **Nomor WhatsApp Pak Darno**
di menu *Aturan & Info Bengkel*), atau fallback ke `FONNTE_ADMIN_NUMBER` di `.env`.
Pesan dari nomor lain tidak pernah bisa menjalankan perintah admin.

Setiap pesanan menyimpan `Jumlah: N` bila pelanggan menuliskannya (`Jumlah: 30` atau `30 buah`),
dan jumlah besar otomatis dipecah ke tim inti + perajin tetangga selama beberapa hari kerja.

## Menyiapkan Skenario Demo (Sebelum Penilaian)

1. Pastikan backend dan frontend jalan, lalu migrasi + seed ulang agar datanya bersih:
   ```powershell
   cd backend-gerabah-ai
   php artisan migrate:fresh --seed
   ```
2. Isi `.env` dan sesuaikan URL publik (Ngrok) supaya bot bisa membalas:
   ```powershell
   ngrok http 8000
   ```
   - `FRONTEND_URL` = URL Ngrok frontend, `APP_URL` = URL Ngrok backend.
   - Setiap Ngrok di-restart, URL berubah: perbarui `FRONTEND_URL`, webhook Fonnte, dan
     `NEXT_PUBLIC_API_URL` di `frontend-gerabah-ai/.env.local`.
   - Daftarkan webhook Fonnte: `{APP_URL}/api/webhook/whatsapp?key={FONNTE_WEBHOOK_SECRET}`.
3. Isi `FONNTE_TOKEN`, `FONNTE_DEVICE_NUMBER`, dan nomor admin di menu *Aturan & Info Bengkel*.
4. Contoh chat siap kirim untuk *live demo*:
   - **Alur A:** `katalog` → lalu pesan dari tombol produk.
   - **Alur B:** buka `/preview/{kode yang ada}`, tekan **Pesan via WhatsApp** (sudah membawa URL unik + jumlah).
   - **Alur D:** dari nomor Pak Darno kirim `slot`, `rekap`, lalu `selesai ORD-XXXXXX`.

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
![alt text](flowchart.png)

flowchart
![alt text](flowchart-1.png)

System Overview Diagram
![alt text](arst.jpeg)

SELAMAT MENGERJAKAN !!!