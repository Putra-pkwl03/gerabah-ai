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

        $this->assertReplyContains('GD-ZZZZZZ belum kami temukan');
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

    public function test_unknown_customer_message_falls_back_to_the_product_list(): void
    {
        config(['services.groq.api_key' => '', 'services.gemini.api_key' => '']);

        Product::query()->create([
            'slug' => 'vas-sapa', 'name' => 'Vas Sapa', 'category' => 'Vas bunga',
            'price' => 175000, 'est_minutes_per_unit' => 70,
            'description' => 'Vas sapaan.', 'is_active' => true,
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'halo selamat pagi')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Vas Sapa', 'Kirim "katalog" untuk daftar lengkap');
    }

    public function test_asking_about_a_design_code_does_not_create_an_order(): void
    {
        config(['services.groq.api_key' => 'test-groq-key', 'services.groq.model' => 'test-model']);

        $design = $this->previewDesign('WA-TANYA1', 90);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'Desain ini bisa disesuaikan ukurannya.']]],
            ]),
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'desain '.$design->design_code.' ini harganya berapa?')->assertOk();

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_large_order_requires_down_payment_and_starts_as_menunggu_dp(): void
    {
        $product = Product::query()->create([
            'slug' => 'mangkuk-besar', 'name' => 'Mangkuk Besar', 'category' => 'Mangkuk saji',
            'price' => 150000, 'est_minutes_per_unit' => 50,
            'description' => 'Mangkuk lebar.', 'is_active' => true,
        ]);

        $message = "Halo, saya ingin membeli Mangkuk Besar dari Gerabah Darno.\nSlug produk: mangkuk-besar\nJumlah: 1200";
        $this->send(self::CUSTOMER_NUMBER, $message)->assertOk()->assertJson(['status' => 'replied']);

        $order = Order::query()->where('product_id', $product->id)->firstOrFail();

        $this->assertSame(1200, $order->quantity);
        $this->assertSame('menunggu_dp', $order->status);
        $this->assertTrue((bool) $order->requires_dp);
        $this->assertSame(50, $order->dp_percent);
        $this->assertSame('180000000.00', (string) $order->total_price);
        $this->assertSame('90000000.00', (string) $order->dp_amount);
        $this->assertSame('unpaid', $order->payment_status);

        $this->assertReplyContains('syarat DP', 'Total pesanan: Rp 180.000.000', 'DP minimal 50–60%: Rp 90.000.000', 'menunggu DP');
    }

    public function test_order_at_or_below_the_dp_threshold_stays_pending(): void
    {
        $product = Product::query()->create([
            'slug' => 'vas-kecil', 'name' => 'Vas Kecil', 'category' => 'Vas bunga',
            'price' => 100000, 'est_minutes_per_unit' => 40,
            'description' => 'Vas mungil.', 'is_active' => true,
        ]);

        $this->send(self::CUSTOMER_NUMBER, "Slug produk: vas-kecil\nJumlah: 1000")->assertOk();

        $order = Order::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertFalse((bool) $order->requires_dp);
        $this->assertSame('unpaid', $order->payment_status);
    }

    public function test_long_craft_duration_pushes_the_finish_date_out(): void
    {
        // 200 unit × 300 menit = 60.000 menit. Dengan 8 perajin × 480 menit = 3.840 menit/hari -> 16 hari.
        $product = Product::query()->create([
            'slug' => 'guci-besar', 'name' => 'Guci Besar', 'category' => 'Guci',
            'price' => 900000, 'est_minutes_per_unit' => 300,
            'description' => 'Guci tinggi.', 'is_active' => true,
        ]);

        $this->send(self::CUSTOMER_NUMBER, "Slug produk: guci-besar\nJumlah: 200")->assertOk();

        $order = Order::query()->where('product_id', $product->id)->firstOrFail();

        // Slot kapasitas cukup untuk 200 unit dalam 5 hari, tetapi lama pengerjaan lebih panjang.
        $this->assertNotNull($order->estimated_finish_date);
        $this->assertTrue(
            $order->estimated_finish_date->greaterThan(today()->addDays(5)),
            "Tanggal selesai harus ikut lama pengerjaan, bukan hanya slot. Dapat: {$order->estimated_finish_date}",
        );
    }

    public function test_customer_sends_a_payment_proof_and_the_order_is_flagged_for_review(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.model' => 'test-model',
        ]);

        $product = Product::query()->create([
            'slug' => 'vas-bukti', 'name' => 'Vas Bukti', 'category' => 'Vas bunga',
            'price' => 200000, 'est_minutes_per_unit' => 60,
            'description' => 'Vas untuk uji bukti bayar.', 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'order_code' => 'ORD-PROOF1', 'customer_name' => 'Dina',
            'customer_phone' => self::CUSTOMER_NUMBER,
            'product_id' => $product->id, 'quantity' => 2,
            'core_team_units' => 2, 'neighbor_units' => 0,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(2)->toDateString(),
            'status' => 'pending', 'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://example.test/bukti.jpg' => Http::response('fake-image-bytes', 200, ['Content-Type' => 'image/jpeg']),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_readable' => true,
                        'looks_like_transfer_proof' => true,
                        'amount' => 400000,
                        'bank' => 'BCA',
                        'destination' => 'Darno Gerabah',
                        'transfer_date' => '05-12-2026',
                        'reference' => null,
                        'confidence' => 'high',
                        'notes' => 'Nominal dan tujuan terbaca jelas.',
                    ])]]],
                ]],
            ]),
        ]);

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => self::CUSTOMER_NUMBER,
            'message' => 'Ini bukti transfernya ya Pak',
            'url' => 'https://example.test/bukti.jpg',
            'inboxid' => 12345,
        ])->assertOk()->assertJson(['status' => 'replied']);

        $order->refresh();
        $this->assertSame('awaiting_verification', $order->payment_status);
        $this->assertSame('https://example.test/bukti.jpg', $order->payment_proof_url);
        $this->assertStringContainsString('Nominal Rp 400.000', (string) $order->payment_note);

        $this->assertReplyContains('bukti transfernya sudah kami terima', 'menunggu verifikasi Pak Darno');
    }

    public function test_unclear_payment_proof_asks_the_customer_to_resend(): void
    {
        config(['services.gemini.api_key' => 'test-gemini-key', 'services.gemini.model' => 'test-model']);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://example.test/blur.jpg' => Http::response('bytes', 200, ['Content-Type' => 'image/jpeg']),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_readable' => false,
                        'looks_like_transfer_proof' => true,
                        'confidence' => 'low',
                        'notes' => 'Gambar gelap dan nominal tidak terbaca.',
                    ])]]],
                ]],
            ]),
        ]);

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => self::CUSTOMER_NUMBER,
            'message' => 'bukti transfer',
            'url' => 'https://example.test/blur.jpg',
        ])->assertOk();

        $this->assertReplyContains('kurang jelas', 'kirim ulang foto yang lebih terang');
    }

    public function test_admin_can_verify_a_payment_and_it_releases_the_dp_hold(): void
    {
        $order = Order::query()->create([
            'order_code' => 'ORD-DP0001', 'customer_name' => 'Studio Loka',
            'quantity' => 1200, 'core_team_units' => 1200, 'neighbor_units' => 0,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(20)->toDateString(),
            'status' => 'menunggu_dp', 'payment_status' => 'awaiting_verification',
            'requires_dp' => true, 'dp_percent' => 50,
            'total_price' => 180000000, 'dp_amount' => 90000000,
            'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        $this->send(self::ADMIN_NUMBER, 'sudah bayar ORD-DP0001')->assertOk()->assertJson(['status' => 'replied']);

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('pending', $order->status, 'DP yang sudah sah harus melepas status menunggu_dp.');
        $this->assertReplyContains('pembayaran ditandai "Sudah dibayar"', 'otomatis berubah dari Menunggu DP');
    }

    public function test_admin_can_list_the_payment_queue(): void
    {
        Order::query()->create([
            'order_code' => 'ORD-QUEUE1', 'customer_name' => 'Rani',
            'quantity' => 3, 'core_team_units' => 3,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(2)->toDateString(),
            'status' => 'pending', 'payment_status' => 'awaiting_verification',
            'payment_note' => 'Bacaan AI: Nominal Rp 600.000 · Bank BCA.',
            'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        $this->send(self::ADMIN_NUMBER, 'bayar')->assertOk();

        $this->assertReplyContains('Perlu dicek pembayaran', 'ORD-QUEUE1', 'Bacaan AI: Nominal Rp 600.000');
    }

    public function test_free_form_question_is_answered_by_ai_grounded_in_shop_data(): void
    {
        config(['services.groq.api_key' => 'test-groq-key', 'services.groq.model' => 'test-model']);

        Product::query()->create([
            'slug' => 'vas-lembah', 'name' => 'Vas Lembah', 'category' => 'Vas bunga',
            'price' => 285000, 'height_cm' => 42, 'diameter_cm' => 18,
            'est_minutes_per_unit' => 95, 'description' => 'Vas tinggi buatan tangan.', 'is_active' => true,
        ]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'Vas Lembah harganya Rp 285.000, tinggi 42 cm, pengerjaan sekitar 95 menit.']]],
            ]),
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'kalau vas lembah harganya berapa dan tingginya berapa?')->assertOk();

        $this->assertReplyContains('Vas Lembah harganya Rp 285.000');

        // Pastikan model benar-benar diberi data bengkel, bukan pertanyaan mentah saja.
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.groq.com')
            && str_contains($request['messages'][1]['content'], 'KATALOG PRODUK AKTIF')
            && str_contains($request['messages'][1]['content'], 'Vas Lembah'));
    }

    public function test_question_falls_back_to_database_when_ai_is_unavailable(): void
    {
        config(['services.groq.api_key' => '', 'services.gemini.api_key' => '']);

        Product::query()->create([
            'slug' => 'kendi-sela', 'name' => 'Kendi Sela', 'category' => 'Kendi air',
            'price' => 195000, 'est_minutes_per_unit' => 75,
            'description' => 'Kendi bulat.', 'is_active' => true,
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'apakah bisa dibuat ukuran jumbo?')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Kendi Sela', 'Rp 195.000', 'Kirim "katalog"');
    }

    public function test_ai_question_includes_the_design_being_discussed(): void
    {
        config(['services.groq.api_key' => 'test-groq-key', 'services.groq.model' => 'test-model']);

        $design = $this->previewDesign('WA-QA0001', 90);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'Desain ini pakai finishing matte dengan warna terakota.']]],
            ]),
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'desain WA-QA0001 ini pakai finishing apa ya?')->assertOk();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.groq.com')
            && str_contains($request['messages'][1]['content'], 'DESAIN YANG SEDANG DIBICARAKAN'));
    }

    public function test_design_request_still_goes_to_the_design_generator(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.model' => 'test-model',
        ]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($this->designParameters())]]],
                ]],
            ]),
        ]);

        $this->send(self::CUSTOMER_NUMBER, 'Mau bikin vas tinggi 45 cm warna terakota doff motif garis')->assertOk();

        $this->assertDatabaseHas('designs_3d', ['source' => 'wa_customer']);
        $this->assertReplyContains('sudah jadi', '/preview/');
    }

    public function test_admin_gets_a_greeting_with_a_short_briefing(): void
    {
        $this->send(self::ADMIN_NUMBER, 'assalamualaikum Pak Darno disini')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Waalaikumussalam Pak Darno', 'Pesanan aktif:', 'Ada yang ingin dicek');
    }

    public function test_admin_can_ask_how_many_people_ordered_today_in_plain_language(): void
    {
        $this->makeOrderFor('ORD-TODAY1', 'pending', ['customer_name' => 'Dina', 'customer_phone' => '6281111111111', 'quantity' => 2]);
        $this->makeOrderFor('ORD-TODAY2', 'completed', ['customer_name' => 'Dina', 'customer_phone' => '6281111111111', 'quantity' => 1]);
        $this->makeOrderFor('ORD-TODAY3', 'pending', ['customer_name' => 'Rani', 'customer_phone' => '6281222222222', 'quantity' => 4]);

        $this->send(self::ADMIN_NUMBER, 'sudah laku berapa ya atau sudah berapa orang yg pesen')
            ->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('hari ini', '3 pesanan', '2 orang', 'total 7 unit');
    }

    public function test_env_admin_number_still_works_when_database_setting_is_stale(): void
    {
        config(['services.fonnte.admin_number' => '6281222222222']);
        ShopSetting::query()->where('key', 'admin_wa_number')->update(['value' => '6281333333333']);

        $this->send('6281222222222', 'sudah laku berapa ya hari ini?')
            ->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('hari ini', 'belum ada pesanan baru');
    }

    public function test_admin_unknown_question_gets_an_admin_fallback_not_a_customer_reply(): void
    {
        $this->send(self::ADMIN_NUMBER, 'bisa bantu saya sebentar?')
            ->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Siap, Pak.', 'berapa orang pesan hari ini');
        $messages = Http::recorded()->map(fn (array $pair): string => (string) ($pair[0]['message'] ?? ''))->all();
        $this->assertStringNotContainsString('Halo Kak', implode("\n", $messages));
    }

    public function test_admin_can_ask_for_a_priority_briefing(): void
    {
        Order::query()->create([
            'order_code' => 'ORD-BRIEF1', 'customer_name' => 'Rani',
            'quantity' => 3, 'core_team_units' => 3,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDay()->toDateString(),
            'status' => 'in_progress', 'payment_status' => 'awaiting_verification',
            'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        $this->send(self::ADMIN_NUMBER, 'pak apa yang harus saya kerjakan hari ini?')->assertOk();

        $this->assertReplyContains('Briefing hari ini', 'Cek 1 bukti bayar', 'ORD-BRIEF1');
    }

    public function test_admin_can_send_a_free_form_message_to_a_customer(): void
    {
        $product = Product::query()->create([
            'slug' => 'vas-notif', 'name' => 'Vas Notif', 'category' => 'Vas bunga',
            'price' => 200000, 'est_minutes_per_unit' => 60,
            'description' => 'Vas uji notifikasi.', 'is_active' => true,
        ]);
        Order::query()->create([
            'order_code' => 'ORD-CUST01', 'customer_name' => 'Dina',
            'customer_phone' => '6285111111111',
            'product_id' => $product->id, 'quantity' => 2,
            'core_team_units' => 2, 'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(3)->toDateString(),
            'status' => 'in_progress', 'warranty_note' => 'Tanpa garansi pecah.',
        ]);

        $this->send(self::ADMIN_NUMBER, 'kabari pembeli ORD-CUST01 bahwa pesanannya besok sudah bisa diambil')
            ->assertOk()->assertJson(['status' => 'replied']);

        $this->assertReplyContains('Terkirim ke 6285111111111');

        Http::assertSent(fn ($request): bool => $request['target'] === '6285111111111'
            && str_contains($request['message'], 'pesanannya besok sudah bisa diambil')
            && str_contains($request['message'], 'ORD-CUST01'));
    }

    public function test_customer_is_notified_automatically_when_the_order_is_completed(): void
    {
        $this->makeOrderFor('ORD-DONE01', 'in_progress');

        $this->send(self::ADMIN_NUMBER, 'selesai ORD-DONE01')->assertOk()->assertJson(['status' => 'replied']);

        $this->assertDatabaseHas('orders', ['order_code' => 'ORD-DONE01', 'status' => 'completed', 'notified_status' => 'completed']);

        Http::assertSent(fn ($request): bool => $request['target'] === '6285111111111'
            && str_contains($request['message'], 'sudah selesai dikerjakan')
            && str_contains($request['message'], 'ORD-DONE01')
            && str_contains($request['message'], 'Tanpa garansi pecah selama pengiriman.'));
    }

    public function test_completion_notification_is_not_sent_twice(): void
    {
        $this->makeOrderFor('ORD-DONE02', 'in_progress');

        $this->send(self::ADMIN_NUMBER, 'selesai ORD-DONE02')->assertOk();
        $firstCount = Http::recorded()->filter(
            fn (array $pair): bool => ($pair[0]->data()['target'] ?? null) === '6285111111111'
        )->count();

        // Menekan status yang sama lagi tidak boleh mengirim ulang.
        $this->send(self::ADMIN_NUMBER, 'selesai ORD-DONE02')->assertOk();
        $secondCount = Http::recorded()->filter(
            fn (array $pair): bool => ($pair[0]->data()['target'] ?? null) === '6285111111111'
        )->count();

        $this->assertSame($firstCount, $secondCount, 'Pemberitahuan selesai tidak boleh dikirim dua kali.');
    }

    public function test_admin_is_notified_when_a_payment_proof_arrives(): void
    {
        config(['services.gemini.api_key' => 'test-gemini-key', 'services.gemini.model' => 'test-model']);

        $this->makeOrderFor('ORD-PROOF9', 'menunggu_dp', [
            'payment_status' => 'unpaid',
            'requires_dp' => true,
            'dp_percent' => 50,
            'total_price' => 180000000,
            'dp_amount' => 90000000,
        ]);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://example.test/bukti2.jpg' => Http::response('bytes', 200, ['Content-Type' => 'image/jpeg']),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_readable' => true,
                        'looks_like_transfer_proof' => true,
                        'amount' => 90000000,
                        'bank' => 'BCA',
                        'confidence' => 'high',
                        'notes' => 'Terbaca jelas.',
                    ])]]],
                ]],
            ]),
        ]);

        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => self::CUSTOMER_NUMBER,
            'message' => 'bukti DP pesanan ORD-PROOF9',
            'url' => 'https://example.test/bukti2.jpg',
        ])->assertOk()->assertJson(['status' => 'replied']);

        // Pak Darno menerima ringkasan + perintah balasan cepat.
        Http::assertSent(fn ($request): bool => ($request['target'] ?? null) === self::ADMIN_NUMBER
            && str_contains((string) ($request['message'] ?? ''), 'Bukti bayar baru masuk')
            && str_contains((string) ($request['message'] ?? ''), 'ORD-PROOF9')
            && str_contains((string) ($request['message'] ?? ''), 'sudah bayar ORD-PROOF9'));

        // Pembeli juga menerima konfirmasi bahwa buktinya sudah masuk.
        Http::assertSent(fn ($request): bool => ($request['target'] ?? null) === self::CUSTOMER_NUMBER
            && str_contains((string) ($request['message'] ?? ''), 'Bukti transfernya sudah kami terima'));
    }

    public function test_image_only_webhook_payload_is_treated_as_a_payment_proof(): void
    {
        config(['services.gemini.api_key' => 'test-gemini-key', 'services.gemini.model' => 'test-model']);

        $this->makeOrderFor('ORD-IMG001', 'pending');

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
            'https://example.test/img.jpg' => Http::response('bytes', 200, ['Content-Type' => 'image/jpeg']),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_readable' => true,
                        'looks_like_transfer_proof' => true,
                        'amount' => 400000,
                        'bank' => 'BCA',
                        'confidence' => 'high',
                        'notes' => 'Jelas.',
                    ])]]],
                ]],
            ]),
        ]);

        // Fonnte mengirim gambar tanpa teks sama sekali.
        $this->postJson('/api/webhook/whatsapp?key=test-webhook-secret', [
            'sender' => self::CUSTOMER_NUMBER,
            'message' => '',
            'url' => 'https://example.test/img.jpg',
            'extension' => 'jpg',
        ])->assertOk()->assertJson(['status' => 'replied']);

        $this->assertDatabaseHas('orders', [
            'order_code' => 'ORD-IMG001',
            'payment_status' => 'awaiting_verification',
            'payment_proof_url' => 'https://example.test/img.jpg',
        ]);
    }

    /**
     * Buat satu pesanan milik nomor pelanggan uji.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrderFor(string $code, string $status, array $overrides = []): Order
    {
        $product = Product::query()->firstOrCreate(
            ['slug' => 'produk-uji'],
            [
                'name' => 'Produk Uji', 'category' => 'Vas bunga',
                'price' => 200000, 'est_minutes_per_unit' => 60,
                'description' => 'Produk untuk pengujian.', 'is_active' => true,
            ],
        );

        return Order::query()->create(array_merge([
            'order_code' => $code,
            'customer_name' => 'Dina',
            'customer_phone' => self::CUSTOMER_NUMBER,
            'product_id' => $product->id,
            'quantity' => 2,
            'core_team_units' => 2,
            'start_date' => today()->toDateString(),
            'estimated_finish_date' => today()->addDays(3)->toDateString(),
            'status' => $status,
            'warranty_note' => 'Tanpa garansi pecah selama pengiriman.',
        ], $overrides));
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
