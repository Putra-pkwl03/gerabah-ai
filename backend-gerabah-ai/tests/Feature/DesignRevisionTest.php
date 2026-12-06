<?php

namespace Tests\Feature;

use App\Models\Design3d;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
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
                && str_contains($text, 'preserve every existing detail')
                && str_contains($text, 'if no motif is requested for a new design, set motif to none');
        });
    }

    public function test_customer_can_generate_a_plate_with_a_lid_and_sized_handles(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'test-model',
        ]);

        $parameters = $this->designParameters();
        $parameters['shape_type'] = 'piring';
        $parameters['height_cm'] = 6;
        $parameters['diameter_cm'] = 30;
        $parameters['has_lid'] = true;
        $parameters['lid_style'] = 'dome';
        $parameters['lid_height_ratio'] = 0.18;
        $parameters['lid_knob_ratio'] = 0.08;
        $parameters['handle_count'] = 2;
        $parameters['handle_top_ratio'] = 0.92;
        $parameters['handle_bottom_ratio'] = 0.78;
        $parameters['handle_protrusion_ratio'] = 0.2;
        $parameters['handle_thickness_ratio'] = 0.045;
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($parameters)]]],
                ]],
            ]),
        ]);

        $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat piring saji ceper dengan tutup kubah dan gagang kecil',
            'shape_type' => 'piring',
            'height_cm' => 6,
            'diameter_cm' => 30,
        ])->assertCreated()
            ->assertJsonPath('data.params_json.shape_type', 'piring')
            ->assertJsonPath('data.params_json.has_lid', true)
            ->assertJsonPath('data.params_json.lid_style', 'dome')
            ->assertJsonPath('data.params_json.handle_count', 2)
            ->assertJsonPath('data.params_json.handle_top_ratio', 0.92)
            ->assertJsonPath('data.params_json.handle_bottom_ratio', 0.78);
    }

    public function test_customer_can_select_and_persist_a_decorative_motif_and_density(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'test-model',
        ]);

        $parameters = $this->designParameters();
        $parameters['motif'] = 'floral_carving';
        $parameters['motif_density'] = 2;
        $parameters['motif_placement'] = 'full';
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($parameters)]]],
                ]],
            ]),
        ]);

        $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas dengan motif batik parang rapat',
            'motif' => 'batik_parang',
            'motif_density' => 5,
            'motif_placement' => 'upper',
        ])->assertCreated()
            ->assertJsonPath('data.params_json.motif', 'batik_parang')
            ->assertJsonPath('data.params_json.motif_density', 5)
            ->assertJsonPath('data.params_json.motif_placement', 'upper');

        Http::assertSent(function (ClientRequest $request): bool {
            $text = data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($text, '"motif":"batik_parang"')
                && str_contains($text, '"motif_density":5')
                && str_contains($text, '"motif_placement":"upper"');
        });
    }

    public function test_customer_reference_image_is_sent_to_gemini_for_visual_analysis(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'test-model',
        ]);

        $parameters = $this->designParameters();
        $parameters['decoration_bands'] = [[
            'height_ratio' => 0.72,
            'width_ratio' => 0.08,
            'pattern' => 'diamonds',
            'color_hex' => '#174e63',
            'accent_color_hex' => '#d43a32',
        ]];
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($parameters)]]],
                ]],
            ]),
        ]);

        $this->post('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas mengikuti bentuk gambar ini',
            'reference_image' => UploadedFile::fake()->image('vas.png'),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.params_json.decoration_bands.0.pattern', 'diamonds')
            ->assertJsonPath('data.params_json.decoration_bands.0.color_hex', '#174e63');

        Http::assertSent(function (ClientRequest $request): bool {
            $parts = data_get($request->data(), 'contents.0.parts', []);
            $image = data_get($parts, '1.inline_data');

            return str_contains(data_get($parts, '0.text', ''), 'Analyze the attached reference systematically')
                && str_contains(data_get($parts, '0.text', ''), 'Encode the bands separately in decoration_bands')
                && data_get($image, 'mime_type') === 'image/png'
                && is_string(data_get($image, 'data'))
                && base64_decode($image['data'], true) !== false;
        });
    }

    public function test_customer_reference_image_rejects_unsupported_types(): void
    {
        Http::fake();

        $this->post('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas mengikuti gambar referensi ini',
            'reference_image' => UploadedFile::fake()->create('referensi.gif', 20, 'image/gif'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonValidationErrors('reference_image');

        Http::assertNothingSent();
    }

    public function test_reference_image_is_not_dropped_to_the_text_only_fallback(): void
    {
        config([
            'services.gemini.api_key' => 'gemini-test-key',
            'services.gemini.model' => 'gemini-test-model',
            'services.groq.api_key' => 'groq-test-key',
            'services.groq.model' => 'groq-test-model',
        ]);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'busy']], 429),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($this->designParameters())]]],
            ]),
        ]);

        $this->post('/api/public/designs/generate', [
            'prompt_text' => 'Buat vas mengikuti gambar referensi ini',
            'reference_image' => UploadedFile::fake()->image('referensi.png'),
        ], ['Accept' => 'application/json'])->assertStatus(429)
            ->assertJsonPath('message', 'Layanan AI sedang membatasi permintaan gambar. Tunggu sebentar lalu coba lagi.');

        Http::assertSentCount(1);
    }

    public function test_generation_rejects_handles_with_reversed_attachment_heights(): void
    {
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'test-model',
        ]);

        $parameters = $this->designParameters();
        $parameters['handle_count'] = 1;
        $parameters['handle_top_ratio'] = 0.35;
        $parameters['handle_bottom_ratio'] = 0.8;
        $invalidResponse = [
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode($parameters)]]],
            ]],
        ];
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($invalidResponse),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($parameters)]]],
            ]),
        ]);

        $this->postJson('/api/public/designs/generate', [
            'prompt_text' => 'Buat kendi dengan satu gagang besar',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'AI mengembalikan parameter yang belum lengkap. Coba generate ulang atau sederhanakan prompt.')
            ->assertJsonPath('fields.0', 'handle_top_ratio');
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
            'motif_density' => 3,
            'motif_placement' => 'full',
            'decoration_bands' => [],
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
