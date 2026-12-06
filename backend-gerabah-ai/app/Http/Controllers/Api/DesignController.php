<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Design3d;
use App\Services\DesignGenerationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class DesignController extends Controller
{
    public function generate(Request $request, DesignGenerationService $generator): JsonResponse
    {
        return $this->createDesign($request, $generator, 'web_customer');
    }

    public function generateForAdmin(Request $request, DesignGenerationService $generator): JsonResponse
    {
        return $this->createDesign($request, $generator, 'owner_studio');
    }

    public function show(string $design_code): JsonResponse
    {
        $design = Design3d::query()
            ->where('design_code', strtoupper($design_code))
            ->firstOrFail();

        return response()->json(['data' => $this->designPayload($design)]);
    }

    private function createDesign(Request $request, DesignGenerationService $generator, string $source): JsonResponse
    {
        $input = $request->validate([
            'prompt_text' => ['required', 'string', 'min:8', 'max:1200'],
            'provider' => $source === 'owner_studio'
                ? ['sometimes', 'required', 'in:gemini,groq']
                : ['prohibited'],
            'shape_type' => ['nullable', 'in:vas,kendi,mangkuk,pot,piring'],
            'height_cm' => ['nullable', 'numeric', 'min:5', 'max:200'],
            'diameter_cm' => ['nullable', 'numeric', 'min:4', 'max:150'],
            'color_hex' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'motif' => ['nullable', 'in:none,vertical_ribs,horizontal_grooves,spiral_groove,carved_waves,floral_carving,leaf_carving,batik_kawung,batik_parang,batik_megamendung'],
            'motif_density' => ['nullable', 'integer', 'min:1', 'max:5'],
            'motif_placement' => ['nullable', 'in:full,upper'],
            'base_design_code' => ['sometimes', 'required', 'string', 'max:24'],
            'reference_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $referenceImage = $request->file('reference_image');
        $provider = $source === 'web_customer' ? 'gemini' : ($input['provider'] ?? 'gemini');
        $providerLabel = $provider === 'groq' ? 'Groq' : 'Gemini';
        $currentDesign = isset($input['base_design_code'])
            ? Design3d::query()->where('design_code', strtoupper($input['base_design_code']))->firstOrFail()
            : null;
        $overrides = array_filter([
            'shape_type' => $input['shape_type'] ?? null,
            'height_cm' => isset($input['height_cm']) ? (float) $input['height_cm'] : null,
            'diameter_cm' => isset($input['diameter_cm']) ? (float) $input['diameter_cm'] : null,
            'color_hex' => $input['color_hex'] ?? null,
            'motif' => $input['motif'] ?? null,
            'motif_density' => isset($input['motif_density']) ? (int) $input['motif_density'] : null,
            'motif_placement' => $input['motif_placement'] ?? null,
        ], fn ($value) => $value !== null);
        $generationPrompt = $input['prompt_text'];

        if ($overrides !== []) {
            $generationPrompt .= "\n\nExplicit model constraints selected by the customer: "
                .json_encode($overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                .'. Apply these constraints and regenerate any dependent geometry so the 3D result matches.';
        }

        $usedAutomaticFallback = false;

        try {
            try {
                $generated = $generator->generate($generationPrompt, $provider, $currentDesign?->params_json, $referenceImage);
            } catch (ConnectionException|RequestException|RuntimeException|ValidationException $exception) {
                if ($source !== 'web_customer' || $referenceImage !== null) {
                    throw $exception;
                }

                report($exception);
                $usedAutomaticFallback = true;
                $generated = $generator->generate($generationPrompt, 'groq', $currentDesign?->params_json);
            }

            $params = $generated['parameters'];
        } catch (Throwable $exception) {
            report($exception);

            if ($exception instanceof ValidationException) {
                return response()->json([
                    'message' => 'AI mengembalikan parameter yang belum lengkap. Coba generate ulang atau sederhanakan prompt.',
                    'fields' => array_keys($exception->errors()),
                ], 422);
            }

            if ($exception instanceof RequestException && $exception->response->status() === 429) {
                return response()->json([
                    'message' => $referenceImage !== null
                        ? 'Layanan AI sedang membatasi permintaan gambar. Tunggu sebentar lalu coba lagi.'
                        : ($usedAutomaticFallback
                        ? 'Layanan AI utama dan cadangannya belum dapat menerima permintaan. Tunggu sebentar lalu coba lagi.'
                        : "Batas permintaan {$providerLabel} tercapai. Tunggu sebentar atau pilih provider lain."),
                ], 429);
            }

            if ($exception instanceof RequestException && $exception->response->status() === 503) {
                return response()->json([
                    'message' => $referenceImage !== null
                        ? 'Layanan AI gambar sedang sibuk. Coba lagi sebentar lagi.'
                        : ($usedAutomaticFallback
                        ? 'Layanan AI utama dan cadangannya sedang sibuk. Coba generate lagi sebentar lagi.'
                        : "Model {$providerLabel} sedang sibuk. Coba generate lagi sebentar lagi."),
                ], 503);
            }

            return response()->json([
                'message' => $referenceImage !== null
                    ? 'AI belum berhasil menganalisis gambar referensi. Coba gambar lain atau generate ulang.'
                    : ($usedAutomaticFallback
                    ? 'Generator AI utama dan cadangannya belum berhasil menyelesaikan desain. Coba lagi atau sederhanakan prompt.'
                    : "Generator {$providerLabel} belum berhasil menyelesaikan desain. Periksa konfigurasi atau coba prompt yang lebih sederhana."),
            ], 503);
        }

        $params = array_merge($params, $overrides);
        $params['title'] = trim($params['title']);
        $params['estimated_price_idr'] = (int) $params['estimated_price_idr'];
        $params['estimated_minutes_per_unit'] = (int) $params['estimated_minutes_per_unit'];

        do {
            $code = 'GD-'.Str::upper(Str::random(6));
        } while (Design3d::where('design_code', $code)->exists());

        $design = Design3d::create([
            'design_code' => $code,
            'source' => $source,
            'ai_provider' => $generated['provider'],
            'ai_model' => $generated['model'],
            'title' => $params['title'],
            'prompt_text' => $input['prompt_text'],
            'params_json' => $params,
            'estimated_price' => $params['estimated_price_idr'],
            'est_minutes_per_unit' => $params['estimated_minutes_per_unit'],
        ]);

        return response()->json([
            'data' => $this->designPayload($design),
            'preview_path' => '/preview/'.$design->design_code,
            'preview_url' => rtrim(config('services.frontend.url'), '/').'/preview/'.$design->design_code,
        ], 201);
    }

    private function designPayload(Design3d $design): array
    {
        return [
            'design_code' => $design->design_code,
            'source' => $design->source,
            'ai_provider' => $design->ai_provider,
            'ai_model' => $design->ai_model,
            'title' => $design->title,
            'prompt_text' => $design->prompt_text,
            'params_json' => $design->params_json,
            'estimated_price' => (float) $design->estimated_price,
            'est_minutes_per_unit' => $design->est_minutes_per_unit,
            'is_published_to_catalog' => $design->is_published_to_catalog,
        ];
    }
}
