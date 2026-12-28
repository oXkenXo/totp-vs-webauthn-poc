<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Services\PeriocularDevice;
use App\Services\UserSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OtherDevicesController extends Controller
{
    /** Logs out every other device and makes it untrusted for periocular login. */
    public function destroy(Request $request, UserSessions $sessions, PeriocularDevice $devices): RedirectResponse
    {
        $user = $request->user();
        $trusted = $devices->trustedId($request, $user) !== null;

        $sessions->endOthers($user, $request->session()->getId());
        $user->periocularCredential?->increment('device_version');
        AuthLog::record($request, 'logout-others', 'success', $user);

        $response = redirect()->route('account.security')->with('status', 'Semua perangkat lain sudah keluar.');

        // This device proved itself just now, so it keeps the trust it had.
        return $trusted ? $response->withCookie($devices->cookie($user)) : $response;
    }
}
