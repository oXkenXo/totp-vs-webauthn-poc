<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store periocular bit-error metrics on auth_logs so primary dataset collection
     * can compute FRR, FAR, BER distributions, and ROC/EER directly from the database.
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->unsignedSmallInteger('bit_errors')->nullable()->after('duration_ms');
            $table->unsignedSmallInteger('code_length')->nullable()->after('bit_errors');
            $table->float('ber')->nullable()->after('code_length');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropColumn(['bit_errors', 'code_length', 'ber']);
        });
    }
};
