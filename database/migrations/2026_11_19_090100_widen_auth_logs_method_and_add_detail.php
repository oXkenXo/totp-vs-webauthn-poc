<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The method column was an enum of the three original login methods; the periocular
     * method needs new values, and failed periocular attempts need a reason for analysis.
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->string('method', 32)->change();
            $table->string('detail', 64)->nullable()->after('status');
        });

        // PostgreSQL keeps the enum's check constraint when the column type changes, and would refuse new methods.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('alter table auth_logs drop constraint if exists auth_logs_method_check');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropColumn('detail');
            $table->enum('method', ['password', 'totp', 'webauthn'])->change();
        });
    }
};
