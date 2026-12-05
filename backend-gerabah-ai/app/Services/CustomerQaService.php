<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Penjawab pertanyaan pelanggan.
 *
 * Model bahasa hanya menulis ulang fakta dari ShopKnowledge; ia dilarang
 * mengarang harga, stok, atau janji jadwal. Bila model gagal atau kosong,
 * jawabannya diganti balasan daftar harga langsung dari database.
 */
class CustomerQaService
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Kamu adalah asisten WhatsApp bengkel gerabah "Gerabah Darno" di Kasongan, Bantul, Yogyakarta.
Jawab pertanyaan pelanggan dengan lugas, ramah khas UMKM, dan langsung ke inti (maksimal 6 baris pendek).
Gunakan HANYA fakta pada bagian DATA BENGKEL di bawah. Jangan mengarang harga, stok, ukuran, atau janji jadwal.
Bila pertanyaannya tidak bisa dijawab dari DATA BENGKEL, katakan dengan jujur bahwa detail itu akan dikonfirmasi Pak Darno, lalu tawarkan langkah berikutnya (misal: kirim deskripsi untuk dibuatkan desain 3D).
Selalu sebut harga dalam Rupiah dengan format Rp 185.000. Jangan memakai markdown tabel atau heading.
Bila pelanggan menyebut satu produk, sebutkan nama, harga, ukuran, dan estimasi waktunya.
Bila pelanggan menanyakan jumlah banyak, sebutkan sisa slot hari ini dan aturan DP bila jumlahnya di atas 1.000 unit.
PROMPT;

    public function __construct(private ShopKnowledge $knowledge) {}

    /**
     * Jawab pertanyaan pelanggan. Null bila AI tidak tersedia/gagal, supaya
     * pemanggil bisa memakai balasan berbasis database.
     */
    public function answer(string $question, ?string $designCode = null): ?string
    {
        $provider = $this->usableProviders()[0] ?? null;

        if ($provider === null) {
            return null;
        }

        $context = $this->knowledge->context($designCode);

        try {
            $text = $this->ask($provider, $context, $question);
        } catch (Throwable) {
            return null;
        }

        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 900);
    }

    /**
     * Balasan cadangan dari database: daftar produk dan info penting bengkel.
     */
    public function fallbackAnswer(): string
    {
        $lines = ['Ini ringkasan yang bisa saya bantu sekarang:', ''];

        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(6)
            ->get();

        foreach ($products as $product) {
            $lines[] = '• '.$product->name.' — Rp '.number_format((float) $product->price, 0, ',', '.')
                .' ('.$product->est_minutes_per_unit.' menit/unit)';
        }

        $lines[] = '';
        $lines[] = 'Kirim "katalog" untuk daftar lengkap, "pengiriman" untuk kebijakan kirim, atau tulis detail keinginanmu untuk dibuatkan desain 3D.';

        return implode("\n", $lines);
    }

    /**
     * Provider AI yang kuncinya sudah dikonfigurasi, urut prioritas.
     *
     * @return array<int, string>
     */
    private function usableProviders(): array
    {
        return array_values(array_filter(
            ['groq', 'gemini'],
            fn (string $provider): bool => trim((string) config("services.{$provider}.api_key")) !== ''
                && trim((string) config("services.{$provider}.model")) !== '',
        ));
    }

    private function ask(string $provider, string $context, string $question): ?string
    {
        $apiKey = (string) config("services.{$provider}.api_key");
        $model = (string) config("services.{$provider}.model");
        $userPrompt = "DATA BENGKEL:\n{$context}\n\nPERTANYAAN PELANGGAN:\n{$question}";

        $response = $provider === 'gemini'
            ? $this->requestGemini($apiKey, $model, $userPrompt)
            : $this->requestGroq($apiKey, $model, $userPrompt);

        $response->throw();

        return $provider === 'gemini'
            ? data_get($response->json(), 'candidates.0.content.parts.0.text')
            : data_get($response->json(), 'choices.0.message.content');
    }

    private function requestGemini(string $apiKey, string $model, string $prompt): Response
    {
        return Http::timeout(30)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [
                    ['role' => 'user', 'parts' => [['text' => self::SYSTEM_PROMPT."\n\n{$prompt}"]]],
                ],
                'generationConfig' => ['maxOutputTokens' => 500, 'temperature' => 0.3],
            ]);
    }

    private function requestGroq(string $apiKey, string $model, string $prompt): Response
    {
        return Http::timeout(30)
            ->withToken($apiKey)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'max_tokens' => 500,
                'temperature' => 0.3,
            ]);
    }
}
