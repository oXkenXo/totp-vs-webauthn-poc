<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\User;
use App\Services\LoginLockout;
use App\Services\PeriocularDevice;
use App\Services\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        Session::put('auth_flow_started_at', microtime(true));

        return view('auth.login');
    }

    public function store(Request $request, LoginLockout $lockout): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $user = User::findByEmail($credentials['email']);

        // Shared with the periocular login, which also accepts the password.
        if (! $lockout->begin($request, LoginLockout::PASSWORD, $credentials['email'], $user)) {
            return back()
                ->withErrors(['email' => $lockout->message($request, LoginLockout::PASSWORD, $credentials['email'], $user)])
                ->onlyInput('email');
        }

        if (! User::passwordMatches($user, $credentials['password'])) {
            AuthLog::record($request, 'password', 'failed', $user);

            return back()->withErrors(['email' => 'Email atau password salah.'])->onlyInput('email');
        }

        $lockout->clear($request, LoginLockout::PASSWORD, $credentials['email'], $user);

        if ($user->totp_enabled) {
            Session::put('totp_pending_user_id', $user->id);
            Session::forget('totp_pending_trust_device');

            return redirect()->route('login.totp');
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->passwordConfirmed();

        AuthLog::record($request, 'password', 'success', $user, $this->elapsedMs());

        return redirect()->intended(route('dashboard'));
    }

    public function showTotp(): View|RedirectResponse
    {
        if (! Session::has('totp_pending_user_id')) {
            return redirect()->route('login');
        }

        return view('auth.login-totp');
    }

    public function verifyTotp(Request $request, TotpService $totp, LoginLockout $lockout, PeriocularDevice $devices): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string']]);

        $userId = Session::get('totp_pending_user_id');
        $user = $userId ? User::find($userId) : null;

        if (! $user) {
            return redirect()->route('login');
        }

        // After the eyes, not after the password: must not count as a password login in the comparison.
        $method = Session::has('totp_pending_trust_device') ? 'periocular-totp' : 'totp';

        if (! $lockout->begin($request, LoginLockout::TOTP, $user->email, $user)) {
            AuthLog::record($request, $method, 'failed', $user, null, 'locked');

            return back()->withErrors(['code' => $lockout->message($request, LoginLockout::TOTP, $user->email, $user)]);
        }

        $timestep = $totp->verifyNewer($user->totp_secret, $request->string('code')->toString(), $user->totp_last_timestep);

        if ($timestep === null) {
            AuthLog::record($request, $method, 'failed', $user);

            return back()->withErrors(['code' => 'Kode TOTP salah, kedaluwarsa, atau sudah pernah dipakai.']);
        }

        $lockout->clear($request, LoginLockout::TOTP, $user->email, $user);
        $user->forceFill(['totp_last_timestep' => $timestep])->save();

        Session::forget('totp_pending_user_id');
        $trustDevice = Session::pull('totp_pending_trust_device', false);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->passwordConfirmed();

        AuthLog::record($request, $method, 'success', $user, $this->elapsedMs());

        $response = redirect()->intended(route('dashboard'));

        // Asked for at the periocular login that led here.
        return $trustDevice && $user->periocularCredential?->isApproved()
            ? $response->withCookie($devices->cookie($user))
            : $response;
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function elapsedMs(): ?int
    {
        $start = Session::get('auth_flow_started_at');

        return $start ? (int) round((microtime(true) - $start) * 1000) : null;
    }
}
