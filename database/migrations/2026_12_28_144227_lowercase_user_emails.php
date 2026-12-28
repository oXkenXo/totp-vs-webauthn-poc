<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Emails are stored in lowercase from now on, so "Budi@x" and "budi@x" cannot be two accounts. An
     * account whose lowercase email is already taken keeps its own, and still logs in with it.
     */
    public function up(): void
    {
        DB::table('users')->orderBy('id')->get(['id', 'email'])->each(function (object $user): void {
            $email = Str::lower($user->email);

            if ($email !== $user->email && ! DB::table('users')->where('email', $email)->exists()) {
                DB::table('users')->where('id', $user->id)->update(['email' => $email]);
            }
        });
    }

    /**
     * Reverse the migrations. The original capitals are not kept.
     */
    public function down(): void
    {
        //
    }
};
