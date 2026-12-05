<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('designs_3d', function (Blueprint $table) {
            $table->string('ai_provider', 24)->nullable()->after('source');
            $table->string('ai_model', 100)->nullable()->after('ai_provider');
        });
    }

    public function down(): void
    {
        Schema::table('designs_3d', function (Blueprint $table) {
            $table->dropColumn(['ai_provider', 'ai_model']);
        });
    }
};