<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pembaca bukti pembayaran.
 *
 * Mengirim gambar bukti transfer ke Gemini (multimodal) dan mengembalikan
 * ringkasan terstruktur. Bot TIDAK memutuskan sendiri bahwa pembayaran sah —
 * hasil bacaan hanya dipakai untuk menandai `awaiting_verification` supaya
 * Pak Darno tetap memegang keputusan akhir di dashboard.
 */
class PaymentProofVerifier
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Kamu membantu bengkel gerabah di Indonesia memeriksa foto bukti transfer.
Baca gambar lalu kembalikan tepat satu objek JSON dengan skema yang diminta.
Nilai apa adanya: kalau angka atau tujuan tidak terbaca, isi null dan jelaskan di notes.
Jangan mengarang nominal. `is_readable` bernilai false bila foto gelap, buram, terpotong, atau bukan bukti transfer.
`looks_like_transfer_proof` bernilai false bila gambar jelas bukan bukti transfer (misal foto gerabah atau meme).
Tulis `notes` singkat dalam Bahasa Indonesia, maksimal 240 karakter, menyebut hal yang perlu dicek ulang.
PROMPT;

    /**
     * Baca satu gambar bukti transfer.
     *
     * @return array{is_readable: bool, looks_like_transfer_proof: bool, amount: int|null, bank: string|null, destination: string|null, transfer_date: string|null, reference: string|null, confidence: string, notes: string, provider: string, model: string}
     */
    public function read(string $imageUrl, string $provider = 'gemini'): array
    {
        $apiKey = (string) config("services.{$provider}.api_key");
        $model = (string) config("services.{$provider}.model");

        if ($apiKey === '' || $model === '') {
            throw new RuntimeException("Pembaca bukti bayar {$provider} belum dikonfigurasi.");
        }

        $image = $this->fetchImage($imageUrl);
        $response = $this->requestGemini($apiKey, $model, $image['mime'], $image['data']);

        $response->throw();
        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Pembaca bukti bayar tidak mengembalikan bacaan.');
        }

        $decoded = json_decode($this->stripMarkdownFence($text), true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Bacaan bukti bayar bukan JSON yang valid.');
        }

        return [
            'is_readable' => (bool) ($decoded['is_readable'] ?? false),
            'looks_like_transfer_proof' => (bool) ($decoded['looks_like_transfer_proof'] ?? false),
            'amount' => isset($decoded['amount']) && is_numeric($decoded['amount']) ? (int) $decoded['amount'] : null,
            'bank' => $this->clean($decoded['bank'] ?? null),
            'destination' => $this->clean($decoded['destination'] ?? null),
            'transfer_date' => $this->clean($decoded['transfer_date'] ?? null),
            'reference' => $this->clean($decoded['reference'] ?? null),
            'confidence' => in_array($decoded['confidence'] ?? null, ['low', 'medium', 'high'], true)
                ? $decoded['confidence']
                : 'low',
            'notes' => mb_substr(trim((string) ($decoded['notes'] ?? '')), 0, 240),
            'provider' => $provider,
            'model' => $model,
        ];
    }

    /**
     * Ambil gambar dan pastikan jenisnya didukung Gemini inline data.
     *
     * @return array{mime: string, data: string}
     */
    private function fetchImage(string $imageUrl): array
    {
        $response = Http::timeout(20)->get($imageUrl);
        $response->throw();

        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

        if (! in_array($mime, $allowed, true)) {
            throw new RuntimeException("Format gambar {$mime} belum didukung.");
        }

        return ['mime' => $mime, 'data' => base64_encode($response->body())];
    }

    private function requestGemini(string $apiKey, string $model, string $mimeType, string $base64): Response
    {
        return Http::timeout(45)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['text' => self::SYSTEM_PROMPT],
                        ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                    ],
                ]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => $this->geminiSchema(),
                    'maxOutputTokens' => 600,
                    'temperature' => 0.1,
                ],
            ]);
    }

    private function stripMarkdownFence(string $text): string
    {
        return preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)) ?? trim($text);
    }

    private function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, 160);
    }

    private function geminiSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'is_readable' => ['type' => 'BOOLEAN'],
                'looks_like_transfer_proof' => ['type' => 'BOOLEAN'],
                'amount' => ['type' => 'INTEGER', 'nullable' => true],
                'bank' => ['type' => 'STRING', 'nullable' => true],
                'destination' => ['type' => 'STRING', 'nullable' => true],
                'transfer_date' => ['type' => 'STRING', 'nullable' => true],
                'reference' => ['type' => 'STRING', 'nullable' => true],
                'confidence' => ['type' => 'STRING', 'enum' => ['low', 'medium', 'high']],
                'notes' => ['type' => 'STRING'],
            ],
            'required' => ['is_readable', 'looks_like_transfer_proof', 'confidence', 'notes'],
        ];
    }
}
