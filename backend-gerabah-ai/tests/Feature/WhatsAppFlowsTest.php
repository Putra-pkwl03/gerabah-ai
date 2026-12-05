<?php

namespace Tests\Feature;

use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Alur A (tanya/beli katalog), Alur B (pesan desain dari tautan unik),
 * dan Alur D (perintah ringkas Pak Darno) lewat webhook Fonnte.
 */
class WhatsAppFlowsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_NUMBER = '6281199990000';

    private const CUSTOMER_NUMBER = '6285111111111';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.fonnte.token' => 'test-token',
            'services.fonnte.webhook_secret' => 'test-webhook-secret',
            'services.fonnte.device_number' => '6285000000000',
            'services.frontend.url' => 'https://darno.example',
        ]);

        ShopSetting::query()->create(['key' => 'admin_wa_number', 'value' => self::ADMIN_NUMBER]);
        ShopSetting::query()->create(['key' => 'wa_bot_number', 'value' => '6285117188786']);
        ShopSetting::query()->create(['key' => 'shipping_warranty_policy', 'value' => 'Tanpa garansi pecah selama pengiriman.']);
        ShopSetting::query()->create(['key' => 'dp_policy', 'value' => 'DP disepakati langsung dengan bengkel.']);
        ShopSetting::query()->create(['key' => 'workshop_address', 'value' => 'Kasongan, Bantul, Yogyakarta']);

        ProductionCapacity::query()->create([
            'group_code' => 'core_team', 'group_name' => 'Tim Inti',
            'worker_count' => 3, 'daily_capacity_units' => 25, 'is_active' => true,
        ]);
        ProductionCapacity::query()->create([
            'group_code' => 'neighbor_network', 'group_name' => 'Perajin Tetangga',
            'worker_count' => 5, 'daily_capacity_units' => 20, 'is_active' => true,
        ]);

        Http::fake(['https://api.fonnte.com/send' => Http::response(['status' => true], 200)]);
    }

    public function test_alur_a_customer_asks_for_the_catalog_from_the_database(): void
    {
        Product::query()->create([
            'slug' => 'vas-lembah', 'name' => 'Vas Lembah', 'category' => 'Vas bunga',
            'price' => 285000, 'height_cm' => 42, 'diameter_cm' => 18,
            'est_minutes_per_unit' => 95, 'description' => 'Vas tinggi.', 'is_active' => true,
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'katalog')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Vas Lembah', 'Rp 285.000', 'slug: vas-lembah');
    }

    public function test_alur_a_customer_asks_about_shipping_without_the_breakage_warranty(): void
    {
        $this->send(self::CUSTOMER_NUMBER, 'pengiriman bisa pecah?')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Tanpa garansi pecah selama pengiriman.');
    }

    public function test_alur_a_customer_asks_about_workshop_address_and_slots(): void
    {
        $this->send(self::CUSTOMER_NUMBER, 'alamat bengkel dimana?')->assertOk()->assertJson(['status' => 'replied']);
        $this->assertReplyContains('Kasongan, Bantul, Yogyakarta', 'DP disepakati langsung dengan bengkel.');

        $this->send(self::CUSTOMER_NUMBER, 'slot masih ada?')->assertOk()->assertJson(['status' => 'replied']);
        $this->assertReplyContains('Slot produksi hari ini: 45 unit tersedia');
    }

    public function test_alur_a_order_with_a_large_quantity_is_split_between_teams(): void
    {
        $product = Product::query()->create([
            'slug' => 'mangkuk-rona', 'name' => 'Mangkuk Rona', 'category' => 'Mangkuk saji',
            'price' => 145000, 'height_cm' => 12, 'diameter_cm' => 26,
            'est_minutes_per_unit' => 50, 'description' => 'Mangkuk lebar.', 'is_active' => true,
        ]);

        $message = "Halo, saya ingin membeli Mangkuk Rona dari Gerabah Darno.\nSlug produk: mangkuk-rona\nHarga katalog: Rp 145.000\nJumlah: 30";
        $this->send(self::CUSTOMER_NUMBER, $message)->assertOk()->assertJson(['status' => 'replied']);

        $order = Order::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(30, $order->quantity);
        $this->assertSame(30, $order->core_team_units + $order->neighbor_units);
        $this->assertGreaterThan(0, $order->neighbor_units, 'Pesanan besar harus memakai perajin tetangga.');
        $this->assertSame('pending', $order->status);
        $this->assertNotNull($order->start_date);
        $this->assertNotNull($order->estimated_finish_date);

        $this->assertReplyContains($order->order_code, 'perajin tetangga', 'Tanpa garansi pecah selama pengiriman.');
    }

    public function test_alur_b_order_from_a_preview_link_records_the_design_and_schedule(): void
    {
        $design = $this->previewDesign('WA-ABC123', 120);

        $message = "Halo Pak Darno, saya ingin memesan desain {$design->title} ({$design->design_code}).\nJumlah: 50\nTautan desain: https://darno.example/preview/{$design->design_code}";
        $this->send(self::CUSTOMER_NUMBER, $message, 'Dina')->assertOk()->assertJson(['status' => 'replied']);

        $order = Order::query()->where('design_3d_id', $design->id)->firstOrFail();
        $this->assertSame('Dina', $order->customer_name);
        $this->assertSame(50, $order->quantity);
        $this->assertSame(50, $order->core_team_units + $order->neighbor_units);
        // Kapasitas hari ini: tim inti 25 unit + perajin tetangga 20 unit, sisanya 5 unit tim inti hari berikutnya.
        $this->assertSame(30, $order->core_team_units);
        $this->assertSame(20, $order->neighbor_units);

        $this->assertReplyContains($order->order_code, '/preview/'.$design->design_code, 'bertahap 2 hari kerja');
    }

    public function test_alur_b_reports_an_unknown_design_code(): void
    {
        $this->send(self::CUSTOMER_NUMBER, 'Saya mau pesan desain GD-ZZZZZZ')->assertOk();

        $this->assertReplyContains('GD-ZZZZZZ tidak ditemukan');
    }

    public function test_alur_d_admin_can_check_slots_and_recap(): void
    {
        $this->send(self::ADMIN_NUMBER, 'slot')->assertOk()->assertJson(['status' => 'replied']);
        $this->assertReplyContains('Kapasitas produksi hari ini', 'Tim Inti: 0/25 unit terpakai', 'Total sisa slot: 45 unit');

        $this->send(self::ADMIN_NUMBER, 'rekap')->assertOk();
        $this->assertReplyContains('Rekap pesanan bengkel', 'Menunggu: 0 pesanan');
    }

    public function test_alur_d_admin_can_change_an_order_status_from_chat(): void
    {
        $product = Product::query()->create([
            'slug' => 'kendi-sela', 'name' => 'Kendi Sela', 'category' => 'Kendi air',
            'price' => 195000, 'est_minutes_per_unit' => 75,
            'description' => 'Kendi bulat.', 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'order_code' => 'ORD-TEST01', 'customer_name' => 'Maya',
            'product_id' => $product->id, 'quantity' => 2,
            'core_team_units' => 2, 'neighbor_units' => 0,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(2)->toDateString(),
            'status' => 'pending', 'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        $this->send(self::ADMIN_NUMBER, 'proses ORD-TEST01')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertSame('in_progress', $order->fresh()->status);
        $this->assertReplyContains('ORD-TEST01 diperbarui menjadi Diproses');

        $this->send(self::ADMIN_NUMBER, 'selesai ORD-TEST01')->assertOk();
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_alur_d_admin_can_update_daily_capacity_from_chat(): void
    {
        $this->send(self::ADMIN_NUMBER, 'kapasitas inti 30')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertDatabaseHas('production_capacities', [
            'group_code' => 'core_team',
            'daily_capacity_units' => 30,
        ]);

        $this->assertReplyContains('Tim Inti diperbarui: 30 unit per hari', 'Sisa slot hari ini: 30 unit');
    }

    public function test_customer_commands_do_not_trigger_admin_actions(): void
    {
        ProductionCapacity::query()->where('group_code', 'core_team')->update(['daily_capacity_units' => 7]);

        $this->send(self::CUSTOMER_NUMBER, 'kapasitas inti 999')->assertOk();

        $this->assertDatabaseHas('production_capacities', [
            'group_code' => 'core_team',
            'daily_capacity_units' => 7,
        ]);
    }

    public function test_unknown_customer_message_falls_back_to_the_design_helper(): void
    {
        $this->send(self::CUSTOMER_NUMBER, 'halo selamat pagi')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Kirim "menu" untuk melihat semua perintah');
    }

    private function previewDesign(string $code, int $minutes): Design3d
    {
        return Design3d::query()->create([
            'design_code' => $code,
            'source' => 'wa_customer',
            'ai_provider' => 'gemini',
            'ai_model' => 'test-model',
            'title' => 'Vas Guci Terakota Klasik',
            'prompt_text' => 'Vas guci terakota',
            'params_json' => ['title' => 'Vas Guci Terakota Klasik', 'shape_type' => 'vas', 'height_cm' => 45, 'diameter_cm' => 22, 'color_hex' => '#ad563f'],
            'estimated_price' => 450000,
            'est_minutes_per_unit' => $minutes,
        ]);
    }

    private function send(string $sender, string $message, ?string $name = null)
    {
        return $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', array_filter([
            'sender' => $sender,
            'message' => $message,
            'name' => $name,
            'inboxid' => 12345,
        ], fn ($value) => $value !== null));
    }

    private function assertReplyContains(string ...$needles): void
    {
        $messages = Http::recorded()
            ->map(fn (array $pair): string => (string) ($pair[0]->data()['message'] ?? ''))
            ->filter()
            ->values();

        $this->assertNotEmpty($messages, 'Bot tidak mengirim balasan apa pun.');

        $last = (string) $messages->last();

        foreach ($needles as $needle) {
            $this->assertStringContainsString(mb_strtolower($needle), mb_strtolower($last), "Balasan bot tidak memuat \"{$needle}\". Balasan: {$last}");
        }
    }
}
