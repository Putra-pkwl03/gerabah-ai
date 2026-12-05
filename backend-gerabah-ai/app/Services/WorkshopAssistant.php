<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use Illuminate\Support\Str;

/**
 * Asisten WhatsApp bengkel.
 *
 * Menangani dua peran pada satu nomor Fonnte:
 * - Pelanggan (Alur A & B): tanya katalog, info bengkel, sisa slot, pesan produk.
 * - Pak Darno (Alur D): cek slot/kapasitas, rekap pesanan, ubah status,
 *   dan mengubah kuota harian langsung dari chat.
 *
 * Semua angka diambil dari database yang sama dengan dashboard, jadi balasan
 * bot dan layar dashboard tidak pernah berbeda.
 */
class WorkshopAssistant
{
    public const SETTING_ADMIN_NUMBER = 'admin_wa_number';

    private const STATUS_ACTIONS = [
        'proses' => 'in_progress',
        'kerjakan' => 'in_progress',
        'selesai' => 'completed',
        'tutup' => 'completed',
        'tolak' => 'rejected',
        'batal' => 'rejected',
    ];

    private const STATUS_LABELS = [
        'pending' => 'Menunggu',
        'in_progress' => 'Diproses',
        'completed' => 'Selesai',
        'rejected' => 'Ditolak',
    ];

    public function __construct(private CapacityPlanner $planner) {}

    /**
     * Nomor WhatsApp Pak Darno, dinormalkan ke format 62xxxxxxxxxx.
     */
    public function adminNumber(): string
    {
        $number = (string) (ShopSetting::query()->where('key', self::SETTING_ADMIN_NUMBER)->value('value')
            ?? config('services.fonnte.admin_number')
            ?? '');

        return $number === '' ? '' : $this->normalisePhone($number);
    }

    /**
     * Apakah pengirim pesan ini Pak Darno.
     */
    public function isAdmin(string $sender): bool
    {
        $admin = $this->adminNumber();

        return $admin !== '' && $this->normalisePhone($sender) === $admin;
    }

    /**
     * Balasan untuk pesan dari Pak Darno. Null bila perintahnya tidak dikenali,
     * supaya alur pelanggan yang sudah ada tetap jalan.
     */
    public function adminReply(string $message): ?string
    {
        $text = mb_strtolower(trim($message));

        if (preg_match('/\b(kapasitas|kuota)\s+(inti|tetangga)\s+(\d{1,5})\b/i', $message, $matches)) {
            return $this->updateCapacity($matches[2], (int) $matches[3]);
        }

        if (preg_match('/\b(GD|WA|ORD)-[A-Z0-9]{6}\b/i', $message, $codeMatch)) {
            $status = $this->detectStatusAction($text);

            if ($status !== null) {
                return $this->updateOrderStatus(strtoupper($codeMatch[0]), $status);
            }
        }

        if (preg_match('/\border\s+(ORD-[A-Z0-9]{6})\b/i', $message, $matches)) {
            return $this->orderDetail(strtoupper($matches[1]));
        }

        if (preg_match('/\b(rekap|ringkasan|laporan)\b/', $text)) {
            return $this->recap();
        }

        if (preg_match('/\b(slot|kapasitas|kuota|jadwal)\b/', $text)) {
            return $this->capacityReport();
        }

        if (preg_match('/\b(pesanan|antrean|order|daftar kerja)\b/', $text)) {
            return $this->orderList();
        }

        if (preg_match('/\b(bantuan|menu|help|perintah|panduan)\b/', $text)) {
            return $this->adminMenu();
        }

        return null;
    }

    /**
     * Balasan untuk perintah pelanggan yang tidak butuh AI.
     * Null bila pesan sebaiknya diteruskan ke alur desain AI yang sudah ada.
     */
    public function customerReply(string $message): ?string
    {
        $text = mb_strtolower(trim($message));

        // Pesan panjang hampir selalu berupa deskripsi desain, bukan perintah singkat.
        if (mb_strlen($text) > 45) {
            return null;
        }

        if (preg_match('/\b(katalog|koleksi|produk|daftar harga|price list)\b/', $text)) {
            return $this->catalog();
        }

        if (preg_match('/\b(slot|jadwal|kapan bisa|antrean)\b/', $text)) {
            return $this->slotForCustomer();
        }

        if (preg_match('/\b(garansi|pecah|kirim|ongkir|pengiriman)\b/', $text)) {
            return $this->shippingInfo();
        }

        if (preg_match('/\b(alamat|lokasi|dimana|di mana|bengkel)\b/', $text)) {
            return $this->workshopInfo();
        }

        if (preg_match('/\b(bayar|pembayaran|dp|uang muka)\b/', $text)) {
            return $this->paymentInfo();
        }

        if (preg_match('/\b(bantuan|menu|help|cara pesan|panduan)\b/', $text)) {
            return $this->customerMenu();
        }

        return null;
    }

