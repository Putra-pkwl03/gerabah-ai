<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_code', 24)->unique();
            $table->string('customer_name');
            $table->string('customer_phone', 32)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('design_3d_id')->nullable()->constrained('designs_3d')->nullOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedInteger('core_team_units')->default(0);
            $table->unsignedInteger('neighbor_units')->default(0);
            $table->date('start_date')->nullable();
            $table->date('estimated_finish_date')->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('warranty_note')->default('Tanpa garansi pecah selama pengiriman');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['status', 'estimated_finish_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};