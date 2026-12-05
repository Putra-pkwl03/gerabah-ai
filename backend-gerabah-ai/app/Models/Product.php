<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'design_3d_id', 'slug', 'name', 'category', 'price', 'height_cm',
        'diameter_cm', 'est_minutes_per_unit', 'description', 'image_url', 'is_active',
    ];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design3d::class, 'design_3d_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
