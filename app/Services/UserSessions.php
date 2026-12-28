<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends an account's logins on other devices, e.g. after a phone is lost. Needs the database session
 * driver (the default here), because other drivers cannot find the sessions of one user.
 */
class UserSessions
{
    /** Also ends "remember me" everywhere. The session that asks stays logged in. */
    public function endOthers(User $user, string $currentSessionId): void
    {
        DB::connection(config('session.connection'))
            ->table(config('session.table'))
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->delete();

        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }
}
