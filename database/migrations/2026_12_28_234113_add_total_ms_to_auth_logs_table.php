<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Time from opening the login page until the result. For eye logins duration_ms only covers the scan, so
     * it cannot be compared with the other methods. Older rows stay empty: their total was never measured.
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->unsignedInteger('total_ms')->nullable()->after('duration_ms');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropColumn('total_ms');
        });
    }
};
