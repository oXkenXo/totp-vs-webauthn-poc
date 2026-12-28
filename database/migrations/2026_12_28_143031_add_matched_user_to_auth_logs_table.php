<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The account a refused enrollment's eyes already belong to, for the admin who sorts it out.
     * Never shown to the user who tried.
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->foreignId('matched_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('matched_user_id');
        });
    }
};
