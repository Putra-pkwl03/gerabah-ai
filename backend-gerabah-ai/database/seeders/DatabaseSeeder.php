<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword = env('ADMIN_PASSWORD');
        if (! is_string($adminPassword) || strlen($adminPassword) < 16) {
            throw new RuntimeException('Set ADMIN_PASSWORD minimal 16 karakter di file .env sebelum menjalankan seeder.');
        }

        User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'pakdarno@gerabah.local')],
            [
                'name' => 'Pak Darno',
                'password' => $adminPassword,   
                'is_admin' => true,
            ],
        );

        $catalog = [
            ['code' => 'GD-014', 'slug' => 'vas-lembah', 'name' => 'Vas Lembah', 'category' => 'Vas bunga · Edisi tanah', 'price' => 285000, 'height' => 42, 'diameter' => 18, 'shape' => 'vas', 'color' => '#b85d43', 'minutes' => 95, 'prompt' => 'Vas tinggi dengan bahu membulat dan leher ramping.'],
            ['code' => 'GD-021', 'slug' => 'kendi-sela', 'name' => 'Kendi Sela', 'category' => 'Kendi air · Putar tangan', 'price' => 195000, 'height' => 27, 'diameter' => 21, 'shape' => 'kendi', 'color' => '#648b79', 'minutes' => 75, 'prompt' => 'Kendi bulat dengan leher pendek dan badan berisi.'],
            ['code' => 'GD-033', 'slug' => 'mangkuk-rona', 'name' => 'Mangkuk Rona', 'category' => 'Mangkuk saji · Glasir satin', 'price' => 145000, 'height' => 12, 'diameter' => 26, 'shape' => 'mangkuk', 'color' => '#d2a64e', 'minutes' => 50, 'prompt' => 'Mangkuk lebar dangkal dengan bibir lembut.'],
        ];

        foreach ($catalog as $item) {
            $design = Design3d::updateOrCreate(
                ['design_code' => $item['code']],
                [
                    'source' => 'owner_studio',
                    'title' => $item['name'],
                    'prompt_text' => $item['prompt'],
                    'params_json' => [
                        'title' => $item['name'], 'shape_type' => $item['shape'],
                        'height_cm' => $item['height'], 'diameter_cm' => $item['diameter'],
                        'color_hex' => $item['color'], 'neck_ratio' => 0.45,
                        'belly_ratio' => 1, 'base_ratio' => 0.55,
                        'finish' => 'matte_terracotta', 'motif' => 'hand_thrown',
                        'estimated_minutes_per_unit' => $item['minutes'],
                        'estimated_price_idr' => $item['price'],
                        'craft_notes' => 'Dibentuk dengan teknik putar tangan di bengkel Kasongan.',
                    ],
                    'estimated_price' => $item['price'],
                    'est_minutes_per_unit' => $item['minutes'],
                    'is_published_to_catalog' => true,
                ],
            );

            Product::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'design_3d_id' => $design->id, 'name' => $item['name'],
                    'category' => $item['category'], 'price' => $item['price'],
                    'height_cm' => $item['height'], 'diameter_cm' => $item['diameter'],
                    'est_minutes_per_unit' => $item['minutes'],
                    'description' => $item['prompt'], 'is_active' => true,
                ],
            );
        }

        $this->call(CatalogSeeder::class);

        ProductionCapacity::updateOrCreate(
            ['group_code' => 'core_team'],
            ['group_name' => 'Tim inti', 'worker_count' => 3, 'daily_capacity_units' => 25, 'is_active' => true],
        );
        ProductionCapacity::updateOrCreate(
            ['group_code' => 'neighbor_network'],
            ['group_name' => 'Perajin tetangga', 'worker_count' => 5, 'daily_capacity_units' => 20, 'is_active' => true],
        );

        $firstProduct = Product::where('slug', 'vas-lembah')->firstOrFail();
        Order::updateOrCreate(
            ['order_code' => 'ORD-24018'],
            [
                'customer_name' => 'Maya Kurnia', 'customer_phone' => '628123450001',
                'product_id' => $firstProduct->id, 'quantity' => 4,
                'core_team_units' => 4, 'neighbor_units' => 0,
                'start_date' => now()->toDateString(),
                'estimated_finish_date' => now()->addDays(8)->toDateString(),
                'status' => 'in_progress',
                'payment_status' => 'paid',
                'requires_dp' => false,
                'total_price' => 4 * 285000,
                'warranty_note' => 'Tanpa garansi pecah selama pengiriman',
                'notes' => 'Data contoh untuk demo dashboard.',
            ],
        );
        Order::updateOrCreate(
            ['order_code' => 'ORD-24019'],
            [
                'customer_name' => 'Studio Loka', 'customer_phone' => '628123450002',
                'product_id' => Product::where('slug', 'mangkuk-rona')->value('id'),
                'quantity' => 1200, 'core_team_units' => 800, 'neighbor_units' => 400,
                'start_date' => now()->addDay()->toDateString(),
                'estimated_finish_date' => now()->addDays(11)->toDateString(),
                'status' => 'menunggu_dp',
                'payment_status' => 'unpaid',
                'requires_dp' => true,
                'dp_percent' => 50,
                'total_price' => 1200 * 145000,
                'dp_amount' => 1200 * 145000 * 0.5,
                'warranty_note' => 'Tanpa garansi pecah selama pengiriman',
                'notes' => 'Data contoh pesanan besar untuk demo alur DP di dashboard.',
            ],
        );

        foreach ([
            'wa_bot_number' => '6285117188786',
            'admin_wa_number' => env('FONNTE_ADMIN_NUMBER', ''),
            'shipping_warranty_policy' => 'Tanpa garansi pecah selama pengiriman.',
            'dp_policy' => 'Uang muka dan jadwal disepakati langsung dengan bengkel.',
            'workshop_address' => 'Kasongan, Bantul, Yogyakarta',
        ] as $key => $value) {
            ShopSetting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }
}
