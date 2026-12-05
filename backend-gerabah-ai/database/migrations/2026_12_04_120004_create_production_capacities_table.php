<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_capacities', function (Blueprint $table) {
            $table->id();
            $table->string('group_code', 48)->unique();
            $table->string('group_name');
            $table->unsignedSmallInteger('worker_count')->default(1);
            $table->unsignedInteger('daily_capacity_units')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_capacities');
    }
};