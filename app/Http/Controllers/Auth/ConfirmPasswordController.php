<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\User;
use App\Services\LoginLockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Asks for the password again before a login method is added, replaced or removed (the
 * password.confirm middleware), so an account left open cannot be taken over with someone else's
 * eyes or passkey.
 */
class ConfirmPasswordController extends Controller
{
    /** How long one confirmation lasts. */
    public const TIMEOUT_SECONDS = 900;

    public function show(): View
    {
        return view('auth.confirm-password');
    }

    public function store(Request $request, LoginLockout $lockout): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! $lockout->begin($request, LoginLockout::PASSWORD, $user->email, $user)) {
            return back()->withErrors(['password' => $lockout->message($request, LoginLockout::PASSWORD, $user->email, $user)]);
        }

        if (! User::passwordMatches($user, $request->string('password')->toString())) {
            AuthLog::record($request, 'password-confirm', 'failed', $user);

            return back()->withErrors(['password' => 'Password salah.']);
        }

        $lockout->clear($request, LoginLockout::PASSWORD, $user->email, $user);
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('account.security'));
    }
}
