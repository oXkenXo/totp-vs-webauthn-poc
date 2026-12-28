<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An enrollment only works after an admin who watched the scan entered its code. Enrollments made
     * before this existed keep working; an admin can still remove them.
     */
    public function up(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->string('approval_code', 6)->nullable();
            $table->timestamp('approval_code_expires_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('periocular_credentials')->update(['approved_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approval_code', 'approval_code_expires_at', 'approved_at']);
        });
    }
};
