<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Services\CapacityPlanner;
use App\Services\DesignGenerationService;
use App\Services\WorkshopAssistant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class FonnteWebhookController extends Controller
{
    public function __construct(
        private CapacityPlanner $planner,
        private WorkshopAssistant $assistant,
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
            'inboxid' => ['nullable'],
            'name' => ['nullable', 'string', 'max:160'],
        ]);

        $sender = preg_replace('/\D+/', '', $payload['sender']) ?? '';
        $message = trim((string) ($payload['message'] ?? $payload['text'] ?? ''));

        if ($sender === '' || $message === '') {
            return response()->json(['message' => 'A sender and message are required.'], 422);
        }

        $deviceNumber = preg_replace('/\D+/', '', (string) config('services.fonnte.device_number')) ?? '';

        if ($deviceNumber !== '' && $sender === $deviceNumber) {
            return response()->json(['status' => 'ignored']);
        }

        Log::info('Fonnte webhook received a message', [
            'sender' => $sender,
            'message_length' => mb_strlen($message),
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

        // Alur B — pesanan yang membawa tautan/kode desain unik.
        if (preg_match('/\b(GD|WA)-[A-Z0-9]{6}\b/i', $message, $matches)) {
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

        if (! preg_match('/\b(vas|kendi|mangkuk|pot|guci|gerabah)\b/i', $message)) {
            return $this->sendReply(
                $sender,
                "Saya bisa membantu membuat desain gerabah 3D, cek katalog, jadwal slot, dan info bengkel.\n"
                .'Kirim "menu" untuk melihat semua perintah, atau deskripsi seperti: "Mau bikin vas tinggi 45 cm warna terakota doff motif garis".',
                $inboxId,
            );
        }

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
            $reply = "Desain 3D \"{$design->title}\" berhasil dibuat.\n"
                .'Estimasi harga: Rp '.number_format((float) $design->estimated_price, 0, ',', '.')."\n"
                .'Estimasi waktu: '.$design->est_minutes_per_unit." menit\n"
                .'Lihat desain: '.$previewUrl."\n\n"
                ."Klik tombol pesan di halaman itu, atau kirim kode {$design->design_code} ke chat ini untuk mencatat pesanan.";

            return $this->sendReply($sender, $reply, $inboxId);
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Fonnte design generation failed.', ['exception' => $exception->getMessage()]);

            return $this->sendReply(
                $sender,
                'Maaf, desain belum berhasil dibuat. Coba kirim deskripsi yang lebih singkat atau coba lagi sebentar.',
                $inboxId,
            );
        }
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
                "Kode desain {$designCode} tidak ditemukan. Periksa kembali tautan preview atau kirim ulang pesan dari halaman desain.",
                $payload['inboxid'] ?? null,
            );
        }

        $quantity = $this->quantityFrom($message);
        $plan = $this->planner->plan($quantity, (int) $design->est_minutes_per_unit);
        $settings = $this->shopSettings();
        $warrantyNote = $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman';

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
            'status' => 'pending',
            'warranty_note' => $warrantyNote,
            'notes' => 'Permintaan WhatsApp dari preview '.$designCode.': '.$message,
        ]);

        $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$design->design_code;
        $reply = "Permintaan desain {$design->title} dicatat dengan kode order {$order->order_code} (status: pending).\n"
            .'Jumlah: '.$quantity." unit\n"
            .'Estimasi harga: Rp '.number_format((float) $design->estimated_price, 0, ',', '.')." per unit\n"
            .'Estimasi waktu: '.$design->est_minutes_per_unit." menit/unit\n"
            .$this->planner->splitNote($plan)."\n";

        if ($plan['scheduled']) {
            $reply .= 'Perkiraan selesai: '.$plan['finish_date']->format('d-m-Y')."\n";
        }

        $reply .= 'Catatan: '.$warrantyNote."\n"
            .'Cek desain: '.$previewUrl;

        return $this->sendReply($sender, $reply, $payload['inboxid'] ?? null);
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
                'Produk katalog tidak ditemukan atau sudah tidak aktif. Kirim "katalog" untuk melihat daftar terbaru.',
                $payload['inboxid'] ?? null,
            );
        }

        $quantity = $this->quantityFrom($message);
        $plan = $this->planner->plan($quantity, (int) $product->est_minutes_per_unit);
        $settings = $this->shopSettings();
        $warrantyNote = $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman';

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
            'status' => 'pending',
            'warranty_note' => $warrantyNote,
            'notes' => 'Permintaan pembelian dari katalog WhatsApp ('.$product->slug.'): '.$message,
        ]);

        $priceMessage = (float) $product->price > 0
            ? 'Harga terbaru: Rp '.number_format((float) $product->price, 0, ',', '.').' per unit'
            : 'Harga akan dikonfirmasi oleh bengkel.';
        $reply = "Permintaan {$product->name} dicatat dengan kode order {$order->order_code} (status: pending).\n"
            .'Jumlah: '.$quantity." unit\n"
            .$priceMessage."\n"
            .'Estimasi waktu produksi: '.$product->est_minutes_per_unit." menit/unit\n"
            .$this->planner->splitNote($plan)."\n";

        if ($plan['scheduled']) {
            $reply .= 'Perkiraan selesai: '.$plan['finish_date']->format('d-m-Y')."\n";
        }

        if (! empty($settings['dp_policy'])) {
            $reply .= 'Pembayaran: '.$settings['dp_policy']."\n";
        }

        $reply .= 'Pengiriman: '.$warrantyNote;

        if (! empty($settings['workshop_address'])) {
            $reply .= "\nLokasi bengkel: ".$settings['workshop_address'];
        }

        if ($product->design?->design_code) {
            $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$product->design->design_code;
            $reply .= "\nLihat desain: ".$previewUrl;
        }

        return $this->sendReply($sender, $reply, $payload['inboxid'] ?? null);
    }

    /**
     * Ambil jumlah unit dari pesan pelanggan, mis. "jumlah: 12" atau "12 buah".
     */
    private function quantityFrom(string $message): int
    {
        if (preg_match('/\b(?:jumlah|qty|quantity)\s*[:=]?\s*(\d{1,4})\b/i', $message, $matches)) {
            return max(1, min(1000, (int) $matches[1]));
        }

        if (preg_match('/\b(\d{1,4})\s*(?:unit|buah|pcs|biji)\b/i', $message, $matches)) {
            return max(1, min(1000, (int) $matches[1]));
        }

        return 1;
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

    private function sendReply(string $sender, string $message, mixed $inboxId): JsonResponse
    {
        $token = (string) config('services.fonnte.token');

        if ($token === '') {
            return response()->json(['message' => 'Fonnte token is not configured.'], 503);
        }

        $reply = ['target' => $sender, 'message' => $message];

        if (is_numeric($inboxId) && (int) $inboxId > 0) {
            $reply['inboxid'] = (int) $inboxId;
        }

        try {
            $response = Http::asForm()
                ->withHeaders(['Authorization' => $token])
                ->timeout(10)
                ->post('https://api.fonnte.com/send', $reply);
        } catch (ConnectionException $exception) {
            Log::warning('Fonnte send request failed to connect.', ['exception' => $exception->getMessage()]);

            return response()->json(['message' => 'Could not reach Fonnte.'], 502);
        }

        if (! $response->successful() || $response->json('status') === false || $response->json('Status') === false) {
            Log::warning('Fonnte rejected the webhook reply.', [
                'http_status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);

            return response()->json(['message' => 'Fonnte could not send the reply.'], 502);
        }

        return response()->json(['status' => 'replied']);
    }
}
