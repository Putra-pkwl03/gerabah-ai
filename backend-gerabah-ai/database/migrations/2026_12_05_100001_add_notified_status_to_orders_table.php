<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Status terakhir yang sudah dikabarkan ke pembeli lewat WhatsApp,
            // supaya satu perubahan status tidak mengirim pesan dobel.
            $table->string('notified_status', 32)->nullable()->after('payment_note');
            $table->timestamp('notified_at')->nullable()->after('notified_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['notified_status', 'notified_at']);
        });
    }
};
