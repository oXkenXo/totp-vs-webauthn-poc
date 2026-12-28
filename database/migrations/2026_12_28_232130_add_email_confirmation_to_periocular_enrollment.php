<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Enrollments confirmed with a code sent by email no longer wait for an admin, except for accounts
     * that were refused or withdrawn before.
     */
    public function up(): void
    {
        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->timestamp('email_confirmed_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('periocular_needs_admin')->default(false);
        });

        DB::table('users')
            ->whereIn('id', DB::table('auth_logs')->where('detail', 'duplicate_face')->whereNotNull('user_id')->select('user_id'))
            ->update(['periocular_needs_admin' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('periocular_needs_admin');
        });

        Schema::table('periocular_credentials', function (Blueprint $table) {
            $table->dropColumn('email_confirmed_at');
        });
    }
};
