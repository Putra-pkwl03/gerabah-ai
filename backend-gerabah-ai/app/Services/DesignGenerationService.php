<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class DesignGenerationService
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a senior ceramic product designer for a real hand-thrown pottery workshop in Kasongan, Indonesia. Turn the customer's brief into a manufacturable, visually refined vessel. Return exactly one JSON object matching the supplied schema. Write title and craft_notes in Bahasa Indonesia. Never invent impossible floating parts. profile_points must contain 8 to 12 ordered cross-section points from foot (height_ratio 0) to rim (height_ratio 1); radius_ratio is relative to the vessel's widest radius and must be positive. Use shape_type piring for shallow, wide plates and make the profile reflect the requested height-to-diameter proportion. Set has_lid only when a fitted lid is requested; choose its style and proportions to match the rim. Handle top and bottom ratios are normalized heights, with the top above the bottom; protrusion and thickness are fractions of the vessel radius. Shape, rim, foot, lid, handle, texture and motif fields must describe the same coherent object. Only add a motif when the customer's current brief or visible reference image explicitly requests one; if no motif is requested for a new design, set motif to none and keep the surface plain. For a requested motif, use floral_carving for carved flowers, leaf_carving for carved leaves, or batik_kawung, batik_parang, and batik_megamendung for the named batik patterns; motif_density from 1 to 5 controls their spacing. Use motif_placement upper only when the customer asks for a motif on the upper part, near the rim, or at the top; otherwise use full for a requested motif. When revising a design, preserve an existing motif unless the customer asks to remove or change it. For painted decoration visible in a reference, describe every separate horizontal decoration band in decoration_bands with its center height_ratio measured from the foot (0) to rim (1), width_ratio, pattern, base color_hex, and accent_color_hex. Capture the number, order, spacing, palette, and shape of bands as seen; use up to 6 bands, and use an empty array when there are none. Available band patterns are diamonds, triangles, chevrons, waves, dots, and stripes. Use motif none when decoration_bands describe the surface pattern so a generic motif does not cover it. When analyzing a reference image, first identify the silhouette (base, belly, shoulder, neck, rim), opening and rim profile, handle count and attachment points, dominant clay color, then each decoration band's position, width, colors and geometry. Translate only visible features; ignore watermarks, background, and artifacts, and do not invent hidden details. Give a tasteful contemporary design with clearly readable silhouette, realistic proportions, and practical construction notes. Keep prices and labor estimates realistic for hand-made pottery in Indonesian Rupiah and minutes. When current design parameters are provided, treat the customer's brief as a revision: preserve every existing detail the customer did not ask to change, and update all fields needed to make the requested change visible in the 3D model.
PROMPT;

    public function generate(string $prompt, string $provider, ?array $currentParameters = null, ?UploadedFile $referenceImage = null): array
    {
        $providerConfig = config("services.{$provider}");
        $apiKey = data_get($providerConfig, 'api_key');
        $model = data_get($providerConfig, 'model');

        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException("API key provider {$provider} belum dikonfigurasi.");
        }

        if (! is_string($model) || $model === '') {
            throw new RuntimeException("Model provider {$provider} belum dikonfigurasi.");
        }

        if ($referenceImage !== null && $provider !== 'gemini') {
            throw new RuntimeException("Provider {$provider} tidak mendukung gambar referensi.");
        }

        if ($currentParameters !== null) {
            $currentDesign = json_encode($currentParameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $prompt = "Current design parameters (JSON):\n{$currentDesign}\n\n"
                ."Customer revision request:\n{$prompt}\n\n"
                .'Preserve the current design wherever the revision request does not ask for a change.';
        }

        $response = $provider === 'gemini'
            ? $this->requestGemini($apiKey, $model, $prompt, $referenceImage)
            : $this->requestGroq($apiKey, $model, $prompt);

        $response->throw();
        $text = $provider === 'gemini'
            ? data_get($response->json(), 'candidates.0.content.parts.0.text')
            : data_get($response->json(), 'choices.0.message.content');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException("Provider {$provider} tidak mengembalikan rancangan.");
        }

        $decoded = json_decode($this->stripMarkdownFence($text), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("Respons provider {$provider} bukan JSON yang valid.");
        }

        return [
            'parameters' => $this->validateParameters($decoded),
            'provider' => $provider,
            'model' => $model,
        ];
    }

    private function requestGemini(string $apiKey, string $model, string $prompt, ?UploadedFile $referenceImage = null): Response
    {
        $text = self::SYSTEM_PROMPT
            ."\n\nCustomer brief: {$prompt}"
            ."\n\nGeometric ranges: height 5-200 cm, diameter 4-150 cm, profile ratios 0.025-1.1. profile_points must contain 8-12 objects with increasing height_ratio from 0 to 1. For handles, keep handle_top_ratio greater than handle_bottom_ratio. lid_height_ratio is a fraction of body height; handle_protrusion_ratio and handle_thickness_ratio are fractions of the body's widest radius. decoration_bands has at most 6 entries; each center height_ratio is 0.05-0.95 from foot to rim and width_ratio is 0.01-0.2 of body height.";
        $parts = [['text' => $text]];

        if ($referenceImage !== null) {
            $parts[0]['text'] .= "\n\nAnalyze the attached reference systematically: derive the vessel silhouette from base to rim, its opening and rim, handle count and attachment points, body color, and each visible horizontal decoration band with its vertical position, relative width, pattern geometry, and colors. Encode the bands separately in decoration_bands so the 3D preview can render their different positions and palettes. Treat the written dimensions and instructions as authoritative. Ignore watermarks and background artifacts. Do not assume unseen details; make a practical pottery design consistent with the visible reference.";
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $referenceImage->getMimeType(),
                    'data' => base64_encode($referenceImage->getContent()),
                ],
            ];
        }

        return $this->withRetries(fn () => Http::timeout(60)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [
                    ['role' => 'user', 'parts' => $parts],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => $this->geminiSchema(),
                    'maxOutputTokens' => 2600,
                    'temperature' => 0.55,
                ],
            ]));
    }

    private function requestGroq(string $apiKey, string $model, string $prompt): Response
    {
        $schema = $this->jsonSchema();

        return $this->withRetries(fn () => Http::timeout(60)
            ->withToken($apiKey)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT."\n\nReturn a JSON object following this schema exactly: ".json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => 2600,
                'temperature' => 0.45,
            ]));
    }

    private function withRetries(callable $request): Response
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $response = $request();
            if ($response->status() !== 503 || $attempt === 3) {
                return $response;
            }
            usleep($attempt * 700_000);
        }

        throw new RuntimeException('Request AI tidak dapat diselesaikan.');
    }

    private function validateParameters(array $decoded): array
    {
        $decoded = $this->normaliseParameters($decoded);
        $validator = Validator::make($decoded, [
            'title' => ['required', 'string', 'max:120'],
            'shape_type' => ['required', 'in:vas,kendi,mangkuk,pot,piring'],
            'height_cm' => ['required', 'numeric', 'min:5', 'max:200'],
            'diameter_cm' => ['required', 'numeric', 'min:4', 'max:150'],
            'neck_ratio' => ['required', 'numeric', 'min:0.15', 'max:1.2'],
            'belly_ratio' => ['required', 'numeric', 'min:0.45', 'max:1.25'],
            'base_ratio' => ['required', 'numeric', 'min:0.2', 'max:0.95'],
            'shoulder_ratio' => ['required', 'numeric', 'min:0.3', 'max:1.25'],
            'foot_height_ratio' => ['required', 'numeric', 'min:0.02', 'max:0.3'],
            'rim_flare_ratio' => ['required', 'numeric', 'min:0.7', 'max:1.7'],
            'wall_thickness_ratio' => ['required', 'numeric', 'min:0.015', 'max:0.12'],
            'color_hex' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'finish' => ['required', 'in:matte,satin,gloss,speckled'],
            'motif' => ['required', 'in:none,vertical_ribs,horizontal_grooves,spiral_groove,carved_waves,floral_carving,leaf_carving,batik_kawung,batik_parang,batik_megamendung'],
            'motif_density' => ['required', 'integer', 'min:1', 'max:5'],
            'motif_placement' => ['required', 'in:full,upper'],
            'decoration_bands' => ['present', 'array', 'max:6'],
            'decoration_bands.*.height_ratio' => ['required', 'numeric', 'min:0.05', 'max:0.95'],
            'decoration_bands.*.width_ratio' => ['required', 'numeric', 'min:0.01', 'max:0.2'],
            'decoration_bands.*.pattern' => ['required', 'in:diamonds,triangles,chevrons,waves,dots,stripes'],
            'decoration_bands.*.color_hex' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'decoration_bands.*.accent_color_hex' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'surface_texture' => ['required', 'in:smooth,ribbed,hammered,speckled'],
            'rim_style' => ['required', 'in:plain,flared,rolled,sharp'],
            'foot_style' => ['required', 'in:flat,ring,pedestal'],
            'handle_count' => ['required', 'integer', 'min:0', 'max:2'],
            'handle_top_ratio' => ['required', 'numeric', 'min:0', 'max:1'],
            'handle_bottom_ratio' => ['required', 'numeric', 'min:0', 'max:1'],
            'handle_protrusion_ratio' => ['required', 'numeric', 'min:0.05', 'max:0.8'],
            'handle_thickness_ratio' => ['required', 'numeric', 'min:0.01', 'max:0.15'],
            'has_lid' => ['required', 'boolean'],
            'lid_style' => ['required', 'in:flat,dome,stepped'],
            'lid_height_ratio' => ['required', 'numeric', 'min:0.03', 'max:0.4'],
            'lid_knob_ratio' => ['required', 'numeric', 'min:0', 'max:0.25'],
            'spout_ratio' => ['required', 'numeric', 'min:0', 'max:0.8'],
            'detail_level' => ['required', 'integer', 'min:1', 'max:5'],
            'estimated_minutes_per_unit' => ['required', 'integer', 'min:10', 'max:1440'],
            'estimated_price_idr' => ['required', 'integer', 'min:10000', 'max:100000000'],
            'craft_notes' => ['required', 'string', 'max:500'],
            'profile_points' => ['required', 'array', 'min:8', 'max:12'],
            'profile_points.*.height_ratio' => ['required', 'numeric', 'min:0', 'max:1'],
            'profile_points.*.radius_ratio' => ['required', 'numeric', 'min:0.025', 'max:1.1'],
        ]);
        $validator->after(function ($validator) use ($decoded): void {
            if (($decoded['handle_count'] ?? 0) > 0
                && ($decoded['handle_top_ratio'] ?? 0) <= ($decoded['handle_bottom_ratio'] ?? 0)) {
                $validator->errors()->add('handle_top_ratio', 'Titik atas gagang harus lebih tinggi dari titik bawah.');
            }
        });
        $validated = $validator->validate();

        usort($validated['profile_points'], fn (array $left, array $right) => $left['height_ratio'] <=> $right['height_ratio']);
        $validated['profile_points'][0]['height_ratio'] = 0;
        $validated['profile_points'][array_key_last($validated['profile_points'])]['height_ratio'] = 1;

        return $validated;
    }

    private function normaliseParameters(array $parameters): array
    {
        $parameters += [
            'has_lid' => false,
            'lid_style' => 'dome',
            'lid_height_ratio' => 0.18,
            'lid_knob_ratio' => 0.08,
            'handle_top_ratio' => 0.82,
            'handle_bottom_ratio' => 0.42,
            'handle_protrusion_ratio' => 0.18,
            'handle_thickness_ratio' => 0.045,
            'motif_density' => 3,
            'motif_placement' => 'full',
            'decoration_bands' => [],
        ];

        if (isset($parameters['title']) && is_string($parameters['title'])) {
            $parameters['title'] = mb_substr(trim($parameters['title']), 0, 120);
        }
        if (isset($parameters['craft_notes']) && is_string($parameters['craft_notes'])) {
            $parameters['craft_notes'] = mb_substr(trim($parameters['craft_notes']), 0, 500);
        }

        $ranges = [
            'height_cm' => [5, 200], 'diameter_cm' => [4, 150],
            'neck_ratio' => [0.15, 1.2], 'belly_ratio' => [0.45, 1.25],
            'base_ratio' => [0.2, 0.95], 'shoulder_ratio' => [0.3, 1.25],
            'foot_height_ratio' => [0.02, 0.3], 'rim_flare_ratio' => [0.7, 1.7],
            'wall_thickness_ratio' => [0.015, 0.12], 'spout_ratio' => [0, 0.8],
            'handle_top_ratio' => [0, 1], 'handle_bottom_ratio' => [0, 1],
            'handle_protrusion_ratio' => [0.05, 0.8], 'handle_thickness_ratio' => [0.01, 0.15],
            'lid_height_ratio' => [0.03, 0.4], 'lid_knob_ratio' => [0, 0.25],
            'estimated_minutes_per_unit' => [10, 1440], 'estimated_price_idr' => [10000, 100000000],
            'detail_level' => [1, 5], 'handle_count' => [0, 2], 'motif_density' => [1, 5],
        ];

        foreach ($ranges as $key => [$minimum, $maximum]) {
            if (isset($parameters[$key]) && is_numeric($parameters[$key])) {
                $parameters[$key] = min($maximum, max($minimum, (float) $parameters[$key]));
                if (in_array($key, ['estimated_minutes_per_unit', 'estimated_price_idr', 'detail_level', 'handle_count', 'motif_density'], true)) {
                    $parameters[$key] = (int) round($parameters[$key]);
                }
            }
        }

        $enums = [
            'shape_type' => ['vas', 'kendi', 'mangkuk', 'pot', 'piring'],
            'finish' => ['matte', 'satin', 'gloss', 'speckled'],
            'motif' => ['none', 'vertical_ribs', 'horizontal_grooves', 'spiral_groove', 'carved_waves', 'floral_carving', 'leaf_carving', 'batik_kawung', 'batik_parang', 'batik_megamendung'],
            'surface_texture' => ['smooth', 'ribbed', 'hammered', 'speckled'],
            'rim_style' => ['plain', 'flared', 'rolled', 'sharp'],
            'foot_style' => ['flat', 'ring', 'pedestal'],
            'lid_style' => ['flat', 'dome', 'stepped'],
        ];
        $defaults = ['shape_type' => 'vas', 'finish' => 'satin', 'motif' => 'none', 'surface_texture' => 'smooth', 'rim_style' => 'plain', 'foot_style' => 'flat', 'lid_style' => 'dome'];
        foreach ($enums as $key => $allowed) {
            if (! in_array($parameters[$key] ?? null, $allowed, true)) {
                $parameters[$key] = $defaults[$key];
            }
        }

        if (isset($parameters['profile_points']) && is_array($parameters['profile_points'])) {
            $points = array_values(array_filter($parameters['profile_points'], fn ($point) => is_array($point) && isset($point['height_ratio'], $point['radius_ratio']) && is_numeric($point['height_ratio']) && is_numeric($point['radius_ratio'])));
            usort($points, fn (array $left, array $right) => (float) $left['height_ratio'] <=> (float) $right['height_ratio']);
            foreach ($points as &$point) {
                $point['height_ratio'] = min(1, max(0, (float) $point['height_ratio']));
                $point['radius_ratio'] = min(1.1, max(0.025, (float) $point['radius_ratio']));
            }
            unset($point);

            if (count($points) > 12) {
                $indices = [];
                for ($index = 0; $index < 12; $index++) {
                    $indices[] = (int) round($index * (count($points) - 1) / 11);
                }
                $points = array_map(fn (int $index) => $points[$index], $indices);
            }

            if (count($points) >= 2 && count($points) < 8) {
                $sampled = [];
                for ($index = 0; $index < 8; $index++) {
                    $target = $index / 7;
                    $lowerIndex = 0;
                    while ($lowerIndex < count($points) - 2 && $points[$lowerIndex + 1]['height_ratio'] < $target) {
                        $lowerIndex++;
                    }
                    $lower = $points[$lowerIndex];
                    $upper = $points[$lowerIndex + 1];
                    $span = max(0.0001, $upper['height_ratio'] - $lower['height_ratio']);
                    $weight = min(1, max(0, ($target - $lower['height_ratio']) / $span));
                    $sampled[] = ['height_ratio' => $target, 'radius_ratio' => $lower['radius_ratio'] + (($upper['radius_ratio'] - $lower['radius_ratio']) * $weight)];
                }
                $points = $sampled;
            }

            if (count($points) >= 8) {
                $points[0]['height_ratio'] = 0;
                $points[array_key_last($points)]['height_ratio'] = 1;
                $parameters['profile_points'] = $points;
            }
        }

        return $parameters;
    }

    private function stripMarkdownFence(string $text): string
    {
        return preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)) ?? trim($text);
    }

    private function jsonSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'shape_type' => ['type' => 'string', 'enum' => ['vas', 'kendi', 'mangkuk', 'pot', 'piring']],
                'height_cm' => ['type' => 'number'], 'diameter_cm' => ['type' => 'number'],
                'neck_ratio' => ['type' => 'number'], 'belly_ratio' => ['type' => 'number'],
                'base_ratio' => ['type' => 'number'], 'shoulder_ratio' => ['type' => 'number'],
                'foot_height_ratio' => ['type' => 'number'], 'rim_flare_ratio' => ['type' => 'number'],
                'wall_thickness_ratio' => ['type' => 'number'], 'color_hex' => ['type' => 'string'],
                'finish' => ['type' => 'string', 'enum' => ['matte', 'satin', 'gloss', 'speckled']],
                'motif' => ['type' => 'string', 'enum' => ['none', 'vertical_ribs', 'horizontal_grooves', 'spiral_groove', 'carved_waves', 'floral_carving', 'leaf_carving', 'batik_kawung', 'batik_parang', 'batik_megamendung']],
                'motif_density' => ['type' => 'integer'],
                'surface_texture' => ['type' => 'string', 'enum' => ['smooth', 'ribbed', 'hammered', 'speckled']],
                'rim_style' => ['type' => 'string', 'enum' => ['plain', 'flared', 'rolled', 'sharp']],
                'foot_style' => ['type' => 'string', 'enum' => ['flat', 'ring', 'pedestal']],
                'has_lid' => ['type' => 'boolean'],
                'lid_style' => ['type' => 'string', 'enum' => ['flat', 'dome', 'stepped']],
                'lid_height_ratio' => ['type' => 'number'], 'lid_knob_ratio' => ['type' => 'number'],
                'handle_count' => ['type' => 'integer'], 'spout_ratio' => ['type' => 'number'],
                'handle_top_ratio' => ['type' => 'number'], 'handle_bottom_ratio' => ['type' => 'number'],
                'handle_protrusion_ratio' => ['type' => 'number'], 'handle_thickness_ratio' => ['type' => 'number'],
                'detail_level' => ['type' => 'integer'],
                'estimated_minutes_per_unit' => ['type' => 'integer'],
                'motif_placement' => ['type' => 'string', 'enum' => ['full', 'upper']],
                'decoration_bands' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'height_ratio' => ['type' => 'number'],
                            'width_ratio' => ['type' => 'number'],
                            'pattern' => ['type' => 'string', 'enum' => ['diamonds', 'triangles', 'chevrons', 'waves', 'dots', 'stripes']],
                            'color_hex' => ['type' => 'string'],
                            'accent_color_hex' => ['type' => 'string'],
                        ],
                        'required' => ['height_ratio', 'width_ratio', 'pattern', 'color_hex', 'accent_color_hex'],
                    ],
                ],
                'estimated_price_idr' => ['type' => 'integer'], 'craft_notes' => ['type' => 'string'],
                'profile_points' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['height_ratio' => ['type' => 'number'], 'radius_ratio' => ['type' => 'number']], 'required' => ['height_ratio', 'radius_ratio']]],
            ],
            'required' => [
                'title', 'shape_type', 'height_cm', 'diameter_cm', 'neck_ratio', 'belly_ratio',
                'base_ratio', 'shoulder_ratio', 'foot_height_ratio', 'rim_flare_ratio',
                'wall_thickness_ratio', 'color_hex', 'finish', 'motif', 'motif_density', 'motif_placement', 'decoration_bands', 'surface_texture',
                'rim_style', 'foot_style', 'has_lid', 'lid_style', 'lid_height_ratio', 'lid_knob_ratio',
                'handle_count', 'handle_top_ratio', 'handle_bottom_ratio', 'handle_protrusion_ratio',
                'handle_thickness_ratio', 'spout_ratio', 'detail_level',
                'estimated_minutes_per_unit', 'estimated_price_idr', 'craft_notes', 'profile_points',
            ],
        ];
    }

    private function geminiSchema(): array
    {
        $schema = $this->jsonSchema();
        $schema['type'] = 'OBJECT';
        foreach ($schema['properties'] as &$property) {
            $property['type'] = strtoupper($property['type']);
            if (isset($property['items'])) {
                $property['items']['type'] = 'OBJECT';
                foreach ($property['items']['properties'] as &$nestedProperty) {
                    $nestedProperty['type'] = strtoupper($nestedProperty['type']);
                }
                unset($nestedProperty);
            }
        }
        unset($property);

        return $schema;
    }
}
