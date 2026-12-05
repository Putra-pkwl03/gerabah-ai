<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Design3d extends Model
{
    protected $table = 'designs_3d';

    protected $fillable = [
        'design_code', 'source', 'ai_provider', 'ai_model', 'title', 'prompt_text', 'params_json',
        'estimated_price', 'est_minutes_per_unit', 'is_published_to_catalog',
    ];

    protected function casts(): array
    {
        return [
            'params_json' => 'array',
            'estimated_price' => 'decimal:2',
            'is_published_to_catalog' => 'boolean',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'design_3d_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'design_3d_id');
    }
}