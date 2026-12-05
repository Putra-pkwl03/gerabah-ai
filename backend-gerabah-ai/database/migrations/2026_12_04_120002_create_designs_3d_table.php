<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designs_3d', function (Blueprint $table) {
            $table->id();
            $table->string('design_code', 24)->unique();
            $table->string('source', 32)->default('web_customer');
            $table->string('title');
            $table->text('prompt_text')->nullable();
            $table->json('params_json');
            $table->decimal('estimated_price', 12, 2)->default(0);
            $table->unsignedInteger('est_minutes_per_unit')->default(60);
            $table->boolean('is_published_to_catalog')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designs_3d');
    }
};