    /**
     * Daftar katalog langsung dari database bengkel.
     */
    public function catalog(): string
    {
        $products = Product::query()
            ->with('design')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($products->isEmpty()) {
            return 'Katalog sedang kosong. Kirim deskripsi gerabah yang kamu inginkan dan saya buatkan desain 3D-nya.';
        }

        $lines = ['Katalog Gerabah Darno — Kasongan', ''];

        foreach ($products as $index => $product) {
            $lines[] = ($index + 1).'. '.$product->name.' — Rp '.number_format((float) $product->price, 0, ',', '.');

            $specs = [];
            if ($product->height_cm) {
                $specs[] = rtrim(rtrim(number_format((float) $product->height_cm, 1, ',', '.'), '0'), ',').' cm';
            }
            if ($product->diameter_cm) {
                $specs[] = 'diameter '.rtrim(rtrim(number_format((float) $product->diameter_cm, 1, ',', '.'), '0'), ',').' cm';
            }
            $specs[] = 'estimasi '.$product->est_minutes_per_unit.' menit/unit';
            $lines[] = '   '.implode(' · ', $specs);
            $lines[] = '   slug: '.$product->slug;
        }

        $lines[] = '';
        $lines[] = 'Cara pesan: buka halaman katalog, tekan "Pesan via WhatsApp", atau kirim pesan dengan format:';
        $lines[] = 'slug produk: <slug>';

        return implode("\n", $lines);
    }

    /**
     * Ringkasan kapasitas untuk pelanggan (tanpa membuka detail internal berlebihan).
     */
    public function slotForCustomer(): string
    {
        $coreFree = $this->planner->availableToday(false);
        $neighborFree = $this->planner->availableToday(true);
        $totalFree = $coreFree + $neighborFree;

        if ($totalFree <= 0) {
            return 'Slot produksi hari ini sedang penuh. Kirim detail pesananmu, Pak Darno akan mengonfirmasi jadwal berikutnya.';
        }

        return 'Slot produksi hari ini: '.$totalFree.' unit tersedia (tim inti '.$coreFree.' unit, perajin tetangga '.$neighborFree." unit).\n"
            .'Bila jumlahnya lebih besar, sisa pesanan dijadwalkan bertahap di hari-hari berikutnya bersama perajin tetangga.';
    }

    /**
     * Info kebijakan pengiriman, termasuk tanpa garansi pecah.
     */
    public function shippingInfo(): string
    {
        $settings = $this->settings();

        return "Pengiriman:\n"
            .'- '.$this->shippingPolicy($settings)."\n"
            ."- Barang dibungkus berlapis sebelum dikirim; klaim hanya untuk kesalahan bentuk dari bengkel.\n"
            .'- Disarankan ambil langsung di bengkel untuk barang besar atau jumlah banyak.';
    }

    /**
     * Info alamat dan jam kerja bengkel.
     */
    public function workshopInfo(): string
    {
        $settings = $this->settings();

        return "Bengkel Gerabah Darno\n"
            .'Lokasi: '.($settings['workshop_address'] ?? 'Kasongan, Bantul, Yogyakarta')."\n"
            .'Jam kerja: Senin–Sabtu, 08.00–16.00 WIB'."\n"
            .'Pengiriman: '.$this->shippingPolicy($settings)."\n"
            .'Pembayaran: '.($settings['dp_policy'] ?? 'Uang muka dan jadwal disepakati langsung dengan bengkel.')."\n"
            .'Kapasitas hari ini: tim inti '.$this->planner->availableToday(false).' unit · perajin tetangga '.$this->planner->availableToday(true).' unit.';
    }

