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

> **Penting:** `npm run build` **menimpa folder `.next`**. Jangan pernah menjalankan
> `npm run build` saat `npm run dev` atau `npm run start` sedang hidup — HTML yang dirender
> akan menunjuk file CSS/JS yang sudah tidak ada, dan halaman tampil **tanpa gaya** (teks polos).
> Urutan aman: hentikan server → `npm run build` → `npm run start`.
> Kalau sudah terlanjur, bersihkan dan build ulang:
> ```powershell
> # hentikan dulu proses di port 3000, lalu:
> Remove-Item frontend-gerabah-ai\.next -Recurse -Force
> cd frontend-gerabah-ai; npm run build; npm run start
> ```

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
| **D** | Pak Darno | `prioritas` | Briefing: apa yang paling perlu dikerjakan hari ini (bukti bayar, DP, jatuh tempo) |
| **D** | Pak Darno | Sapaan bebas (`assalamualaikum`, `halo`) | Dijawab ringkasan cepat: pesanan aktif, sisa slot, hal yang perlu dicek |
| **D** | Pak Darno | `sudah laku berapa ya hari ini?`, `berapa orang yang pesan minggu ini?` | Menghitung order, pemesan unik (nomor WA), unit, nilai order, pembayaran lunas, dan yang selesai dari database |
| **D** | Pak Darno | `produk apa yang paling laku?`, `pesanan mana yang belum lunas?` | Menjawab ranking produk atau daftar pembayaran yang masih menunggu |
| **D** | Pak Darno | `kabari pembeli ORD-XXXXXX bahwa <isi pesan>` | Bot mengirim pesan itu ke pembeli atas nama bengkel |
| **D** | Pak Darno | `proses ORD-XXXXXX`, `selesai ORD-XXXXXX`, `tolak ORD-XXXXXX` | Mengubah status pesanan langsung dari chat |
| **D** | Pak Darno | `bayar` | Daftar bukti bayar & DP yang menunggu dicek |
| **D** | Pak Darno | `sudah bayar ORD-XXXXXX` / `tolak bayar ORD-XXXXXX` | Menandai pembayaran sah atau tidak; DP yang sah otomatis melepas status Menunggu DP |
| **D** | Pak Darno | `kapasitas inti 30`, `kapasitas tetangga 20` | Mengubah kuota harian kelompok kerja |
| **Pembayaran** | Pelanggan | Kirim foto/screenshot bukti transfer ke chat | Dibaca AI (nominal, bank, tanggal, kejelasan), dicantolkan ke pesanan, ditandai *perlu dicek*. Pak Darno dapat notifikasi ringkas, pembeli dapat konfirmasi |
| **Notifikasi** | Otomatis | Status pesanan berubah jadi **Selesai** atau **Ditolak** | Pembeli dikabari otomatis via WhatsApp (sekali per perubahan status, dari dashboard maupun chat) |
| **Tanya-jawab** | Pelanggan | Pertanyaan bebas, mis. `kalau vas lembah harganya berapa?` | Dijawab AI lugas **hanya dari data bengkel** (`App\Services\ShopKnowledge`). Kode desain yang disebut sambil bertanya tidak dicatat sebagai pesanan. Bila AI tidak tersedia, bot menjawab dari database langsung |

### Catatan tentang bukti bayar (foto)

Fonnte hanya mengirim field `url` + `extension` pada device dengan **paket fitur lengkap**, dan
**tidak boleh ada autoreply** yang aktif saat memakai webhook. Bot sudah menerima url dari
beberapa nama field (`url`, `image`, `media`, `file`, `attachment`) dan juga mengenali tautan
gambar di dalam teks pesan.

Untuk memastikan payload sampai, kirim `has_media` dan `payload_keys` ke log:

```powershell
Select-String -Path backend-gerabah-ai\storage\logs\laravel.log -Pattern 'Fonnte webhook received' | Select-Object -Last 5
```

Bila `has_media` tetap `false` padahal pembeli mengirim foto, berarti payload medianya tidak
dikirim Fonnte — periksa paket fitur device dan pastikan webhook sudah didaftarkan ulang.
Sebagai jalan sementara, pemilik bisa meneruskan screenshot bukti ke Pak Darno lewat cara biasa.

Nomor Pak Darno diatur lewat `ShopSetting` `admin_wa_number` (kolom **Nomor WhatsApp Pak Darno**
di menu *Aturan & Info Bengkel*), atau fallback ke `FONNTE_ADMIN_NUMBER` di `.env`.
Keduanya diterima bila nilainya berbeda (misalnya setting database lama dan `.env` sudah diperbarui).
Pesan dari nomor lain tidak pernah bisa menjalankan perintah admin. Pertanyaan admin yang belum
dikenali tetap dijawab sebagai asisten Pak Darno, tidak diteruskan ke bot pelanggan.

### Estimasi jadwal

Tanggal selesai diambil dari nilai paling akhir antara dua batas:

1. **Batas slot kapasitas** — berapa hari sampai seluruh unit kebagian slot tim inti/tetangga.
2. **Batas lama pengerjaan** — `jumlah unit × menit/unit ÷ (perajin yang turun tangan × 480 menit/hari)`.

Jadi pesanan banyak tidak lagi dijadwalkan terlalu optimistis hanya karena slotnya masih ada.

### Aturan DP untuk pesanan besar

Pesanan di atas **1.000 unit** otomatis dibuat dengan status `menunggu_dp` dan
`requires_dp = true`, plus rincian nominal DP **50–60%** (`dp_percent`, `total_price`, `dp_amount`).
Bot menjelaskan syarat ini ke pembeli, dan produksi penuh baru dilepas setelah Pak Darno
menandai pembayaran sah (`payment_status = paid`) di dashboard atau lewat chat.

Status pembayaran: `unpaid` → `awaiting_verification` → `paid` / `rejected`.
Bot hanya menandai `awaiting_verification`; keputusan akhir tetap di Pak Darno.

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
   - **Bukti bayar:** kirim foto bukti transfer, lalu dari nomor Pak Darno kirim `bayar` dan `sudah bayar ORD-XXXXXX`.
   - **DP:** pesan > 1.000 unit untuk memperlihatkan status Menunggu DP di dashboard.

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