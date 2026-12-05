<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use App\Services\DesignGenerationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class FonnteWebhookController extends Controller
{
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

        if (mb_strtolower($message) === 'tes' || mb_strtolower($message) === 'test') {
            return $this->sendReply($sender, 'Tes berhasil. Webhook Laravel menerima pesan dan sedang membalas lewat Fonnte.', $payload['inboxid'] ?? null);
        }

        if (preg_match('/\b(GD|WA)-[A-Z0-9]{6}\b/i', $message, $matches)) {
            return $this->createPreviewOrder($sender, $message, strtoupper($matches[0]), $payload);
        }

        if (preg_match('/\bslug produk\s*:\s*([a-z0-9][a-z0-9-]*)/i', $message, $matches)) {
            return $this->createProductOrder($sender, $message, strtolower($matches[1]), $payload);
        }

        if (! preg_match('/\b(vas|kendi|mangkuk|pot|guci|gerabah)\b/i', $message)) {
            return $this->sendReply(
                $sender,
                'Saya bisa membantu membuat desain gerabah 3D. Kirim deskripsi seperti: "Mau bikin vas tinggi 45 cm warna terakota doff motif garis".',
                $payload['inboxid'] ?? null,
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
                .'Lihat desain: '.$previewUrl;

            return $this->sendReply($sender, $reply, $payload['inboxid'] ?? null);
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Fonnte design generation failed.', ['exception' => $exception->getMessage()]);

            return $this->sendReply(
                $sender,
                'Maaf, desain belum berhasil dibuat. Coba kirim deskripsi yang lebih singkat atau coba lagi sebentar.',
                $payload['inboxid'] ?? null,
            );
        }
    }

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

        $quantity = 1;
        $allocation = $this->allocateCapacity($quantity);
        $coreAllocation = $allocation['core'];
        $neighborAllocation = $allocation['neighbor'];
        $hasCapacity = $allocation['available'];
        $startDate = $hasCapacity ? today() : null;
        $workDays = max(1, (int) ceil($design->est_minutes_per_unit / 480));

        $order = Order::query()->create([
            'order_code' => $this->nextOrderCode(),
            'customer_name' => trim((string) ($payload['name'] ?? '')) ?: 'Pelanggan WhatsApp',
            'customer_phone' => $sender,
            'design_3d_id' => $design->id,
            'quantity' => $quantity,
            'core_team_units' => $hasCapacity ? $coreAllocation : 0,
            'neighbor_units' => $hasCapacity ? $neighborAllocation : 0,
            'start_date' => $startDate,
            'estimated_finish_date' => $startDate?->copy()->addDays($workDays),
            'status' => 'pending',
            'warranty_note' => ShopSetting::query()
                ->where('key', 'shipping_warranty_policy')
                ->value('value') ?? 'Tanpa garansi pecah selama pengiriman',
            'notes' => 'Permintaan WhatsApp dari preview '.$designCode.': '.$message,
        ]);

        $previewUrl = rtrim((string) config('services.frontend.url'), '/').'/preview/'.$design->design_code;
        $reply = "Permintaan desain {$design->title} dicatat dengan kode order {$order->order_code} (status: pending).\n"
            .'Estimasi harga: Rp '.number_format((float) $design->estimated_price, 0, ',', '.')."\n"
            .'Estimasi waktu pengerjaan: '.$design->est_minutes_per_unit." menit\n";

        $reply .= $hasCapacity
            ? 'Slot awal: '.$startDate->format('d-m-Y')."\n"
            : "Slot kapasitas saat ini penuh; Pak Darno akan mengonfirmasi jadwal secara manual.\n";

        $reply .= 'Catatan: '.$order->warranty_note."\n"
            .'Cek desain: '.$previewUrl;

        return $this->sendReply($sender, $reply, $payload['inboxid'] ?? null);
    }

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
                'Produk katalog tidak ditemukan atau sudah tidak aktif. Silakan buka katalog lagi dan kirim pesan dari tombol pesan produk.',
                $payload['inboxid'] ?? null,
            );
        }

        $quantity = 1;
        $allocation = $this->allocateCapacity($quantity);
        $hasCapacity = $allocation['available'];
        $startDate = $hasCapacity ? today() : null;
        $workDays = max(1, (int) ceil($product->est_minutes_per_unit / 480));
        $settings = ShopSetting::query()
            ->whereIn('key', ['shipping_warranty_policy', 'dp_policy', 'workshop_address'])
            ->pluck('value', 'key');
        $warrantyNote = $settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman';

        $order = Order::query()->create([
            'order_code' => $this->nextOrderCode(),
            'customer_name' => trim((string) ($payload['name'] ?? '')) ?: 'Pelanggan WhatsApp',
            'customer_phone' => $sender,
            'product_id' => $product->id,
            'design_3d_id' => $product->design_3d_id,
            'quantity' => $quantity,
            'core_team_units' => $hasCapacity ? $allocation['core'] : 0,
            'neighbor_units' => $hasCapacity ? $allocation['neighbor'] : 0,
            'start_date' => $startDate,
            'estimated_finish_date' => $startDate?->copy()->addDays($workDays),
            'status' => 'pending',
            'warranty_note' => $warrantyNote,
            'notes' => 'Permintaan pembelian dari katalog WhatsApp ('.$product->slug.'): '.$message,
        ]);

        $priceMessage = (float) $product->price > 0
            ? 'Harga terbaru: Rp '.number_format((float) $product->price, 0, ',', '.')
            : 'Harga akan dikonfirmasi oleh bengkel.';
        $reply = "Permintaan {$product->name} dicatat dengan kode order {$order->order_code} (status: pending).\n"
            .$priceMessage."\n"
            .'Estimasi waktu produksi: '.$product->est_minutes_per_unit." menit\n";

        $reply .= $hasCapacity
            ? 'Alokasi awal: tim inti '.$allocation['core'].', perajin tetangga '.$allocation['neighbor'].'. Slot mulai '.$startDate->format('d-m-Y').".\n"
            : "Slot kapasitas saat ini penuh; Pak Darno akan mengonfirmasi jadwal secara manual.\n";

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

    private function allocateCapacity(int $quantity): array
    {
        $coreCapacity = 0;
        $neighborCapacity = 0;

        foreach (ProductionCapacity::query()->where('is_active', true)->get() as $capacity) {
            if ($capacity->group_code === 'neighbor_network') {
                $neighborCapacity += $capacity->daily_capacity_units;
            } else {
                $coreCapacity += $capacity->daily_capacity_units;
            }
        }

        $activeOrders = Order::query()
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereDate('start_date', '<=', today())
            ->whereDate('estimated_finish_date', '>=', today());
        $coreAvailable = max(0, $coreCapacity - (clone $activeOrders)->sum('core_team_units'));
        $neighborAvailable = max(0, $neighborCapacity - (clone $activeOrders)->sum('neighbor_units'));
        $core = min($quantity, $coreAvailable);
        $neighbor = min($quantity - $core, $neighborAvailable);

        return [
            'core' => $core,
            'neighbor' => $neighbor,
            'available' => $core + $neighbor === $quantity,
        ];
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
