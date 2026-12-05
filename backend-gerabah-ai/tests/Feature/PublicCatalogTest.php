<?php

namespace Tests\Feature;

use App\Models\Product;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_seeder_creates_all_six_products_without_inventing_prices(): void
    {
        Product::query()->create([
            'slug' => 'vas-lembah',
            'name' => 'Vas Lembah',
            'category' => 'Vas bunga',
            'price' => 285000,
            'est_minutes_per_unit' => 95,
            'is_active' => true,
        ]);

        (new CatalogSeeder)->run();
        (new CatalogSeeder)->run();

        $this->assertDatabaseCount('products', 7);
        $this->assertDatabaseHas('products', ['slug' => 'vas-lembah', 'is_active' => false]);
        $this->assertDatabaseHas('products', [
            'slug' => 'pot-tabung-membulat',
            'price' => null,
            'image_url' => '/products/01_pot_tabung_membulat.png',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('products', [
            'slug' => 'pot-gembung-bibir-lebar',
            'price' => null,
            'image_url' => '/products/06_pot_gembung_bibir_lebar.png',
            'is_active' => true,
        ]);
        $this->getJson('/api/public/catalog')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'pot-tabung-membulat')
            ->assertJsonPath('data.5.slug', 'pot-gembung-bibir-lebar');
    }

    public function test_it_returns_product_images_and_unset_prices_in_the_public_catalog(): void
    {
        Product::query()->create([
            'slug' => 'pot-tabung-membulat',
            'name' => 'Pot Tabung Membulat',
            'category' => 'Pot gerabah',
            'price' => null,
            'image_url' => '/products/01_pot_tabung_membulat.png',
            'est_minutes_per_unit' => 60,
            'is_active' => true,
        ]);

        $this->getJson('/api/public/catalog')
            ->assertOk()
            ->assertJsonPath('data.0.image_url', '/products/01_pot_tabung_membulat.png')
            ->assertJsonPath('data.0.price', null);
    }
}
