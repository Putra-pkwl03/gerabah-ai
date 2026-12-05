<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ShopSetting;

/**
 * Pemberitahuan otomatis ke pembeli.
 *
 * Saat pesanan berpindah ke status tertentu (mis. selesai), bot mengirim kabar
 * ke nomor pembeli. Pesan dibuat sekali per perubahan status, jadi tombol
 * simpan berulang atau perubahan dari dashboard maupun chat tidak mengirim
 * pesan dobel.
 */
class OrderNotifier
{
    public function __construct(
        private FonnteClient $client,
        private CapacityPlanner $planner,
        private WorkshopAssistant $assistant,
    ) {}

    /**
     * Kirim kabar bila status baru ini memang punya pemberitahuan.
     *
     * @return bool true bila pesan benar-benar terkirim.
     */
    public function notifyStatus(Order $order, string $status): bool
    {
        if (! $this->shouldNotify($status) || $order->notified_status === $status) {
            return false;
        }

        $phone = $this->normalisePhone((string) $order->customer_phone);

        if ($phone === '') {
            return false;
        }

        $sent = $this->client->send($phone, $this->statusMessage($order, $status));

        if ($sent) {
            $order->forceFill(['notified_status' => $status, 'notified_at' => now()])->save();
        }

        return $sent;
    }

    /**
     * Pemberitahuan langsung saat gambar bukti bayar dicantolkan ke pesanan.
     *
     * Dipakai bila pembeli berkomentar sebelum mengirim foto, sehingga ia tetap
     * dapat kabar bahwa buktinya sudah masuk meski pesan fotonya terpisah.
     */
    public function confirmProofReceived(Order $order): bool
    {
        $phone = $this->normalisePhone((string) $order->customer_phone);

        if ($phone === '') {
            return false;
        }

        $lines = [
            'Terima kasih Kak 🙏 Bukti transfernya sudah kami terima.',
            '• Pesanan: '.$order->order_code,
            '• Status pembayaran: '.$this->assistant->paymentLabelFor($order->payment_status),
        ];

        if ($order->requires_dp && ! $order->isPaymentSettled()) {
            $lines[] = '• DP disyaratkan: Rp '.number_format((float) $order->dp_amount, 0, ',', '.')
                .' ('.($order->dp_percent ?? Order::DP_MIN_PERCENT).'%)';
        }

        $lines[] = '';
        $lines[] = 'Bukti ini sedang menunggu pemeriksaan Pak Darno, nanti kami kabari lagi ya Kak.';

        return $this->client->send($phone, implode("\n", $lines));
    }

    /**
     * Kabar untuk Pak Darno bahwa ada bukti bayar baru yang perlu dicek.
     */
    public function notifyAdminProof(Order $order, array $reading): bool
    {
        $amount = ! empty($reading['amount'])
            ? 'Rp '.number_format((float) $reading['amount'], 0, ',', '.')
            : 'tidak terbaca';

        $lines = [
            '💰 Bukti bayar baru masuk',
            '• Pesanan: '.$order->order_code,
            '• Pelanggan: '.$order->customer_name,
            '• Nominal terbaca: '.$amount,
        ];

        if ($order->requires_dp) {
            $lines[] = '• Wajib DP: '.($order->dp_percent ?? Order::DP_MIN_PERCENT).'% = Rp '
                .number_format((float) $order->dp_amount, 0, ',', '.');
        }

        $lines[] = '';
        $lines[] = 'Balas: sudah bayar '.$order->order_code.'  /  tolak bayar '.$order->order_code;

        return $this->client->notifyAdmin(implode("\n", $lines));
    }

    private function shouldNotify(string $status): bool
    {
        return in_array($status, ['completed', 'rejected'], true);
    }

    private function statusMessage(Order $order, string $status): string
    {
        $item = $order->product?->name ?? $order->design?->title ?? 'gerabah pesananmu';
        $settings = ShopSetting::query()
            ->whereIn('key', ['shipping_warranty_policy', 'workshop_address', 'dp_policy'])
            ->pluck('value', 'key');

        if ($status === 'completed') {
            $lines = [
                'Kabar baik Kak! 🎉 Pesanan *'.$item.'* sudah selesai dikerjakan.',
                '',
                '• Kode pesanan: '.$order->order_code,
                '• Jumlah: '.$order->quantity.' unit',
            ];

            $lines[] = '';
            $lines[] = 'Barang dibungkus berlapis sebelum dikirim ya Kak.';
            $lines[] = 'Catatan penting: '.($settings['shipping_warranty_policy'] ?? 'tanpa garansi pecah selama pengiriman.');

            if (! empty($settings['workshop_address'])) {
                $lines[] = 'Silakan ambil di bengkel ('.$settings['workshop_address'].') atau balas chat ini untuk atur pengiriman.';
            }

            $lines[] = '';
            $lines[] = 'Terima kasih sudah memesan di Gerabah Darno 🙏';

            return implode("\n", $lines);
        }

        $lines = [
            'Mohon maaf Kak 🙏 Pesanan *'.$item.'* ('.$order->order_code.') belum bisa kami lanjutkan.',
            '',
            'Sisa slot hari ini: tim inti '.$this->planner->availableToday(false)
                .' unit · perajin tetangga '.$this->planner->availableToday(true).' unit.',
        ];

        $lines[] = 'Balas chat ini kalau ingin mencari bentuk, ukuran, atau jumlah lain — kami bantu carikan.';

        return implode("\n", $lines);
    }

    /**
     * Samakan format nomor pelanggan ke 62xxxxxxxxxx.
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

        return str_starts_with($digits, '62') ? $digits : '62'.$digits;
    }
}
