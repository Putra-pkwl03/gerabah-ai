<?php

namespace Tests\Feature;

use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FonnteWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_replies_to_a_test_message_with_fonnte(): void
    {
        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
        ]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $response = $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '6285111111111',
            'message' => 'tes',
            'inboxid' => 12345,
        ]);

        $response->assertOk()->assertJson(['status' => 'replied']);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && $request->hasHeader('Authorization', 'test-token')
            && $request['target'] === '6285111111111'
            && $request['inboxid'] === 12345
        );
    }

    public function test_it_rejects_requests_without_the_webhook_secret(): void
    {
        config(['services.fonnte.webhook_secret' => 'test-webhook-secret']);
        Http::fake();

        $this->postJson('/api/webhook/whatsapp', [
            'sender' => '6285111111111',
            'message' => 'tes',
        ])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_it_ignores_messages_from_the_bot_device(): void
    {
        config([
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
        ]);
        Http::fake();

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '62 850-0000-0000',
            'message' => 'tes',
        ])->assertOk()->assertJson(['status' => 'ignored']);

        Http::assertNothingSent();
    }

    public function test_it_generates_and_saves_a_design_from_a_whatsapp_description(): void
    {
        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
            'services.frontend.url' => 'https://darno.example',
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.model' => 'test-model',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($this->designParameters())]]],
                ]],
            ]),
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $prompt = 'Mau bikin vas guci tinggi 45 cm warna terakota doff motif garis';
        $response = $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '6285111111111',
            'message' => $prompt,
            'inboxid' => 12345,
        ]);

        $response->assertOk()->assertJson(['status' => 'replied']);
        $this->assertDatabaseHas('designs_3d', [
            'source' => 'wa_customer',
            'prompt_text' => $prompt,
            'ai_provider' => 'gemini',
        ]);

        $design = Design3d::query()->where('source', 'wa_customer')->firstOrFail();

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && str_contains($request['message'], '/preview/'.$design->design_code)
            && str_contains($request['message'], $design->title)
        );
    }

    public function test_it_creates_a_pending_order_from_a_preview_link(): void
    {
        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
            'services.frontend.url' => 'https://darno.example',
        ]);

        $parameters = $this->designParameters();
        $design = Design3d::query()->create([
            'design_code' => 'WA-BPGACR',
            'source' => 'wa_customer',
            'ai_provider' => 'gemini',
            'ai_model' => 'test-model',
            'title' => 'Vas Guci Terakota Klasik',
            'prompt_text' => 'Vas guci terakota',
            'params_json' => $parameters,
            'estimated_price' => 450000,
            'est_minutes_per_unit' => 120,
        ]);
        ProductionCapacity::query()->create([
            'group_code' => 'core_team',
            'group_name' => 'Tim Inti',
            'worker_count' => 2,
            'daily_capacity_units' => 3,
            'is_active' => true,
        ]);
        ShopSetting::query()->create([
            'key' => 'shipping_warranty_policy',
            'value' => 'Barang pecah selama pengiriman tidak dijamin.',
        ]);
        Http::fake(['https://api.fonnte.com/send' => Http::response(['status' => true], 200)]);

        $message = "Halo Pak Darno, saya ingin bertanya tentang desain {$design->title} ({$design->design_code}): https://darno.example/preview/{$design->design_code}";
        $response = $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '6285111111111',
            'name' => 'Dina',
            'message' => $message,
            'inboxid' => 12345,
        ]);

        $response->assertOk()->assertJson(['status' => 'replied']);
        $this->assertDatabaseHas('orders', [
            'customer_name' => 'Dina',
            'customer_phone' => '6285111111111',
            'design_3d_id' => $design->id,
            'quantity' => 1,
            'core_team_units' => 1,
            'neighbor_units' => 0,
            'status' => 'pending',
            'warranty_note' => 'Barang pecah selama pengiriman tidak dijamin.',
        ]);

        $order = Order::query()->where('design_3d_id', $design->id)->firstOrFail();
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && str_contains($request['message'], $order->order_code)
            && str_contains($request['message'], '/preview/'.$design->design_code)
            && str_contains($request['message'], 'Rp 450.000')
            && str_contains($request['message'], 'Barang pecah selama pengiriman tidak dijamin.')
        );
    }

    public function test_it_creates_a_pending_order_from_a_catalog_product_slug(): void
    {
        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
            'services.frontend.url' => 'https://darno.example',
        ]);

        $product = Product::query()->create([
            'slug' => 'vas-lembah',
            'name' => 'Vas Lembah',
            'category' => 'Vas bunga',
            'price' => 285000,
            'height_cm' => 42,
            'diameter_cm' => 18,
            'est_minutes_per_unit' => 95,
            'description' => 'Vas tinggi buatan tangan.',
            'is_active' => true,
        ]);
        ProductionCapacity::query()->create([
            'group_code' => 'core_team',
            'group_name' => 'Tim Inti',
            'worker_count' => 2,
            'daily_capacity_units' => 3,
            'is_active' => true,
        ]);
        foreach ([
            ['key' => 'shipping_warranty_policy', 'value' => 'Tidak ada garansi pecah saat pengiriman.'],
            ['key' => 'dp_policy', 'value' => 'DP disepakati dengan bengkel.'],
            ['key' => 'workshop_address', 'value' => 'Kasongan, Bantul.'],
        ] as $setting) {
            ShopSetting::query()->create($setting);
        }
        Http::fake(['https://api.fonnte.com/send' => Http::response(['status' => true], 200)]);

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '6285111111111',
            'name' => 'Dina',
            'message' => "Halo, saya ingin membeli Vas Lembah.\nSlug produk: vas-lembah\nHarga katalog: Rp 285.000",
            'inboxid' => 12345,
        ])->assertOk()->assertJson(['status' => 'replied']);

        $this->assertDatabaseHas('orders', [
            'customer_name' => 'Dina',
            'customer_phone' => '6285111111111',
            'product_id' => $product->id,
            'quantity' => 1,
            'core_team_units' => 1,
            'neighbor_units' => 0,
            'status' => 'pending',
            'warranty_note' => 'Tidak ada garansi pecah saat pengiriman.',
        ]);

        $order = Order::query()->where('product_id', $product->id)->firstOrFail();
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && str_contains($request['message'], $order->order_code)
            && str_contains($request['message'], 'Rp 285.000')
            && str_contains($request['message'], '95 menit')
            && str_contains($request['message'], 'DP disepakati dengan bengkel.')
            && str_contains($request['message'], 'Kasongan, Bantul.')
        );
    }

    public function test_it_does_not_quote_a_zero_price_for_catalog_products_without_a_price(): void
    {
        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
        ]);

        Product::query()->create([
            'slug' => 'pot-tabung-membulat',
            'name' => 'Pot Tabung Membulat',
            'category' => 'Pot gerabah',
            'price' => null,
            'image_url' => '/products/01_pot_tabung_membulat.png',
            'est_minutes_per_unit' => 60,
            'is_active' => true,
        ]);
        Http::fake(['https://api.fonnte.com/send' => Http::response(['status' => true], 200)]);

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => '6285111111111',
            'name' => 'Dina',
            'message' => "Saya ingin membeli Pot Tabung Membulat.\nSlug produk: pot-tabung-membulat\nHarga katalog: konfirmasi ke bengkel",
        ])->assertOk()->assertJson(['status' => 'replied']);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && str_contains($request['message'], 'Harga akan dikonfirmasi oleh bengkel.')
            && ! str_contains($request['message'], 'Rp 0')
        );
    }

    private function designParameters(): array
    {
        return [
            'title' => 'Vas Terakota Bergaris',
            'shape_type' => 'vas',
            'height_cm' => 45,
            'diameter_cm' => 22,
            'neck_ratio' => 0.46,
            'belly_ratio' => 1,
            'base_ratio' => 0.55,
            'shoulder_ratio' => 0.86,
            'foot_height_ratio' => 0.08,
            'rim_flare_ratio' => 1.04,
            'wall_thickness_ratio' => 0.04,
            'color_hex' => '#ad563f',
            'finish' => 'matte',
            'motif' => 'vertical_ribs',
            'surface_texture' => 'ribbed',
            'rim_style' => 'plain',
            'foot_style' => 'flat',
            'handle_count' => 0,
            'spout_ratio' => 0,
            'detail_level' => 3,
            'estimated_minutes_per_unit' => 90,
            'estimated_price_idr' => 150000,
            'craft_notes' => 'Buat garis vertikal konsisten pada badan vas.',
            'profile_points' => [
                ['height_ratio' => 0, 'radius_ratio' => 0.4],
                ['height_ratio' => 0.14, 'radius_ratio' => 0.55],
                ['height_ratio' => 0.28, 'radius_ratio' => 0.72],
                ['height_ratio' => 0.42, 'radius_ratio' => 0.9],
                ['height_ratio' => 0.57, 'radius_ratio' => 1],
                ['height_ratio' => 0.71, 'radius_ratio' => 0.83],
                ['height_ratio' => 0.86, 'radius_ratio' => 0.55],
                ['height_ratio' => 1, 'radius_ratio' => 0.46],
            ],
        ];
    }
}
