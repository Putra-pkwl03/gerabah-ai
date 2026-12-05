<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Status pembayaran: unpaid | awaiting_verification | paid | rejected
            $table->string('payment_status', 32)->default('unpaid')->after('status');
            // Ringkasan pembacaan bukti transfer oleh AI.
            $table->text('payment_note')->nullable()->after('payment_status');
            $table->string('payment_proof_url', 2048)->nullable()->after('payment_note');
            // Nominal DP minimum yang disyaratkan untuk pesanan besar.
            $table->boolean('requires_dp')->default(false)->after('payment_proof_url');
            $table->unsignedTinyInteger('dp_percent')->nullable()->after('requires_dp');
            $table->decimal('total_price', 14, 2)->nullable()->after('dp_percent');
            $table->decimal('dp_amount', 14, 2)->nullable()->after('total_price');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'payment_status', 'payment_note', 'payment_proof_url',
                'requires_dp', 'dp_percent', 'total_price', 'dp_amount',
            ]);
        });
    }
};
