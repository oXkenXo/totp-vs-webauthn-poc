<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Eyes enrolled before admins approved them were never compared with the other accounts, so one face
     * could log in to several. They wait for approval without a code: the owner has to enroll again.
     */
    public function up(): void
    {
        DB::table('periocular_credentials')
            ->whereNotNull('approved_at')
            ->whereNull('approved_by')
            ->update(['approved_at' => null]);
    }

    /**
     * Not reversible: giving the approval back would reopen the accounts that share a face.
     */
    public function down(): void {}
};
