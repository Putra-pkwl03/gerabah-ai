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

    /** Ambang jumlah unit yang mewajibkan DP (mengikuti Order::DP_THRESHOLD_UNITS). */
    public const DP_THRESHOLD_UNITS = Order::DP_THRESHOLD_UNITS;

    private const STATUS_ACTIONS = [
        'proses' => 'in_progress',
        'kerjakan' => 'in_progress',
        'selesai' => 'completed',
        'tutup' => 'completed',
        'tolak' => 'rejected',
        'batal' => 'rejected',
    ];

    private const PAYMENT_ACTIONS = [
        'verifikasi' => 'awaiting_verification',
        'cek bayar' => 'awaiting_verification',
        'sudah bayar' => 'paid',
        'bayar lunas' => 'paid',
        'lunas' => 'paid',
        'tolak bayar' => 'rejected',
        'bayar tidak sah' => 'rejected',
    ];

    private const STATUS_LABELS = [
        'pending' => 'Menunggu',
        'menunggu_dp' => 'Menunggu DP',
        'in_progress' => 'Diproses',
        'completed' => 'Selesai',
        'rejected' => 'Ditolak',
    ];

    private const PAYMENT_LABELS = [
        'unpaid' => 'Belum bayar',
        'awaiting_verification' => 'Bukti masuk, perlu dicek',
        'paid' => 'Sudah dibayar',
        'rejected' => 'Bukti ditolak',
    ];

    /** Status pesanan yang boleh dipilih Pak Darno dari chat. */
    public const ORDER_STATUSES = ['pending', 'menunggu_dp', 'in_progress', 'completed', 'rejected'];

    public function __construct(
        private CapacityPlanner $planner,
        private FonnteClient $fonnte,
    ) {}

    /**
     * Nomor WhatsApp Pak Darno, dinormalkan ke format 62xxxxxxxxxx.
     */
    public function adminNumber(): string
    {
        return $this->adminNumbers()[0] ?? '';
    }

    /**
     * Semua nomor admin yang sengaja dikonfigurasi, termasuk fallback .env.
     * Ini mencegah nilai database lama membuat nomor admin baru jatuh ke bot pelanggan.
     *
     * @return array<int, string>
     */
    public function adminNumbers(): array
    {
        $numbers = [
            ShopSetting::query()->where('key', self::SETTING_ADMIN_NUMBER)->value('value'),
            config('services.fonnte.admin_number'),
        ];

        return collect($numbers)
            ->filter(fn ($number): bool => is_string($number) && trim($number) !== '')
            ->map(fn (string $number): string => $this->normalisePhone($number))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Apakah pengirim pesan ini Pak Darno.
     */
    public function isAdmin(string $sender): bool
    {
        $sender = $this->normalisePhone($sender);

        return $sender !== '' && in_array($sender, $this->adminNumbers(), true);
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
            $code = strtoupper($codeMatch[0]);
            $payment = $this->detectPaymentAction($text);

            if ($payment !== null) {
                return $this->updatePaymentStatus($code, $payment);
            }

            $status = $this->detectStatusAction($text);

            if ($status !== null) {
                return $this->updateOrderStatus($code, $status);
            }
        }

        if (preg_match('/\border\s+(ORD-[A-Z0-9]{6})\b/i', $message, $matches)) {
            return $this->orderDetail(strtoupper($matches[1]));
        }

        if (preg_match('/\b(bukti|pembayaran|transfer|bayar)\b/', $text)) {
            return $this->paymentQueue();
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

        // Perintah bebas Pak Darno dengan bahasa sehari-hari.
        return $this->naturalAdminReply($message, $text)
            ?? $this->adminFallback($message);
    }

    /**
     * Perintah Pak Darno yang ditulis bebas, bukan kata kunci tetap.
     *
     * Contoh: "kabari pembeli ORD-ABC123 bahwa besok sudah dikirim",
     * "gimana pesanan ORD-ABC123", "apa yang harus saya kerjakan hari ini".
     */
    private function naturalAdminReply(string $message, string $text): ?string
    {
        // 1. Mengirim pesan ke pembeli atas nama bengkel.
        if (preg_match('/\b(?:kirim|kabari|kabarkan|beri\s*tahu|beritahu|informasikan|sampaikan|pesan)\b/i', $message)
            && preg_match('/\b((?:62|0)\d{8,14}|ORD[\s-]*[A-Z0-9]{6})\b/i', $message, $matches)) {
            return $this->sendCustomerMessage($matches[1], $message);
        }

        // 2. Menanyakan satu pesanan dengan kode yang ditulis agak bebas.
        if (preg_match('/\bORD[\s-]*([A-Z0-9]{6})\b/i', $message, $matches)) {
            return $this->orderDetail('ORD-'.strtoupper($matches[1]));
        }

        // 3. Ringkasan prioritas kerja hari ini.
        if (preg_match('/\b(prioritas|yang harus|mana dulu|kerjaan|dikerjakan|tenggat|deadline|urgent|mendesak)\b/', $text)) {
            return $this->priorityBriefing();
        }

        if (preg_match('/\b(terlaris|paling laku|favorit|paling banyak dipesan)\b/', $text)) {
            return $this->bestSellingProducts($text);
        }

        if (preg_match('/\b(laku|terjual|penjualan|pembeli|pelanggan|pesan|pesen|order|beli|transaksi|omzet|pemasukan)\b/', $text)
            && preg_match('/\b(berapa|jumlah|banyak|laku|terjual|penjualan|pembeli|pelanggan|pesan|pesen|order|beli|transaksi|omzet|pemasukan)\b/', $text)) {
            return $this->salesReport($text);
        }

        if (preg_match('/\b(belum dibayar|belum bayar|belum lunas|tunggakan|piutang)\b/', $text)) {
            return $this->unpaidOrdersReport();
        }

        // 4. Sapaan pembuka dari Pak Darno.
        if (preg_match('/\b(halo|hai|hallo|assalamualaikum|selamat\s+(?:pagi|siang|sore|malam))\b/', $text)) {
            return $this->adminGreeting($text);
        }

        return null;
    }

    /**
     * Pak Darno meminta bot mengirim pesan ke pembeli.
     *
     * Format: "kabari pembeli ORD-ABC123 bahwa <isi pesan>"
     * atau "kirim ke 628123... bahwa <isi pesan>".
     */
    public function sendCustomerMessage(string $target, string $message): string
    {
        $order = null;

        if (preg_match('/\bORD[\s-]*([A-Z0-9]{6})\b/i', $target, $matches)) {
            $order = Order::query()->where('order_code', 'ORD-'.strtoupper($matches[1]))->first();

            if (! $order) {
                return 'Pesanan '.$target.' belum ketemu. Kirim "pesanan" untuk melihat daftar kode yang aktif ya Pak.';
            }

            $phone = $this->normalisePhone((string) $order->customer_phone);
        } else {
            $phone = $this->normalisePhone($target);
        }

        if ($phone === '') {
            return 'Nomor pembelinya belum ada di data pesanan, jadi pesan tidak bisa dikirim.';
        }

        $body = $this->extractCustomerMessage($message);

        if ($body === '') {
            return 'Isi pesannya belum saya tangkap. Contoh: kabari pembeli '.($order?->order_code ?? '628123456789').' bahwa pesanan sudah siap diambil.';
        }

        $lines = ['Pesan dari Bengkel Gerabah Darno:'];

        if ($order) {
            $lines[] = '(pesanan '.$order->order_code.')';
        }

        $lines[] = '';
        $lines[] = $body;

        $sent = $this->fonnte->send($phone, implode("\n", $lines));

        if (! $sent) {
            return 'Pesan ke '.$phone.' gagal terkirim. Cek koneksi perangkat Fonnte ya Pak.';
        }

        return 'Terkirim ke '.$phone.($order ? ' untuk pesanan '.$order->order_code : '').'.';
    }

    /**
     * Ambil isi pesan yang ingin dikirim ke pembeli dari kalimat Pak Darno.
     */
    private function extractCustomerMessage(string $message): string
    {
        // Ambil teks setelah kata "bahwa" atau setelah tanda titik dua.
        if (preg_match('/\b(?:bahwa|kalau)\s+(.+)$/is', $message, $matches)) {
            return trim($matches[1]);
        }

        if (preg_match('/:\s*(.+)$/is', $message, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * Briefing singkat: apa yang paling perlu dikerjakan Pak Darno hari ini.
     */
    public function priorityBriefing(): string
    {
        $needsPaymentCheck = Order::query()->where('payment_status', 'awaiting_verification')->count();
        $waitingDp = Order::query()->where('status', 'menunggu_dp')->where('payment_status', '!=', 'paid')->count();
        $dueSoon = Order::query()
            ->where('status', 'in_progress')
            ->whereNotNull('estimated_finish_date')
            ->whereDate('estimated_finish_date', '<=', today()->addDays(2))
            ->count();
        $notStarted = Order::query()->where('status', 'pending')->whereNull('start_date')->count();

        $lines = ['Briefing hari ini, Pak 🙏', ''];

        if ($needsPaymentCheck > 0) {
            $lines[] = '1. Cek '.$needsPaymentCheck.' bukti bayar yang masuk (kirim "bayar").';
        }

        if ($waitingDp > 0) {
            $lines[] = ($needsPaymentCheck > 0 ? '2' : '1').'. '.$waitingDp.' pesanan masih menunggu DP.';
        }

        if ($dueSoon > 0) {
            $lines[] = '• '.$dueSoon.' pesanan jatuh tempo dalam 2 hari ke depan.';
        }

        if ($notStarted > 0) {
            $lines[] = '• '.$notStarted.' pesanan belum punya jadwal mulai.';
        }

        if (count($lines) === 2) {
            $lines[] = 'Tidak ada yang mendesak. Semua pembayaran dan jadwal sudah bersih.';
        }

        $urgent = $this->planner->upcoming(3);

        if ($urgent !== []) {
            $lines[] = '';
            $lines[] = 'Tenggat terdekat:';

            foreach ($urgent as $order) {
                $lines[] = '• '.$order['order_code'].' — '.$order['customer_name']
                    .' ('.$this->statusLabel($order['status']).', selesai '.($order['finish_date'] ?? 'belum diatur').')';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Sapaan pembuka untuk Pak Darno.
     */
    public function adminGreeting(string $greeting = ''): string
    {
        $active = Order::query()->whereIn('status', Order::ACTIVE_STATUSES)->count();
        $needsCheck = Order::query()->where('payment_status', 'awaiting_verification')->count();
        $waitingDp = Order::query()->where('status', 'menunggu_dp')->where('payment_status', '!=', 'paid')->count();
        $salutation = str_contains($greeting, 'assalamualaikum')
            ? 'Waalaikumussalam'
            : (preg_match('/selamat\s+(pagi|siang|sore|malam)/', $greeting, $match)
                ? 'Selamat '.$match[1]
                : 'Halo');

        $lines = [
            $salutation.' Pak Darno 🙏',
            '',
            'Ringkasan cepat hari ini:',
            '• Pesanan aktif: '.$active,
            '• Bukti bayar perlu dicek: '.$needsCheck,
            '• Pesanan menunggu DP: '.$waitingDp,
            '• Sisa slot hari ini: tim inti '.$this->planner->availableToday(false)
                .' unit · perajin tetangga '.$this->planner->availableToday(true).' unit',
        ];

        $lines[] = '';
        $lines[] = 'Ada yang ingin dicek, Pak? Contohnya: "berapa orang pesan hari ini", "pesanan belum lunas", atau "apa yang harus dikerjakan?"';

        return implode("\n", $lines);
    }

    /**
     * Laporan penjualan/pemesanan berdasarkan data pesanan yang masuk.
     *
     * @param  array<int, string>  $textParts
     */
    public function salesReport(string $text): string
    {
        $today = today();
        $period = 'hari ini';

        if (preg_match('/\b(kemarin|kemaren)\b/', $text)) {
            $from = $today->copy()->subDay();
            $to = $from->copy();
            $period = 'kemarin';
        } elseif (preg_match('/\b(minggu ini|pekan ini)\b/', $text)) {
            $from = $today->copy()->startOfWeek();
            $to = $today->copy()->endOfDay();
            $period = 'minggu ini';
        } elseif (preg_match('/\b(bulan ini)\b/', $text)) {
            $from = $today->copy()->startOfMonth();
            $to = $today->copy()->endOfDay();
            $period = 'bulan ini';
        } else {
            $from = $today->copy();
            $to = $today->copy();
        }

        $orders = Order::query()
            ->with(['product', 'design'])
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            ->whereNotIn('status', ['rejected'])
            ->get();

        $people = $orders->map(function (Order $order): string {
            $phone = $this->normalisePhone((string) $order->customer_phone);

            return $phone !== '' ? $phone : mb_strtolower(trim($order->customer_name));
        })->filter()->unique()->count();

        $units = (int) $orders->sum('quantity');
        $paidOrders = $orders->where('payment_status', 'paid')->count();
        $completed = $orders->where('status', 'completed')->count();
        $bookedValue = $orders->sum(fn (Order $order): float => (float) ($order->total_price
            ?? (($order->product?->price ?? $order->design?->estimated_price ?? 0) * $order->quantity)));
        $paidValue = $orders->where('payment_status', 'paid')->sum(fn (Order $order): float => (float) ($order->total_price
            ?? (($order->product?->price ?? $order->design?->estimated_price ?? 0) * $order->quantity)));

        if ($orders->isEmpty()) {
            return 'Hari '.$period.' belum ada pesanan baru yang tercatat, Pak. Kalau ada pesanan masuk, nanti jumlahnya muncul di sini.';
        }

        $lines = [
            'Untuk '.$period.', ada '.$orders->count().' pesanan dari '.$people.' orang, total '.$units.' unit.',
            '• Nilai pesanan tercatat: Rp '.number_format((float) $bookedValue, 0, ',', '.'),
            '• Sudah dibayar lunas: '.$paidOrders.' pesanan (Rp '.number_format((float) $paidValue, 0, ',', '.').')',
            '• Sudah selesai dikerjakan: '.$completed.' pesanan',
        ];

        return implode("\n", $lines);
    }

    /**
     * Laporan pesanan dengan pembayaran yang belum lunas.
     */
    private function unpaidOrdersReport(): string
    {
        $orders = Order::query()
            ->with(['product', 'design'])
            ->whereIn('payment_status', ['unpaid', 'awaiting_verification'])
            ->whereNotIn('status', ['rejected'])
            ->latest()
            ->limit(6)
            ->get();

        if ($orders->isEmpty()) {
            return 'Pembayaran semua pesanan aktif sudah beres, Pak. Tidak ada yang menunggak.';
        }

        $lines = ['Ada '.$orders->count().' pesanan yang pembayarannya belum lunas:', ''];

        foreach ($orders as $order) {
            $lines[] = '• '.$order->order_code.' — '.$order->customer_name
                .' ('.$this->paymentLabel($order->payment_status).')';
        }

        $lines[] = '';
        $lines[] = 'Kirim "bayar" untuk melihat bukti transfer yang perlu diperiksa.';

        return implode("\n", $lines);
    }

    /**
     * Produk yang paling banyak dipesan dalam rentang yang diminta.
     */
    private function bestSellingProducts(string $text): string
    {
        $from = preg_match('/\b(bulan ini)\b/', $text)
            ? today()->startOfMonth()
            : (preg_match('/\b(minggu ini|pekan ini)\b/', $text) ? today()->startOfWeek() : today());
        $to = today()->endOfDay();

        $orders = Order::query()
            ->with(['product', 'design'])
            ->whereBetween('created_at', [$from->startOfDay(), $to])
            ->whereNotIn('status', ['rejected'])
            ->get();

        $ranking = $orders->groupBy(fn (Order $order): string => $order->product?->name
            ?? $order->design?->title
            ?? 'Desain custom')
            ->map(fn ($items): int => (int) $items->sum('quantity'))
            ->sortDesc()
            ->take(5);

        if ($ranking->isEmpty()) {
            return 'Belum ada pesanan produk yang tercatat untuk rentang waktu itu, Pak.';
        }

        $lines = ['Yang paling banyak dipesan ('.$orders->count().' pesanan):'];
        foreach ($ranking as $name => $quantity) {
            $lines[] = '• '.$name.' — '.$quantity.' unit';
        }

        return implode("\n", $lines);
    }

    /**
     * Jawaban aman untuk pertanyaan admin yang belum dikenali.
     */
    private function adminFallback(string $message): string
    {
        return 'Siap, Pak. Saya belum menangkap maksud pertanyaannya. Coba tanyakan dengan kalimat sederhana, misalnya:'
            ."\n• \"berapa orang pesan hari ini?\""
            ."\n• \"pesanan mana yang belum lunas?\""
            ."\n• \"produk apa yang paling laku minggu ini?\""
            ."\n• \"apa yang harus saya kerjakan hari ini?\""
            ."\n\nKetik \"menu\" untuk melihat semua yang bisa saya bantu.";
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

        // Pelanggan menyebutkan kode pesanan untuk mencantolkan bukti transfer.
        if (preg_match('/\b(?:pesan|order)\s+(ORD-[A-Z0-9]{6})\b/i', $message, $matches)) {
            return $this->linkOrderForProof(strtoupper($matches[1]));
        }

        return null;
    }

    /**
     * Pelanggan menyebutkan kode pesanan sebelum mengirim bukti transfer.
     */
    public function linkOrderForProof(string $orderCode): string
    {
        $order = Order::query()->where('order_code', $orderCode)->first();

        if (! $order) {
            return 'Kode pesanan '.$orderCode.' belum kami temukan. Coba cek lagi kode dari balasan pesanan sebelumnya ya Kak.';
        }

        $lines = [
            'Baik Kak, pesanan *'.$order->order_code.'* sudah saya tandai.',
            '• Item: '.($order->product?->name ?? $order->design?->title ?? 'Desain custom'),
            '• Jumlah: '.$order->quantity.' unit',
            '• Status: '.$this->statusLabel($order->status),
            '• Pembayaran: '.$this->paymentLabel($order->payment_status),
        ];

        if ($order->requires_dp && ! $order->isPaymentSettled()) {
            $lines[] = '• DP disyaratkan: Rp '.number_format((float) $order->dp_amount, 0, ',', '.')
                .' ('.($order->dp_percent ?? Order::DP_MIN_PERCENT).'%)';
        }

        $lines[] = '';
        $lines[] = 'Silakan kirim foto bukti transfernya sekarang ya Kak, langsung akan saya cantolkan ke pesanan ini.';

        return implode("\n", $lines);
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
            .'Pesanan di atas '.number_format(self::DP_THRESHOLD_UNITS, 0, ',', '.').' unit wajib DP '
            .Order::DP_MIN_PERCENT.'–'.Order::DP_MAX_PERCENT."%.\n"
            .'Setelah pesanan masuk, kode order akan dicatat dan Pak Darno mengonfirmasi nominal serta jadwalnya.';
    }

    /**
     * Apakah jumlah unit ini wajib DP.
     */
    public function requiresDownPayment(int $quantity): bool
    {
        return $quantity > self::DP_THRESHOLD_UNITS;
    }

    /**
     * Rincian syarat DP untuk pelanggan: persen, nominal, dan tahapannya.
     */
    public function downPaymentNote(int $quantity, float $unitPrice): string
    {
        $percent = Order::DP_MIN_PERCENT;
        $total = $quantity * $unitPrice;
        $dp = $total * $percent / 100;
        $threshold = number_format(self::DP_THRESHOLD_UNITS, 0, ',', '.');

        return implode("\n", [
            "Karena jumlah pesanannya {$quantity} unit (di atas {$threshold} unit), ada syarat DP dulu ya Kak:",
            '• Total pesanan: Rp '.number_format($total, 0, ',', '.'),
            '• DP minimal '.$percent.'–'.Order::DP_MAX_PERCENT.'%: Rp '.number_format($dp, 0, ',', '.'),
            '• Sisa pelunasan disepakati sebelum kirim',
            'Status pesanan: menunggu DP. Setelah bukti DP masuk, jadwal produksi baru kami kunci.',
        ]);
    }

    /**
     * Balasan untuk pelanggan yang mengirim foto bukti transfer.
     *
     * Bila fotonya tidak dikenali atau tidak terbaca, balasannya tidak butuh
     * pesanan — jadi pesanan boleh null.
     *
     * @param  array<string, mixed>  $reading
     */
    public function paymentProofNote(?Order $order, array $reading): string
    {
        if (! ($reading['looks_like_transfer_proof'] ?? false)) {
            return "Terima kasih Kak, tapi gambar itu belum kami kenali sebagai bukti transfer.\n"
                .'Mohon kirim ulang foto/screenshot bukti transfernya ya (pastikan nominal dan tanggalnya terlihat).';
        }

        if (! ($reading['is_readable'] ?? false)) {
            $reason = ! empty($reading['notes']) ? ' ('.$reading['notes'].')' : '';

            return "Terima kasih Kak, bukti transfernya sudah masuk.\n"
                .'Sayangnya gambarnya masih kurang jelas terbaca'.$reason.".\n"
                .'Mohon kirim ulang foto yang lebih terang dan tidak terpotong supaya bisa kami cek cepat.';
        }

        if ($order === null) {
            return "Terima kasih Kak, bukti transfernya terbaca jelas.\n"
                .'Tapi saya belum menemukan pesanan aktif yang cocok dari nomor ini. Mohon balas dengan kode pesanannya ya, contoh: pesan ORD-ABC123.';
        }

        $lines = [
            'Terima kasih Kak, bukti transfernya sudah kami terima dan sudah saya teruskan ke Pak Darno untuk dicek.',
            '',
        ];

        $lines[] = '• Pesanan: '.$order->order_code;
        if (! empty($reading['amount'])) {
            $lines[] = '• Nominal terbaca: Rp '.number_format((float) $reading['amount'], 0, ',', '.');
        }
        if (! empty($reading['bank'])) {
            $lines[] = '• Bank: '.$reading['bank'];
        }
        if (! empty($reading['transfer_date'])) {
            $lines[] = '• Tanggal: '.$reading['transfer_date'];
        }
        $lines[] = '';

        if ($order->requires_dp && ! $order->isPaymentSettled()) {
            $lines[] = 'Catatan: DP yang disyaratkan Rp '.number_format((float) $order->dp_amount, 0, ',', '.')
                .' ('.($order->dp_percent ?? Order::DP_MIN_PERCENT).'% dari Rp '
                .number_format((float) $order->total_price, 0, ',', '.').').';
        }

        $lines[] = 'Status: bukti tercatat, menunggu verifikasi Pak Darno. Kami kabari lagi ya Kak begitu sudah dicek.';

        return implode("\n", $lines);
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
            '• bayar — cara pembayaran dan syarat DP',
            '• pesan ORD-XXXXXX — cantolkan bukti transfer ke pesanan',
            '• Kirim deskripsi seperti "vas tinggi 45 cm warna terakota" untuk dibuatkan desain 3D',
            '• Kirim tautan /preview/GD-XXXXXX untuk memesan desain yang sudah ada',
            '• Kirim foto bukti transfer untuk kami verifikasi',
        ]);
    }

    /**
     * Menu perintah ringkas untuk Pak Darno.
     */
    public function adminMenu(): string
    {
        return implode("\n", [
            'Perintah Pak Darno:',
            '',
            'Melihat keadaan bengkel:',
            '• prioritas — briefing: apa yang harus dikerjakan hari ini',
            '• rekap — jumlah pesanan per status',
            '• pesanan — antrean pesanan terdekat',
            '• slot — kapasitas dan sisa slot hari ini',
            '• bayar — bukti bayar & DP yang menunggu',
            '• order ORD-XXXXXX — detail satu pesanan',
            '',
            'Mengubah pesanan:',
            '• proses ORD-XXXXXX — tandai sedang dikerjakan',
            '• selesai ORD-XXXXXX — tandai selesai (pembeli otomatis dikabari)',
            '• tolak ORD-XXXXXX — tandai ditolak (pembeli otomatis dikabari)',
            '• sudah bayar ORD-XXXXXX — pembayaran sah, DP lolos',
            '• tolak bayar ORD-XXXXXX — bukti bayar tidak sah',
            '• kapasitas inti 30 — ubah kuota harian tim inti',
            '• kapasitas tetangga 20 — ubah kuota harian perajin tetangga',
            '',
            'Contoh tanya dengan bahasa biasa:',
            '• "sudah laku berapa ya hari ini?"',
            '• "berapa orang yang pesan minggu ini?"',
            '• "produk apa yang paling laku?"',
            '• "pesanan mana yang belum lunas?"',
            '',
            'Kirim pesan ke pembeli (ditulis bebas):',
            '• kabari pembeli ORD-XXXXXX bahwa pesanan sudah siap diambil',
            '• kirim ke 628123456789 bahwa ongkir menyusul ya Kak',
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
        $activeUnits = Order::query()->whereIn('status', Order::ACTIVE_STATUSES)->sum('quantity');
        $awaitingPayment = Order::query()->where('payment_status', 'awaiting_verification')->count();
        $lines = [
            'Rekap pesanan bengkel',
            '',
            '• Menunggu: '.$counts['pending'].' pesanan',
            '• Menunggu DP: '.$counts['menunggu_dp'].' pesanan',
            '• Diproses: '.$counts['in_progress'].' pesanan',
            '• Selesai: '.$counts['completed'].' pesanan',
            '• Ditolak: '.$counts['rejected'].' pesanan',
            '',
            'Unit aktif dikerjakan: '.(int) $activeUnits.' unit',
        ];

        if ($awaitingPayment > 0) {
            $lines[] = 'Bukti bayar perlu dicek: '.$awaitingPayment.' pesanan (kirim "bayar").';
        }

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
                .' · '.$this->paymentLabel($order['payment_status'] ?? 'unpaid')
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

        $lines = [
            'Pesanan '.$order->order_code,
            'Pelanggan: '.$order->customer_name.' ('.($order->customer_phone ?? 'tanpa nomor').')',
            'Item: '.$item,
            'Jumlah: '.$order->quantity.' unit · inti '.$order->core_team_units.' · tetangga '.$order->neighbor_units,
            'Status pesanan: '.$this->statusLabel($order->status),
            'Status pembayaran: '.$this->paymentLabel($order->payment_status),
            'Mulai: '.($order->start_date?->format('d-m-Y') ?? 'belum diatur'),
            'Selesai: '.($order->estimated_finish_date?->format('d-m-Y') ?? 'belum diatur'),
            'Catatan kirim: '.$order->warranty_note,
        ];

        if ($order->requires_dp) {
            $lines[] = 'Wajib DP: '.($order->dp_percent ?? Order::DP_MIN_PERCENT).'%'
                .' = Rp '.number_format((float) $order->dp_amount, 0, ',', '.')
                .' dari total Rp '.number_format((float) $order->total_price, 0, ',', '.');
        }

        if ($order->payment_note) {
            $lines[] = 'Catatan pembayaran: '.$order->payment_note;
        }

        return implode("\n", $lines);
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

        // Pembeli ikut dikabari saat pesanan selesai/ditolak.
        $notified = app(OrderNotifier::class)->notifyStatus($order->fresh(), $status);

        $reply = 'Pesanan '.$orderCode.' diperbarui menjadi '.$this->statusLabel($status).'.';

        if ($notified) {
            $reply .= "\nPembeli (".$order->customer_name.') sudah otomatis kami kabari lewat WhatsApp.';
        }

        return $reply.' Dashboard sudah ikut diperbarui.';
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

    private function detectPaymentAction(string $lowercaseMessage): ?string
    {
        foreach (self::PAYMENT_ACTIONS as $keyword => $status) {
            if (str_contains($lowercaseMessage, $keyword)) {
                return $status;
            }
        }

        return null;
    }

    /**
     * Daftar pesanan yang menunggu dicek Pak Darno: bukti bayar dan DP.
     */
    public function paymentQueue(): string
    {
        $awaiting = Order::query()
            ->where('payment_status', 'awaiting_verification')
            ->orderBy('id')
            ->limit(6)
            ->get();

        $waitingDp = Order::query()
            ->where('status', 'menunggu_dp')
            ->where('payment_status', '!=', 'paid')
            ->orderBy('id')
            ->limit(6)
            ->get();

        if ($awaiting->isEmpty() && $waitingDp->isEmpty()) {
            return 'Tidak ada bukti bayar atau DP yang menunggu. Semua pembayaran sudah bersih.';
        }

        $lines = ['Perlu dicek pembayaran', ''];

        if ($awaiting->isNotEmpty()) {
            $lines[] = 'Bukti bayar masuk (menunggu verifikasi):';
            foreach ($awaiting as $order) {
                $lines[] = '• '.$order->order_code.' — '.$order->customer_name
                    .' · '.$this->paymentLabel($order->payment_status);
                if ($order->payment_note) {
                    $lines[] = '   Bacaan AI: '.$order->payment_note;
                }
                $lines[] = '   Balas: sudah bayar '.$order->order_code.'  /  tolak bayar '.$order->order_code;
            }
            $lines[] = '';
        }

        if ($waitingDp->isNotEmpty()) {
            $lines[] = 'Menunggu DP:';
            foreach ($waitingDp as $order) {
                $lines[] = '• '.$order->order_code.' — '.$order->customer_name
                    .' · '.$order->quantity.' unit · DP '.($order->dp_percent ?? Order::DP_MIN_PERCENT).'%'
                    .' = Rp '.number_format((float) $order->dp_amount, 0, ',', '.');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Pak Darno menandai status pembayaran; status pesanan ikut menyesuaikan.
     */
    public function updatePaymentStatus(string $orderCode, string $paymentStatus): string
    {
        $order = Order::query()->where('order_code', $orderCode)->first();

        if (! $order) {
            return 'Pesanan '.$orderCode.' tidak ditemukan. Kirim "bayar" untuk melihat daftar yang menunggu.';
        }

        $fields = ['payment_status' => $paymentStatus];

        if ($paymentStatus === 'paid') {
            $fields['payment_note'] = trim(($order->payment_note ? $order->payment_note."\n" : '').'Diverifikasi manual oleh Pak Darno.');
            // Pesanan yang tertahan menunggu DP otomatis lanjut ke antrean produksi.
            if ($order->status === 'menunggu_dp') {
                $fields['status'] = 'pending';
            }
        }

        $order->update($fields);

        $reply = 'Pesanan '.$order->order_code.' — pembayaran ditandai "'.$this->paymentLabel($paymentStatus).'".';

        if (isset($fields['status'])) {
            $reply .= "\nKarena DP sudah masuk, status pesanan otomatis berubah dari Menunggu DP menjadi Menunggu.";
        }

        return $reply.' Dashboard sudah ikut diperbarui.';
    }

    private function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /**
     * Label status pembayaran untuk dipakai layanan lain (mis. OrderNotifier).
     */
    public function paymentLabelFor(string $status): string
    {
        return $this->paymentLabel($status);
    }

    private function paymentLabel(string $status): string
    {
        return self::PAYMENT_LABELS[$status] ?? $status;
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
