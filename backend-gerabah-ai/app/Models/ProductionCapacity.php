<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionCapacity extends Model
{
    protected $fillable = ['group_code', 'group_name', 'worker_count', 'daily_capacity_units', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}