<?php

namespace Tests\Feature;

use App\Models\Design3d;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DesignRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_revision_uses_saved_design_as_context_without_default_overrides(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'test-model',
        ]);

        $currentParameters = $this->designParameters();
        Design3d::create([
            'design_code' => 'GD-BASE01',
            'source' => 'web_customer',
            'ai_provider' => 'gemini',
            'ai_model' => 'test-model',
            'title' => 'Vas awal',
            'prompt_text' => 'Vas terakota',
            'params_json' => $currentParameters,
            'estimated_price' => $currentParameters['estimated_price_idr'],
            'est_minutes_per_unit' => $currentParameters['estimated_minutes_per_unit'],
        ]);

        $revisedParameters = $this->designParameters();
        $revisedParameters['title'] = 'Mangkuk biru';
        $revisedParameters['shape_type'] = 'mangkuk';
        $revisedParameters['color_hex'] = '#336699';
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($revisedParameters)]]],
                ]],
            ]),
        ]);

        $response = $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Ubah vas ini menjadi mangkuk biru',
            'base_design_code' => 'GD-BASE01',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.ai_provider', 'gemini')
            ->assertJsonPath('data.params_json.shape_type', 'mangkuk')
            ->assertJsonPath('data.params_json.color_hex', '#336699');

        Http::assertSent(function (ClientRequest $request): bool {
            $text = data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($text, '"shape_type":"vas"')
                && str_contains($text, 'Ubah vas ini menjadi mangkuk biru')
                && str_contains($text, 'preserve every existing detail');
        });
    }

    public function test_customer_generation_falls_back_to_groq_when_gemini_is_rate_limited(): void
    {
        config([
            'services.gemini.api_key' => 'gemini-test-key',
            'services.gemini.model' => 'gemini-test-model',
            'services.groq.api_key' => 'groq-test-key',
            'services.groq.model' => 'groq-test-model',
        ]);

        $parameters = $this->designParameters();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'busy']], 429),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($parameters)]]],
            ]),
        ]);

        $response = $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas warna tanah merah',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.ai_provider', 'groq')
            ->assertJsonPath('data.ai_model', 'groq-test-model');

        Http::assertSentCount(2);
    }

    public function test_customer_generation_reports_when_both_providers_are_unavailable(): void
    {
        config([
            'services.gemini.api_key' => 'gemini-test-key',
            'services.gemini.model' => 'gemini-test-model',
            'services.groq.api_key' => 'groq-test-key',
            'services.groq.model' => 'groq-test-model',
        ]);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'busy']], 429),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response(['error' => ['message' => 'busy']], 429),
        ]);

        $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas warna tanah merah',
        ])->assertStatus(429)
            ->assertJsonPath('message', 'Layanan AI utama dan cadangannya belum dapat menerima permintaan. Tunggu sebentar lalu coba lagi.');
    }

    public function test_customer_cannot_choose_an_ai_provider(): void
    {
        $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas warna tanah merah',
            'provider' => 'groq',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('provider');
    }

    private function designParameters(): array
    {
        return [
            'title' => 'Vas awal',
            'shape_type' => 'vas',
            'height_cm' => 42,
            'diameter_cm' => 22,
            'neck_ratio' => 0.46,
            'belly_ratio' => 1,
            'base_ratio' => 0.55,
            'shoulder_ratio' => 0.86,
            'foot_height_ratio' => 0.08,
            'rim_flare_ratio' => 1.04,
            'wall_thickness_ratio' => 0.04,
            'color_hex' => '#ad563f',
            'finish' => 'satin',
            'motif' => 'none',
            'surface_texture' => 'smooth',
            'rim_style' => 'plain',
            'foot_style' => 'flat',
            'handle_count' => 0,
            'spout_ratio' => 0,
            'detail_level' => 3,
            'estimated_minutes_per_unit' => 60,
            'estimated_price_idr' => 100000,
            'craft_notes' => 'Catatan pembuatan.',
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
