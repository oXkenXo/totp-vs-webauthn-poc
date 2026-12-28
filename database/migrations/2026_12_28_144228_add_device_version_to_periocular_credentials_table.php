<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Raising it ends the trust of every device; cookies made before this column count as 0.
     */
    public function up(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->unsignedInteger('device_version')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->dropColumn('device_version');
        });
    }
};
