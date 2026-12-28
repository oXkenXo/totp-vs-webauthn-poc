<?php

namespace App\Http\Controllers\WebAuthn;

use App\Models\AuthLog;
use App\Models\User;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Session;
use Laragear\WebAuthn\Http\Requests\AssertedRequest;
use Laragear\WebAuthn\Http\Requests\AssertionRequest;

use function response;

class WebAuthnLoginController
{
    /**
     * Returns the challenge to assertion.
     */
    public function options(AssertionRequest $request): Responsable
    {
        $credentials = $request->validate(['email' => 'sometimes|email|string']);

        if (isset($credentials['email'])) {
            $credentials['email'] = User::findByEmail($credentials['email'])?->email ?? $credentials['email'];
        }

        return $request
            ->secureLogin()
            ->toVerify($credentials);
    }

    /**
     * Log the user in.
     */
    public function login(AssertedRequest $request): Response
    {
        $start = Session::get('auth_flow_started_at');
        $user = $request->login();

        $durationMs = $start ? (int) round((microtime(true) - $start) * 1000) : null;

        AuthLog::record($request, 'webauthn', $user ? 'success' : 'failed', $user, $durationMs);

        return response()->noContent($user ? 204 : 422);
    }
}
