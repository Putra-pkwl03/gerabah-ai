<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ShopSetting;
use Illuminate\Http\JsonResponse;

class PublicController extends Controller
{
    public function catalog(): JsonResponse
    {
        $products = Product::query()
            ->with('design')
            ->where('is_active', true)
            ->orderByRaw('CASE WHEN image_url IS NULL THEN 1 ELSE 0 END')
            ->orderBy('image_url')
            ->orderBy('name')
            ->get();

        $settings = ShopSetting::query()
            ->whereIn('key', ['wa_bot_number', 'shipping_warranty_policy', 'workshop_address'])
            ->pluck('value', 'key');

        return response()->json(['data' => $products, 'settings' => $settings]);
    }
}
