<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Design3d;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductionCapacity;
use App\Models\ShopSetting;
use App\Services\OrderNotifier;
use App\Services\WorkshopAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function overview(): JsonResponse
    {
        $activeOrders = Order::query()->whereIn('status', Order::ACTIVE_STATUSES);
        $orders = (clone $activeOrders)->with(['product', 'design'])->latest()->limit(8)->get();

        return response()->json([
            'metrics' => [
                'active_orders' => (clone $activeOrders)->count(),
                'units_in_progress' => (clone $activeOrders)->sum('quantity'),
                'saved_designs' => Design3d::count(),
                'active_products' => Product::where('is_active', true)->count(),
                'awaiting_payment' => Order::query()->where('payment_status', 'awaiting_verification')->count(),
                'waiting_dp' => Order::query()->where('status', 'menunggu_dp')->count(),
            ],
            'capacities' => $this->capacityData(),
            'orders' => $orders,
        ]);
    }

    public function capacities(): JsonResponse
    {
        return response()->json(['data' => $this->capacityData()]);
    }

    public function updateCapacity(Request $request, ProductionCapacity $capacity): JsonResponse
    {
        $capacity->update($request->validate([
            'group_name' => ['sometimes', 'required', 'string', 'max:120'],
            'worker_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:500'],
            'daily_capacity_units' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]));

        return response()->json(['data' => $capacity->fresh()]);
    }

    public function designs(): JsonResponse
    {
        $designs = Design3d::query()->latest()->paginate(24);

        return response()->json($designs);
    }

    public function publishDesign(Request $request, string $design_code): JsonResponse
    {
        $design = Design3d::where('design_code', strtoupper($design_code))->firstOrFail();
        $input = $request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $name = $input['name'] ?: $design->title;
        $params = $design->params_json;
        $product = Product::updateOrCreate(
            ['design_3d_id' => $design->id],
            [
                'slug' => Str::slug($name.'-'.$design->design_code),
                'name' => $name,
                'category' => $input['category'] ?? 'Gerabah custom',
                'price' => $input['price'],
                'height_cm' => $params['height_cm'] ?? null,
                'diameter_cm' => $params['diameter_cm'] ?? null,
                'est_minutes_per_unit' => $design->est_minutes_per_unit,
                'description' => $input['description'] ?? $design->prompt_text,
                'is_active' => true,
            ],
        );
        $design->update(['is_published_to_catalog' => true]);

        return response()->json(['data' => $product->load('design')], 201);
    }

    public function products(): JsonResponse
    {
        return response()->json(['data' => Product::with('design')->orderBy('name')->get()]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $input = $request->validate($this->productRules());
        $input['slug'] = $input['slug'] ?? Str::slug($input['name'].'-'.Str::random(4));
        $product = Product::create($input);

        return response()->json(['data' => $product->load('design')], 201);
    }

    public function updateProduct(Request $request, Product $product): JsonResponse
    {
        $product->update($request->validate($this->productRules($product)));

        return response()->json(['data' => $product->fresh()->load('design')]);
    }

    public function deleteProduct(Product $product): JsonResponse
    {
        $product->delete();

        return response()->json(['message' => 'Produk dihapus.']);
    }

    public function orders(): JsonResponse
    {
        return response()->json(Order::with(['product', 'design'])->latest()->paginate(30));
    }

    /**
     * Pesanan yang menunggu aksi Pak Darno: bukti bayar dan DP.
     */
    public function paymentQueue(): JsonResponse
    {
        $awaiting = Order::query()
            ->with(['product', 'design'])
            ->where('payment_status', 'awaiting_verification')
            ->oldest()
            ->get();

        $waitingDp = Order::query()
            ->with(['product', 'design'])
            ->where('status', 'menunggu_dp')
            ->where('payment_status', '!=', 'paid')
            ->oldest()
            ->get();

        return response()->json(['data' => ['awaiting_verification' => $awaiting, 'waiting_dp' => $waitingDp]]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $input = $request->validate([
            'customer_name' => ['required', 'string', 'max:160'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'design_code' => ['nullable', 'exists:designs_3d,design_code'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'core_team_units' => ['nullable', 'integer', 'min:0'],
            'neighbor_units' => ['nullable', 'integer', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'estimated_finish_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', Rule::in(WorkshopAssistant::ORDER_STATUSES)],
            'payment_status' => ['nullable', Rule::in(['unpaid', 'awaiting_verification', 'paid', 'rejected'])],
            'dp_percent' => ['nullable', 'integer', 'min:'.Order::DP_MIN_PERCENT, 'max:'.Order::DP_MAX_PERCENT],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (empty($input['product_id']) && empty($input['design_code'])) {
            throw ValidationException::withMessages(['product_id' => 'Pilih produk atau desain untuk pesanan.']);
        }

        $coreUnits = $input['core_team_units'] ?? $input['quantity'];
        $neighborUnits = $input['neighbor_units'] ?? 0;
        if ($coreUnits + $neighborUnits !== $input['quantity']) {
            throw ValidationException::withMessages(['neighbor_units' => 'Jumlah alokasi tim harus sama dengan jumlah pesanan.']);
        }

        $design = isset($input['design_code']) ? Design3d::where('design_code', $input['design_code'])->first() : null;
        $product = isset($input['product_id']) ? Product::find($input['product_id']) : null;
        $unitPrice = (float) ($product->price ?? $design->estimated_price ?? 0);
        $total = $input['quantity'] * $unitPrice;
        $requiresDp = $input['quantity'] > Order::DP_THRESHOLD_UNITS;
        $dpPercent = $input['dp_percent'] ?? Order::DP_MIN_PERCENT;
        $paymentStatus = $input['payment_status'] ?? 'unpaid';

        $order = Order::create([
            'order_code' => $this->nextOrderCode(),
            'customer_name' => $input['customer_name'],
            'customer_phone' => $input['customer_phone'] ?? null,
            'product_id' => $input['product_id'] ?? null,
            'design_3d_id' => $design?->id,
            'quantity' => $input['quantity'],
            'core_team_units' => $coreUnits,
            'neighbor_units' => $neighborUnits,
            'start_date' => $input['start_date'] ?? today(),
            'estimated_finish_date' => $input['estimated_finish_date'] ?? today()->addDays(7),
            'status' => $input['status'] ?? ($requiresDp && $paymentStatus !== 'paid' ? 'menunggu_dp' : 'pending'),
            'payment_status' => $paymentStatus,
            'requires_dp' => $requiresDp,
            'dp_percent' => $requiresDp ? $dpPercent : null,
            'total_price' => $total,
            'dp_amount' => $requiresDp ? $total * $dpPercent / 100 : null,
            'warranty_note' => ShopSetting::where('key', 'shipping_warranty_policy')->value('value') ?? 'Tanpa garansi pecah selama pengiriman',
            'notes' => $input['notes'] ?? null,
        ]);

        return response()->json(['data' => $order->load(['product', 'design'])], 201);
    }

    public function updateOrder(Request $request, Order $order): JsonResponse
    {
        $input = $request->validate([
            'status' => ['sometimes', 'required', Rule::in(WorkshopAssistant::ORDER_STATUSES)],
            'payment_status' => ['sometimes', 'required', Rule::in(['unpaid', 'awaiting_verification', 'paid', 'rejected'])],
            'dp_percent' => ['sometimes', 'nullable', 'integer', 'min:'.Order::DP_MIN_PERCENT, 'max:'.Order::DP_MAX_PERCENT],
            'core_team_units' => ['sometimes', 'required', 'integer', 'min:0'],
            'neighbor_units' => ['sometimes', 'required', 'integer', 'min:0'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'estimated_finish_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $core = $input['core_team_units'] ?? $order->core_team_units;
        $neighbor = $input['neighbor_units'] ?? $order->neighbor_units;
        if ($core + $neighbor !== $order->quantity) {
            throw ValidationException::withMessages(['neighbor_units' => 'Jumlah alokasi tim harus sama dengan jumlah pesanan.']);
        }

        // Menandai pembayaran sah otomatis melepas pesanan dari status menunggu DP.
        if (($input['payment_status'] ?? null) === 'paid' && $order->status === 'menunggu_dp' && ! isset($input['status'])) {
            $input['status'] = 'pending';
        }

        if (array_key_exists('dp_percent', $input) && $order->total_price !== null) {
            $percent = $input['dp_percent'] ?? Order::DP_MIN_PERCENT;
            $input['dp_amount'] = (float) $order->total_price * $percent / 100;
        }

        $previousStatus = $order->status;
        $order->update($input);

        // Status yang berubah dari dashboard juga mengabari pembeli.
        if (isset($input['status']) && $input['status'] !== $previousStatus) {
            app(OrderNotifier::class)->notifyStatus($order->fresh(), $input['status']);
        }

        return response()->json(['data' => $order->fresh()->load(['product', 'design'])]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => ShopSetting::pluck('value', 'key')]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $input = $request->validate([
            'settings' => ['required', 'array'],
            'settings.wa_bot_number' => ['sometimes', 'string', 'max:32'],
            'settings.admin_wa_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'settings.shipping_warranty_policy' => ['sometimes', 'string', 'max:2000'],
            'settings.dp_policy' => ['sometimes', 'string', 'max:2000'],
            'settings.workshop_address' => ['sometimes', 'string', 'max:500'],
        ]);

        foreach ($input['settings'] as $key => $value) {
            ShopSetting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        return $this->settings();
    }

    private function capacityData(): array
    {
        return ProductionCapacity::query()->where('is_active', true)->orderBy('id')->get()->map(function (ProductionCapacity $capacity) {
            $column = $capacity->group_code === 'neighbor_network' ? 'neighbor_units' : 'core_team_units';
            $used = Order::query()
                ->whereIn('status', Order::ACTIVE_STATUSES)
                ->whereDate('start_date', '<=', today())
                ->whereDate('estimated_finish_date', '>=', today())
                ->sum($column);
            $capacity->used_units = (int) $used;
            $capacity->used_percent = $capacity->daily_capacity_units > 0
                ? min(100, (int) round($used / $capacity->daily_capacity_units * 100))
                : 0;

            return $capacity;
        })->all();
    }

    private function productRules(?Product $product = null): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['sometimes', 'required', 'string', 'max:180', Rule::unique('products', 'slug')->ignore($product?->id)],
            'category' => ['required', 'string', 'max:120'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'height_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'diameter_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'est_minutes_per_unit' => ['required', 'integer', 'min:1', 'max:10000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'image_url' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function nextOrderCode(): string
    {
        do {
            $code = 'ORD-'.Str::upper(Str::random(6));
        } while (Order::where('order_code', $code)->exists());

        return $code;
    }
}
