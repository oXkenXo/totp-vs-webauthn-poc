<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Another account whose eyes look alike, but not enough to refuse the enrollment: an admin decides.
     */
    public function up(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->foreignId('similar_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->dropConstrainedForeignId('similar_user_id');
        });
    }
};
