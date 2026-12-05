<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Services\CapacityPlanner;
use App\Services\CustomerQaService;
use App\Services\DesignGenerationService;
use App\Services\FonnteClient;
use App\Services\OrderNotifier;
use App\Services\PaymentProofVerifier;
use App\Services\WorkshopAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class FonnteWebhookController extends Controller
{
    public function __construct(
        private CapacityPlanner $planner,
        private WorkshopAssistant $assistant,
        private FonnteClient $fonnte,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $webhookSecret = (string) config('services.fonnte.webhook_secret');
        $providedSecret = (string) $request->query('key');

        if ($webhookSecret === '' || $providedSecret === '' || ! hash_equals($webhookSecret, $providedSecret)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $payload = $request->validate([
            'sender' => ['required', 'string', 'max:32'],
            'message' => ['nullable', 'string', 'max:60000'],
            'text' => ['nullable', 'string', 'max:60000'],
            'url' => ['nullable', 'string', 'max:2048'],
            'image' => ['nullable', 'string', 'max:2048'],
            'media' => ['nullable', 'string', 'max:2048'],
            'file' => ['nullable', 'string', 'max:2048'],
            'attachment' => ['nullable', 'string', 'max:2048'],
            'filename' => ['nullable', 'string', 'max:255'],
            'extension' => ['nullable', 'string', 'max:16'],
            'inboxid' => ['nullable'],
            'name' => ['nullable', 'string', 'max:160'],
        ]);

        $sender = preg_replace('/\D+/', '', $payload['sender']) ?? '';
        $message = trim((string) ($payload['message'] ?? $payload['text'] ?? ''));
        $mediaUrl = $this->resolveMediaUrl($payload, $message);

        if ($sender === '' || ($message === '' && $mediaUrl === '')) {
            return response()->json(['message' => 'A sender and a message or media are required.'], 422);
        }

        $deviceNumber = preg_replace('/\D+/', '', (string) config('services.fonnte.device_number')) ?? '';

        if ($deviceNumber !== '' && $sender === $deviceNumber) {
            return response()->json(['status' => 'ignored']);
        }

        Log::info('Fonnte webhook received a message', [
            'sender' => $sender,
            'message_length' => mb_strlen($message),
            'has_media' => $mediaUrl !== '',
            'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
            'payload_keys' => array_keys($payload),
            'extension' => $payload['extension'] ?? null,
            'inboxid' => $payload['inboxid'] ?? null,
        ]);

        $inboxId = $payload['inboxid'] ?? null;

        if (in_array(mb_strtolower($message), ['tes', 'test'], true)) {
            return $this->sendReply($sender, 'Tes berhasil. Webhook Laravel menerima pesan dan sedang membalas lewat Fonnte.', $inboxId);
        }

        // Alur D — perintah ringkas Pak Darno dari WhatsApp.
        if ($this->assistant->isAdmin($sender)) {
            $adminReply = $this->assistant->adminReply($message);

            if ($adminReply !== null) {
                return $this->sendReply($sender, $adminReply, $inboxId);
            }
        }

        // Bukti pembayaran: pelanggan mengirim foto/screenshot transfer.
        if ($mediaUrl !== '') {
            return $this->handlePaymentProof($sender, $message, $mediaUrl, $payload);
        }

        // Alur B — pesanan yang membawa tautan/kode desain unik.
        // Kode desain yang dipakai untuk BERTANYA tidak boleh dicatat sebagai pesanan.
        if (preg_match('/\b(GD|WA)-[A-Z0-9]{6}\b/i', $message, $matches)
            && $this->looksLikeOrderIntent($message)) {
            return $this->createPreviewOrder($sender, $message, strtoupper($matches[0]), $payload);
        }

        // Alur A — pesanan dari tombol produk di halaman katalog.
        if (preg_match('/\bslug produk\s*:\s*([a-z0-9][a-z0-9-]*)/i', $message, $matches)) {
            return $this->createProductOrder($sender, $message, strtolower($matches[1]), $payload);
        }

        // Alur A — tanya katalog, slot, alamat bengkel, kebijakan kirim, dan pembayaran.
        $customerReply = $this->assistant->customerReply($message);

        if ($customerReply !== null) {
            return $this->sendReply($sender, $customerReply, $inboxId);
        }

        // Bukan permintaan desain baru: jawab sebagai pertanyaan, terbatas pada data bengkel.
        if (! $this->looksLikeDesignRequest($message)) {
            return $this->answerQuestion($sender, $message, $inboxId);
        }

        // Sedang memproses AI: kirim ack singkat dulu supaya pelanggan tidak menunggu senyap.
        $this->trySendMessage(
            $sender,
            'Baik Kak, deskripsi desainnya sedang saya bentuk dulu ya... mohon tunggu sebentar 🙏',
            $inboxId,
        );

        try {
            $generated = app(DesignGenerationService::class)->generate($message, 'gemini');
            $params = $generated['parameters'];

            do {
                $code = 'WA-'.Str::upper(Str::random(6));
            } while (Design3d::query()->where('design_code', $code)->exists());

            $design = Design3d::query()->create([
                'design_code' => $code,
                'source' => 'wa_customer',
                'ai_provider' => $generated['provider'],
                'ai_model' => $generated['model'],
                'title' => $params['title'],
                'prompt_text' => $message,
                'params_json' => $params,
                'estimated_price' => (int) $params['estimated_price_idr'],
                'est_minutes_per_unit' => (int) $params['estimated_minutes_per_unit'],
            ]);

            $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$design->design_code;
            $reply = implode("\n", [
                'Selesai Kak! 🙏 Desain 3D *'.$design->title.'* sudah jadi.',
                '',
                '• Kode desain: *'.$design->design_code.'*',
                '• Estimasi harga: Rp '.number_format((float) $design->estimated_price, 0, ',', '.'),
                '• Estimasi waktu: '.$design->est_minutes_per_unit.' menit',
                '',
                'Lihat dan putar desainnya di sini:',
                $previewUrl,
                '',
                'Kalau bentuknya sudah pas, klik tombol pesan di halaman itu, atau kirim kode '.$design->design_code.' ke chat ini untuk mencatat pesanan.',
            ]);

            return $this->sendReply($sender, $reply, $inboxId);
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Fonnte design generation failed.', ['exception' => $exception->getMessage()]);

            return $this->sendReply(
                $sender,
                "Maaf Kak, desainnya belum berhasil kami bentuk 😔\n"
                .'Coba kirim deskripsi yang sedikit lebih singkat, atau ulangi lagi sebentar ya.',
                $inboxId,
            );
        }
    }

    /**
     * Apakah pesan ini benar-benar niat memesan (bukan sekadar bertanya).
     *
     * Pesan dari tombol di halaman /preview selalu membawa tautan preview, jadi
     * itu sudah cukup sebagai bukti niat pesan. Kode desain yang disebut sambil
     * bertanya (tanpa tautan) tidak dianggap pesanan.
     */
    private function looksLikeOrderIntent(string $message): bool
    {
        if (preg_match('/\/preview\/[A-Z0-9-]+/i', $message)) {
            return true;
        }

        if (preg_match('/\b(pesan|pesanan|memesan|order|beli|membeli|pembelian|minta|ambil|booking|jadwalkan|jumlah|qty|quantity)\b/i', $message)) {
            return true;
        }

        if (preg_match('/\b\d{1,5}\s*(?:unit|buah|pcs|biji)\b/i', $message)) {
            return true;
        }

        // Pertanyaan jelas tanpa niat pesan.
        return false;
    }

    /**
     * Apakah pesan ini permintaan membuat desain 3D baru (bukan pertanyaan).
     */
    private function looksLikeDesignRequest(string $message): bool
    {
        if (! preg_match('/\b(vas|kendi|mangkuk|pot|guci|gerabah|tembikar)\b/i', $message)) {
            return false;
        }

        // Ada niat membuat/mendesain, atau menyebut ukuran/detail warna.
        if (preg_match('/\b(mau|ingin|pengen|bikin|buat|buatkan|desain|rancang|pesan|custom)\b/i', $message)) {
            return true;
        }

        return (bool) preg_match('/\b\d{1,3}\s*cm\b|#[0-9a-f]{6}\b|\bwarna\s+[a-z]+/i', $message);
    }

    /**
     * Jawab pertanyaan bebas pelanggan memakai AI yang dibatasi data bengkel.
     */
    private function answerQuestion(string $sender, string $message, mixed $inboxId): JsonResponse
    {
        $service = app(CustomerQaService::class);

        // Pelanggan mungkin sedang membicarakan satu desain; sertakan datanya.
        $designCode = null;
        if (preg_match('/\b(?:GD|WA)-[A-Z0-9]{6}\b/i', $message, $matches)) {
            $designCode = strtoupper($matches[0]);
        }

        $this->trySendMessage(
            $sender,
            'Sebentar ya Kak, saya cek datanya dulu... 🙏',
            $inboxId,
        );

        $answer = $service->answer($message, $designCode);

        return $this->sendReply($sender, $answer ?? $service->fallbackAnswer(), $inboxId);
    }

    /**
     * Alur B — pelanggan membawa URL unik desain dari halaman /preview/{code}.
     */
    private function createPreviewOrder(string $sender, string $message, string $designCode, array $payload): JsonResponse
    {
        $design = Design3d::query()->where('design_code', $designCode)->first();

        if (! $design) {
            return $this->sendReply(
                $sender,
                "Kode desain {$designCode} belum kami temukan. Mohon cek lagi tautan previewnya, atau kirim ulang pesan dari halaman desain ya.",
                $payload['inboxid'] ?? null,
            );
        }

        $quantity = $this->quantityFrom($message);
        $unitPrice = (float) $design->estimated_price;
        $plan = $this->planner->plan($quantity, (int) $design->est_minutes_per_unit);
        $settings = $this->shopSettings();
        $warrantyNote = $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman';
        $payment = $this->paymentFields($quantity, $unitPrice);

        $order = Order::query()->create([
            'order_code' => $this->nextOrderCode(),
            'customer_name' => trim((string) ($payload['name'] ?? '')) ?: 'Pelanggan WhatsApp',
            'customer_phone' => $sender,
            'design_3d_id' => $design->id,
            'quantity' => $quantity,
            'core_team_units' => $plan['core'],
            'neighbor_units' => $plan['neighbor'],
            'start_date' => $plan['scheduled'] ? $plan['start_date'] : null,
            'estimated_finish_date' => $plan['scheduled'] ? $plan['finish_date'] : null,
            'status' => $payment['status'],
            'warranty_note' => $warrantyNote,
            'notes' => 'Permintaan WhatsApp dari preview '.$designCode.': '.$message,
            ...$payment['fields'],
        ]);

        $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$design->design_code;
        $unitPriceText = 'Rp '.number_format($unitPrice, 0, ',', '.');

        $lines = [
            'Terima kasih Kak 🙏 Pesanan desain *'.$design->title.'* sudah kami catat.',
            '',
            '• Kode pesanan: *'.$order->order_code.'*',
            '• Jumlah: '.$quantity.' unit',
            '• Harga: '.$unitPriceText.' per unit',
            '• Estimasi waktu: '.$design->est_minutes_per_unit.' menit/unit',
            '• '.$this->planner->splitNote($plan),
        ];

        if ($plan['scheduled']) {
            $lines[] = '• Perkiraan selesai: '.$plan['finish_date']->format('d-m-Y');
        }

        if ($payment['note'] !== null) {
            $lines[] = '';
            $lines[] = $payment['note'];
        }

        $lines[] = '';
        $lines[] = 'Catatan pengiriman: '.$warrantyNote;
        $lines[] = 'Lihat desain: '.$previewUrl;
        $lines[] = '';
        $lines[] = 'Kalau ingin kirim bukti transfer, cukup kirim fotonya ke chat ini dan sebut kode '.$order->order_code.' ya Kak.';

        return $this->sendReply($sender, implode("\n", $lines), $payload['inboxid'] ?? null);
    }

    /**
     * Alur A — pelanggan menekan tombol pesan pada produk katalog.
     */
    private function createProductOrder(string $sender, string $message, string $productSlug, array $payload): JsonResponse
    {
        $product = Product::query()
            ->where('slug', $productSlug)
            ->where('is_active', true)
            ->with('design')
            ->first();

        if (! $product) {
            return $this->sendReply(
                $sender,
                'Produknya belum kami temukan atau sedang tidak aktif. Kirim "katalog" untuk melihat daftar terbaru ya Kak.',
                $payload['inboxid'] ?? null,
            );
        }

        $quantity = $this->quantityFrom($message);
        $unitPrice = (float) $product->price;
        $plan = $this->planner->plan($quantity, (int) $product->est_minutes_per_unit);
        $settings = $this->shopSettings();
        $warrantyNote = $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman';
        $payment = $this->paymentFields($quantity, $unitPrice);

        $order = Order::query()->create([
            'order_code' => $this->nextOrderCode(),
            'customer_name' => trim((string) ($payload['name'] ?? '')) ?: 'Pelanggan WhatsApp',
            'customer_phone' => $sender,
            'product_id' => $product->id,
            'design_3d_id' => $product->design_3d_id,
            'quantity' => $quantity,
            'core_team_units' => $plan['core'],
            'neighbor_units' => $plan['neighbor'],
            'start_date' => $plan['scheduled'] ? $plan['start_date'] : null,
            'estimated_finish_date' => $plan['scheduled'] ? $plan['finish_date'] : null,
            'status' => $payment['status'],
            'warranty_note' => $warrantyNote,
            'notes' => 'Permintaan pembelian dari katalog WhatsApp ('.$product->slug.'): '.$message,
            ...$payment['fields'],
        ]);

        $priceMessage = $unitPrice > 0
            ? '• Harga terbaru: Rp '.number_format($unitPrice, 0, ',', '.').' per unit'
            : '• Harga akan dikonfirmasi oleh bengkel.';
        $lines = [
            'Terima kasih Kak 🙏 Pesanan *'.$product->name.'* sudah kami catat.',
            '',
            '• Kode pesanan: *'.$order->order_code.'*',
            '• Jumlah: '.$quantity.' unit',
            $priceMessage,
            '• Estimasi produksi: '.$product->est_minutes_per_unit.' menit/unit',
            '• '.$this->planner->splitNote($plan),
        ];

        if ($plan['scheduled']) {
            $lines[] = '• Perkiraan selesai: '.$plan['finish_date']->format('d-m-Y');
        }

        if (! empty($settings['dp_policy'])) {
            $lines[] = '• Pembayaran: '.$settings['dp_policy'];
        }

        if ($payment['note'] !== null) {
            $lines[] = '';
            $lines[] = $payment['note'];
        }

        $lines[] = '';
        $lines[] = 'Catatan pengiriman: '.$warrantyNote;

        if (! empty($settings['workshop_address'])) {
            $lines[] = 'Lokasi bengkel: '.$settings['workshop_address'];
        }

        if ($product->design?->design_code) {
            $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$product->design->design_code;
            $lines[] = 'Lihat desain: '.$previewUrl;
        }

        $lines[] = '';
        $lines[] = 'Kalau ingin kirim bukti transfer, cukup kirim fotonya ke chat ini dan sebut kode '.$order->order_code.' ya Kak.';

        return $this->sendReply($sender, implode("\n", $lines), $payload['inboxid'] ?? null);
    }

    /**
     * Ambil jumlah unit dari pesan pelanggan, mis. "jumlah: 12" atau "12 buah".
     */
    private function quantityFrom(string $message): int
    {
        if (preg_match('/\b(?:jumlah|qty|quantity)\s*[:=]?\s*(\d{1,5})\b/i', $message, $matches)) {
            return max(1, min(10000, (int) $matches[1]));
        }

        if (preg_match('/\b(\d{1,5})\s*(?:unit|buah|pcs|biji)\b/i', $message, $matches)) {
            return max(1, min(10000, (int) $matches[1]));
        }

        return 1;
    }

    /**
     * Aturan pesanan besar: di atas 1000 unit wajib DP 50–60%.
     * Status awal jadi `menunggu_dp` sampai Pak Darno memverifikasi pembayaran.
     *
     * @return array{status: string, fields: array<string, mixed>, note: string|null}
     */
    private function paymentFields(int $quantity, float $unitPrice): array
    {
        $total = $quantity * $unitPrice;

        if ($quantity <= Order::DP_THRESHOLD_UNITS) {
            return [
                'status' => 'pending',
                'fields' => [
                    'requires_dp' => false,
                    'dp_percent' => null,
                    'total_price' => $total,
                    'dp_amount' => null,
                    'payment_status' => 'unpaid',
                ],
                'note' => null,
            ];
        }

        $percent = Order::DP_MIN_PERCENT;
        $dpAmount = $total * $percent / 100;

        return [
            'status' => 'menunggu_dp',
            'fields' => [
                'requires_dp' => true,
                'dp_percent' => $percent,
                'total_price' => $total,
                'dp_amount' => $dpAmount,
                'payment_status' => 'unpaid',
            ],
            'note' => $this->assistant->downPaymentNote($quantity, $unitPrice),
        ];
    }

    /**
     * Pelanggan mengirim foto/screenshot bukti transfer.
     */
    private function handlePaymentProof(string $sender, string $message, string $mediaUrl, array $payload): JsonResponse
    {
        $inboxId = $payload['inboxid'] ?? null;
        $order = $this->resolveOrderForProof($sender, $message);

        $this->trySendMessage(
            $sender,
            'Baik Kak, bukti transfernya sedang saya baca dulu ya... mohon tunggu sebentar 🙏',
            $inboxId,
        );

        try {
            $reading = app(PaymentProofVerifier::class)->read($mediaUrl);
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Payment proof reading failed.', ['exception' => $exception->getMessage()]);

            if ($order) {
                $order->update([
                    'payment_status' => 'awaiting_verification',
                    'payment_proof_url' => $mediaUrl,
                    'payment_note' => 'Bukti diterima, tetapi belum bisa dibaca otomatis. Mohon cek manual.',
                ]);

                return $this->sendReply(
                    $sender,
                    "Terima kasih Kak, bukti transfernya sudah kami simpan untuk pesanan {$order->order_code}.\n"
                    .'Sistem belum bisa membaca isinya, jadi Pak Darno akan mengecek manual ya.',
                    $inboxId,
                );
            }

            return $this->sendReply(
                $sender,
                "Terima kasih Kak, fotonya sudah kami terima. Sebutkan kode pesanannya ya (contoh: {$sender} → \"pesan ORD-ABC123\") supaya bukti ini tercatat benar.",
                $inboxId,
            );
        }

        $reply = $order
            ? $this->recordProof($order, $reading, $mediaUrl)
            : $this->assistant->paymentProofNote(null, $reading);

        return $this->sendReply($sender, $reply, $inboxId);
    }

    /**
     * Simpan hasil bacaan bukti dan tandai untuk verifikasi Pak Darno.
     *
     * @param  array<string, mixed>  $reading
     */
    private function recordProof(Order $order, array $reading, string $mediaUrl): string
    {
        $looksLikeProof = (bool) ($reading['looks_like_transfer_proof'] ?? false);

        $order->update([
            'payment_status' => $looksLikeProof ? 'awaiting_verification' : 'rejected',
            'payment_proof_url' => $mediaUrl,
            'payment_note' => $this->proofSummary($reading),
        ]);

        $order = $order->fresh();
        $notifier = app(OrderNotifier::class);

        // Pembeli dapat konfirmasi, Pak Darno dapat antrean untuk dicek.
        $notifier->confirmProofReceived($order);

        if ($looksLikeProof) {
            $notifier->notifyAdminProof($order, $reading);
        }

        return $this->assistant->paymentProofNote($order, $reading);
    }

    /**
     * Ringkasan bacaan AI yang disimpan di kolom payment_note.
     *
     * @param  array<string, mixed>  $reading
     */
    private function proofSummary(array $reading): string
    {
        $parts = [];

        if (! empty($reading['amount'])) {
            $parts[] = 'Nominal Rp '.number_format((float) $reading['amount'], 0, ',', '.');
        }
        if (! empty($reading['bank'])) {
            $parts[] = 'Bank '.$reading['bank'];
        }
        if (! empty($reading['transfer_date'])) {
            $parts[] = 'Tanggal '.$reading['transfer_date'];
        }
        $parts[] = 'Keterbacaan '.$reading['confidence'];
        $parts[] = $reading['is_readable'] ? 'terbaca' : 'kurang jelas';

        $summary = 'Bacaan AI: '.implode(' · ', $parts).'.';

        if (! empty($reading['notes'])) {
            $summary .= ' Catatan: '.$reading['notes'];
        }

        return $summary;
    }

    /**
     * Cari pesanan yang dimaksud: dari kode di pesan, atau dari nomor pengirim.
     */
    private function resolveOrderForProof(string $sender, string $message): ?Order
    {
        if (preg_match('/\b(ORD-[A-Z0-9]{6})\b/i', $message, $matches)) {
            $byCode = Order::query()->where('order_code', strtoupper($matches[1]))->first();

            if ($byCode) {
                return $byCode;
            }
        }

        return Order::query()
            ->where('customer_phone', $sender)
            ->whereNotIn('status', ['completed', 'rejected'])
            ->latest()
            ->first();
    }

    /**
     * @return array<string, string>
     */
    private function shopSettings(): array
    {
        return ShopSetting::query()
            ->whereIn('key', ['shipping_warranty_policy', 'dp_policy', 'workshop_address'])
            ->pluck('value', 'key')
            ->all();
    }

    private function nextOrderCode(): string
    {
        do {
            $code = 'ORD-'.Str::upper(Str::random(6));
        } while (Order::query()->where('order_code', $code)->exists());

        return $code;
    }

    /**
     * Cari URL media di berbagai kemungkinan bentuk payload Fonnte.
     *
     * Fonnte mengirim field `url` + `extension` pada paket fitur lengkap, tetapi
     * sebagian device menaruh tautannya di field lain atau di dalam teks pesan.
     */
    private function resolveMediaUrl(array $payload, string $message): string
    {
        foreach (['url', 'image', 'media', 'file', 'attachment'] as $key) {
            $value = trim((string) ($payload[$key] ?? ''));

            if ($value !== '' && filter_var($value, FILTER_VALIDATE_URL)) {
                return $value;
            }
        }

        // Tautan gambar yang ikut tertulis di badan pesan.
        if (preg_match('#https?://\S+\.(?:jpe?g|png|webp|heic|heif)(?:\?\S*)?#i', $message, $matches)) {
            return $matches[0];
        }

        return '';
    }

    private function sendReply(string $sender, string $message, mixed $inboxId): JsonResponse
    {
        $sent = $this->fonnte->send($sender, $message, is_numeric($inboxId) ? (int) $inboxId : null);

        if (! $sent) {
            return response()->json(['message' => 'Fonnte could not send the reply.'], 502);
        }

        return response()->json(['status' => 'replied']);
    }

    /**
     * Kirim pesan lewat Fonnte tanpa melempar exception — dipakai untuk ack cepat
     * yang kegagalannya tidak boleh menggagalkan seluruh alur.
     */
    private function trySendMessage(string $sender, string $message, mixed $inboxId): bool
    {
        return $this->fonnte->send($sender, $message, is_numeric($inboxId) ? (int) $inboxId : null);
    }
}