    /**
     * Info kebijakan pembayaran.
     */
    public function paymentInfo(): string
    {
        $settings = $this->settings();

        return 'Pembayaran: '.($settings['dp_policy'] ?? 'Uang muka dan jadwal disepakati langsung dengan bengkel.')."\n"
            .'Setelah pesanan masuk, kode order akan dicatat dan Pak Darno mengonfirmasi nominal serta jadwalnya.';
    }

    /**
     * Menu bantuan untuk pelanggan.
     */
    public function customerMenu(): string
    {
        return implode("\n", [
            'Perintah yang bisa kamu kirim:',
            '• katalog — daftar produk dan harga dari database bengkel',
            '• slot — sisa slot produksi hari ini',
            '• pengiriman — kebijakan kirim & garansi',
            '• alamat — lokasi dan jam kerja bengkel',
            '• bayar — cara pembayaran dan uang muka',
            '• Kirim deskripsi seperti "vas tinggi 45 cm warna terakota" untuk dibuatkan desain 3D',
            '• Kirim tautan /preview/GD-XXXXXX untuk memesan desain yang sudah ada',
        ]);
    }

    /**
     * Menu perintah ringkas untuk Pak Darno.
     */
    public function adminMenu(): string
    {
        return implode("\n", [
            'Perintah Pak Darno:',
            '• slot — kapasitas dan sisa slot hari ini',
            '• rekap — jumlah pesanan per status',
            '• pesanan — antrean pesanan terdekat',
            '• order ORD-XXXXXX — detail satu pesanan',
            '• proses ORD-XXXXXX — tandai sedang dikerjakan',
            '• selesai ORD-XXXXXX — tandai selesai',
            '• tolak ORD-XXXXXX — tandai ditolak',
            '• kapasitas inti 30 — ubah kuota harian tim inti',
            '• kapasitas tetangga 20 — ubah kuota harian perajin tetangga',
        ]);
    }

    /**
     * Laporan kapasitas untuk Pak Darno.
     */
    public function capacityReport(): string
    {
        $summary = $this->planner->summary();

        if ($summary === []) {
            return 'Belum ada kelompok kerja aktif. Aktifkan di dashboard pada menu Ringkasan & Kapasitas.';
        }

        $lines = ['Kapasitas produksi hari ini', ''];

        foreach ($summary as $group) {
            $lines[] = '• '.$group['group_name'].': '.$group['used_units'].'/'.$group['daily_capacity_units']
                .' unit terpakai ('.$group['used_percent'].'%), sisa '.$group['free_units'].' unit'
                .' · '.$group['worker_count'].' perajin';
        }

        $coreFree = $this->planner->availableToday(false);
        $neighborFree = $this->planner->availableToday(true);
        $lines[] = '';
        $lines[] = 'Total sisa slot: '.($coreFree + $neighborFree).' unit (inti '.$coreFree.', tetangga '.$neighborFree.')';

        return implode("\n", $lines);
    }

