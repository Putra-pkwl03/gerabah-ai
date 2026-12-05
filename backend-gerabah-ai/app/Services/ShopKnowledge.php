<?php

namespace App\Services;

use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopSetting;

/**
 * Sumber fakta untuk balasan bot.
 *
 * Semua yang boleh disebut bot diambil dari sini: katalog, info bengkel, sisa
 * kapasitas, dan satu desain bila kodenya disebut. AI tidak pernah diberi izin
 * mengarang harga atau stok, jadi jawabannya selalu bisa ditelusuri ke database.
 */
class ShopKnowledge
{
    /**
     * Susun konteks ringkas untuk model bahasa.
     */
    public function context(?string $designCode = null): string
    {
        $sections = [
            $this->catalogSection(),
            $this->shopSection(),
            $this->capacitySection(),
        ];

        if ($designCode !== null) {
            $design = Design3d::query()
                ->where('design_code', strtoupper($designCode))
                ->first();

            if ($design) {
                $sections[] = $this->designSection($design);
            }
        }

        return implode("\n\n", array_filter($sections));
    }

    /**
     * Daftar produk aktif beserta harga dan spesifikasinya.
     */
    private function catalogSection(): string
    {
        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($products->isEmpty()) {
            return 'KATALOG: belum ada produk aktif.';
        }

        $lines = ['KATALOG PRODUK AKTIF:'];

        foreach ($products as $product) {
            $specs = [];
            if ($product->height_cm) {
                $specs[] = 'tinggi '.$this->number($product->height_cm).' cm';
            }
            if ($product->diameter_cm) {
                $specs[] = 'diameter '.$this->number($product->diameter_cm).' cm';
            }
            $specs[] = 'estimasi '.$product->est_minutes_per_unit.' menit/unit';

            $lines[] = '- '.$product->name.' | kategori: '.$product->category
                .' | harga: Rp '.number_format((float) $product->price, 0, ',', '.')
                .' | '.implode(', ', $specs)
                .' | slug: '.$product->slug;

            if ($product->description) {
                $lines[] = '  keterangan: '.$this->shorten($product->description, 180);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Kebijakan dan info bengkel.
     */
    private function shopSection(): string
    {
        $settings = ShopSetting::query()
            ->whereIn('key', ['shipping_warranty_policy', 'dp_policy', 'workshop_address'])
            ->pluck('value', 'key');

        return implode("\n", [
            'INFO BENGKEL:',
            '- nama: Bengkel Gerabah Darno, Kasongan, Bantul, Yogyakarta',
            '- alamat: '.($settings['workshop_address'] ?? 'Kasongan, Bantul, Yogyakarta'),
            '- jam kerja: Senin–Sabtu, 08.00–16.00 WIB',
            '- kebijakan pengiriman: '.($settings['shipping_warranty_policy'] ?? 'Tanpa garansi pecah selama pengiriman.'),
            '- kebijakan pembayaran: '.($settings['dp_policy'] ?? 'Uang muka dan jadwal disepakati langsung dengan bengkel.'),
            '- pesanan di atas '.number_format(Order::DP_THRESHOLD_UNITS, 0, ',', '.').' unit wajib DP '
                .Order::DP_MIN_PERCENT.'–'.Order::DP_MAX_PERCENT.'%.',
            '- teknik: hand-thrown / putar tangan, dibakar sabar, cocok untuk dekorasi dan pemakaian harian.',
        ]);
    }

    /**
     * Sisa kapasitas hari ini, supaya jawaban jadwal konsisten dengan dashboard.
     */
    private function capacitySection(): string
    {
        $planner = app(CapacityPlanner::class);

        return implode("\n", [
            'KAPASITAS HARI INI:',
            '- sisa slot tim inti: '.$planner->availableToday(false).' unit',
            '- sisa slot perajin tetangga: '.$planner->availableToday(true).' unit',
            '- pesanan besar dikerjakan bertahap bersama perajin tetangga.',
        ]);
    }

    /**
     * Detail satu desain 3D bila kodenya disebut pelanggan.
     */
    private function designSection(Design3d $design): string
    {
        $params = $design->params_json ?? [];

        $lines = [
            'DESAIN YANG SEDANG DIBICARAKAN:',
            '- kode: '.$design->design_code,
            '- judul: '.$design->title,
            '- bentuk: '.($params['shape_type'] ?? '-'),
            '- ukuran: tinggi '.$this->number($params['height_cm'] ?? null).' cm, diameter '.$this->number($params['diameter_cm'] ?? null).' cm',
            '- warna: '.($params['color_hex'] ?? '-'),
            '- finishing: '.($params['finish'] ?? '-').', motif: '.($params['motif'] ?? '-'),
            '- estimasi harga: Rp '.number_format((float) $design->estimated_price, 0, ',', '.'),
            '- estimasi waktu: '.$design->est_minutes_per_unit.' menit/unit',
        ];

        if (! empty($params['craft_notes'])) {
            $lines[] = '- catatan pengrajin: '.$this->shorten((string) $params['craft_notes'], 220);
        }

        if ($design->prompt_text) {
            $lines[] = '- permintaan pelanggan: '.$this->shorten((string) $design->prompt_text, 180);
        }

        return implode("\n", $lines);
    }

    private function number(mixed $value): string
    {
        if ($value === null || ! is_numeric($value)) {
            return '-';
        }

        return rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ',');
    }

    private function shorten(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) <= $limit ? $text : mb_substr($text, 0, $limit - 1).'…';
    }
}
