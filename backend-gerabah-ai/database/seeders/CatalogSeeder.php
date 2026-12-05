<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        Product::query()
            ->whereIn('slug', ['vas-lembah', 'kendi-sela', 'mangkuk-rona'])
            ->update(['is_active' => false]);

        $products = [
            ['slug' => 'pot-tabung-membulat', 'name' => 'Pot Tabung Membulat', 'image_url' => '/products/01_pot_tabung_membulat.png'],
            ['slug' => 'pot-bibir-bergelombang', 'name' => 'Pot Bibir Bergelombang', 'image_url' => '/products/02_pot_bibir_bergelombang.png'],
            ['slug' => 'pot-tabung-lurus', 'name' => 'Pot Tabung Lurus', 'image_url' => '/products/03_pot_tabung_lurus.png'],
            ['slug' => 'pot-tabung-sederhana', 'name' => 'Pot Tabung Sederhana', 'image_url' => '/products/04_pot_tabung_sederhana.png'],
            ['slug' => 'pot-bulat-bibir-gulung', 'name' => 'Pot Bulat Bibir Gulung', 'image_url' => '/products/05_pot_bulat_bibir_gulung.png'],
            ['slug' => 'pot-gembung-bibir-lebar', 'name' => 'Pot Gembung Bibir Lebar', 'image_url' => '/products/06_pot_gembung_bibir_lebar.png'],
        ];

        foreach ($products as $product) {
            Product::updateOrCreate(
                ['slug' => $product['slug']],
                [
                    'name' => $product['name'],
                    'category' => 'Pot gerabah',
                    'price' => null,
                    'image_url' => $product['image_url'],
                    'est_minutes_per_unit' => 60,
                    'description' => null,
                    'is_active' => true,
                ],
            );
        }
    }
}
