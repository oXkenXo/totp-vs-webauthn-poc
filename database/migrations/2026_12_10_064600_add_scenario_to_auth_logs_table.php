<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Label periocular login attempts by test scenario (genuine, impostor, spoof)
     * so FRR, FAR, and anti-spoofing metrics can be computed directly from auth_logs.
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->string('scenario', 16)->nullable()->after('detail');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropColumn('scenario');
        });
    }
};