    /**
     * Rekap jumlah pesanan per status.
     */
    public function recap(): string
    {
        $counts = $this->planner->countsByStatus();
        $activeUnits = Order::query()->whereIn('status', ['pending', 'in_progress'])->sum('quantity');
        $lines = [
            'Rekap pesanan bengkel',
            '',
            '• Menunggu: '.$counts['pending'].' pesanan',
            '• Diproses: '.$counts['in_progress'].' pesanan',
            '• Selesai: '.$counts['completed'].' pesanan',
            '• Ditolak: '.$counts['rejected'].' pesanan',
            '',
            'Unit aktif dikerjakan: '.(int) $activeUnits.' unit',
        ];

        $upcoming = $this->planner->upcoming(3);
        if ($upcoming !== []) {
            $lines[] = '';
            $lines[] = 'Tenggat terdekat:';
            foreach ($upcoming as $order) {
                $lines[] = '• '.$order['order_code'].' — '.$order['customer_name']
                    .' ('.$this->statusLabel($order['status']).', '.($order['finish_date'] ?? 'jadwal belum diatur').')';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Antrean pesanan aktif.
     */
    public function orderList(): string
    {
        $orders = $this->planner->upcoming(6);

        if ($orders === []) {
            return 'Belum ada pesanan aktif. Semua pesanan sudah selesai atau belum ada yang masuk.';
        }

        $lines = ['Antrean pesanan aktif', ''];

        foreach ($orders as $order) {
            $lines[] = '• '.$order['order_code'].' — '.$order['customer_name'];
            $lines[] = '   '.$this->statusLabel($order['status']).' · '.$order['quantity'].' unit'
                .' (inti '.$order['core_units'].', tetangga '.$order['neighbor_units'].')'
                .' · selesai '.($order['finish_date'] ?? 'belum diatur');
        }

        return implode("\n", $lines);
    }

    /**
     * Detail satu pesanan.
     */
    public function orderDetail(string $orderCode): string
    {
        $order = Order::query()
            ->with(['product', 'design'])
            ->where('order_code', $orderCode)
            ->first();

        if (! $order) {
            return 'Pesanan '.$orderCode.' tidak ditemukan. Kirim "pesanan" untuk melihat antrean aktif.';
        }

        $item = $order->product?->name ?? $order->design?->title ?? 'Desain custom';

        return implode("\n", [
            'Pesanan '.$order->order_code,
            'Pelanggan: '.$order->customer_name.' ('.($order->customer_phone ?? 'tanpa nomor').')',
            'Item: '.$item,
            'Jumlah: '.$order->quantity.' unit · inti '.$order->core_team_units.' · tetangga '.$order->neighbor_units,
            'Status: '.$this->statusLabel($order->status),
            'Mulai: '.($order->start_date?->format('d-m-Y') ?? 'belum diatur'),
            'Selesai: '.($order->estimated_finish_date?->format('d-m-Y') ?? 'belum diatur'),
            'Catatan kirim: '.$order->warranty_note,
        ]);
    }

    /**
     * Ubah status pesanan dari chat dan kabari hasilnya.
     */
    public function updateOrderStatus(string $orderCode, string $status): string
    {
        $order = Order::query()->where('order_code', $orderCode)->first();

        if (! $order) {
            return 'Pesanan '.$orderCode.' tidak ditemukan. Kirim "pesanan" untuk melihat antrean aktif.';
        }

        if ($order->status === $status) {
            return 'Pesanan '.$orderCode.' memang sudah berstatus '.$this->statusLabel($status).'.';
        }

        $order->update(['status' => $status]);

        return 'Pesanan '.$orderCode.' diperbarui menjadi '.$this->statusLabel($status)
            .'. Dashboard pesanan sudah ikut berubah.';
    }

    /**
     * Ubah kuota harian tim inti atau perajin tetangga dari chat.
     */
    public function updateCapacity(string $group, int $units): string
    {
        $isNeighbor = Str::contains(mb_strtolower($group), 'tetangga') || Str::contains(mb_strtolower($group), 'neighbor');

        $capacity = ProductionCapacity::query()
            ->where('is_active', true)
            ->when($isNeighbor, fn ($query) => $query->where('group_code', 'neighbor_network'), fn ($query) => $query->where('group_code', '!=', 'neighbor_network'))
            ->orderBy('id')
            ->first();

        if (! $capacity) {
            return 'Kelompok kerja itu belum terdaftar. Atur dulu di dashboard pada menu Ringkasan & Kapasitas.';
        }

        $capacity->update(['daily_capacity_units' => max(0, min(10000, $units))]);
        $capacity->refresh();

        return $capacity->group_name.' diperbarui: '.$capacity->daily_capacity_units.' unit per hari ('
            .$capacity->worker_count.' perajin). Sisa slot hari ini: '
            .$this->planner->availableToday($isNeighbor).' unit.';
    }

    private function detectStatusAction(string $lowercaseMessage): ?string
    {
        foreach (self::STATUS_ACTIONS as $keyword => $status) {
            if (preg_match('/\b'.$keyword.'\b/', $lowercaseMessage)) {
                return $status;
            }
        }

        return null;
    }

    private function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /**
     * @return array<string, string>
     */
    private function settings(): array
    {
        return ShopSetting::query()
            ->whereIn('key', ['shipping_warranty_policy', 'dp_policy', 'workshop_address'])
            ->pluck('value', 'key')
            ->all();
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function shippingPolicy(array $settings): string
    {
        return $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman.';
    }

    /**
     * Samakan format nomor: 08xx / +62 8xx / 62-8xx menjadi 628xx.
     */
    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62'.ltrim($digits, '0');
        }

        if (! str_starts_with($digits, '62')) {
            return '62'.$digits;
        }

        return $digits;
    }
}
