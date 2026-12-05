<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    protected $fillable = [
        'order_code', 'customer_name', 'customer_phone', 'product_id', 'design_3d_id',
        'quantity', 'core_team_units', 'neighbor_units', 'start_date',
        'estimated_finish_date', 'status', 'warranty_note', 'notes',
    ];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'estimated_finish_date' => 'date:Y-m-d'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design3d::class, 'design_3d_id');
    }
}