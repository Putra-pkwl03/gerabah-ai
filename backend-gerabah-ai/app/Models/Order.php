<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    /** Pesanan besar (di atas ambang ini) wajib DP sebelum masuk produksi penuh. */
    public const DP_THRESHOLD_UNITS = 1000;

    /** Persentase DP minimum yang disyaratkan untuk pesanan besar. */
    public const DP_MIN_PERCENT = 50;

    /** Persentase DP maksimum yang boleh disyaratkan. */
    public const DP_MAX_PERCENT = 60;

    /** Status pesanan yang dianggap memakai slot kapasitas produksi. */
    public const ACTIVE_STATUSES = ['pending', 'in_progress', 'menunggu_dp'];

    protected $fillable = [
        'order_code', 'customer_name', 'customer_phone', 'product_id', 'design_3d_id',
        'quantity', 'core_team_units', 'neighbor_units', 'start_date',
        'estimated_finish_date', 'status', 'warranty_note', 'notes',
        'payment_status', 'payment_note', 'payment_proof_url',
        'requires_dp', 'dp_percent', 'total_price', 'dp_amount',
        'notified_status', 'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'estimated_finish_date' => 'date:Y-m-d',
            'requires_dp' => 'boolean',
            'total_price' => 'decimal:2',
            'dp_amount' => 'decimal:2',
            'notified_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design3d::class, 'design_3d_id');
    }

    /**
     * Pesanan besar wajib DP 50–60%; sebelum itu statusnya `menunggu_dp`.
     */
    public function needsDownPayment(): bool
    {
        return $this->quantity > self::DP_THRESHOLD_UNITS;
    }

    /**
     * Apakah pembayaran sudah terverifikasi sehingga produksi penuh boleh jalan.
     */
    public function isPaymentSettled(): bool
    {
        return $this->payment_status === 'paid';
    }

    /**
     * Benar bila pesanan sudah boleh dieksekusi penuh (termasuk aturan DP).
     */
    public function isReadyForProduction(): bool
    {
        return ! $this->needsDownPayment() || $this->isPaymentSettled();
    }
}