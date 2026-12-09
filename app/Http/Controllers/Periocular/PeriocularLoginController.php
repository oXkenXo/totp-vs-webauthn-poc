<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\User;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularChallenge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Passwordless login with the periocular authenticator.
 *
 * The server hands out a challenge plus the user's helper data. The browser re-derives
 * the private key from a fresh eye scan and the PIN, signs the challenge, and discards
 * the key. Here we only check that signature against the stored public key.
 */
class PeriocularLoginController extends Controller
{
    /**
     * Reasons the browser may report when it could not produce a signature at all.
     * They are logged so failed attempts (false rejects, blocked attacks) show up in the research data.
     */
    public const CLIENT_FAILURES = ['not_recognized', 'liveness_failed', 'no_face', 'camera_error', 'poor_capture'];

    public const SCENARIOS = ['genuine', 'impostor', 'spoof'];

    public function show(): View
    {
        Session::put('auth_flow_started_at', microtime(true));

        return view('periocular.login');
    }

    public function options(Request $request, PeriocularChallenge $challenges): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $validated['email'])->first();
        $credential = $user?->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Akun ini belum mendaftarkan biometrik periokular.'], 422);
        }

        Session::put('auth_flow_started_at', microtime(true));

        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_LOGIN, $user->id),
            'helper_data' => $credential->helper_data,
            'model_version' => $credential->model_version,
        ]);
    }

    public function login(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['nullable', 'required_without:failure', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'failure' => ['nullable', 'required_without:signature', Rule::in(self::CLIENT_FAILURES)],
            'template' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'scenario' => ['nullable', Rule::in(self::SCENARIOS)],
            'bit_errors' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'code_length' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        $pending = $challenges->consume($request, PeriocularChallenge::PURPOSE_LOGIN);
        $user = $pending ? User::find($pending['user_id']) : null;
        $credential = $user?->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Challenge kedaluwarsa. Ulangi login.'], 422);
        }

        $scenario = $validated['scenario'] ?? null;
        $bitErrors = isset($validated['bit_errors']) ? (int) $validated['bit_errors'] : null;
        $codeLength = isset($validated['code_length']) ? (int) $validated['code_length'] : null;

        if (! empty($validated['failure'])) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), $validated['failure'], $bitErrors, $codeLength, $scenario);

            return response()->json(['message' => 'Login periokular gagal.'], 422);
        }

        $message = $challenges->message($request, PeriocularChallenge::PURPOSE_LOGIN, $pending['challenge']);

        if (! $verifier->verify($message, $validated['signature'], $credential->public_key)) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), 'bad_signature', $bitErrors, $codeLength, $scenario);

            return response()->json(['message' => 'Mata atau PIN tidak cocok.'], 422);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $credential->forceFill(['last_used_at' => now()])->save();

        // Which enrolled condition matched, as reported by the browser (it cannot be verified here),
        // e.g. to measure how often people log in without the glasses they enrolled with.
        $labels = array_column($credential->helper_data['templates'] ?? [], 'label');
        $template = in_array($validated['template'] ?? null, $labels, true) ? 'template:'.$validated['template'] : null;

        AuthLog::record($request, 'periocular', 'success', $user, $this->elapsedMs(), $template, $bitErrors, $codeLength, $scenario);

        return response()->json(['redirect' => route('dashboard')]);
    }

    private function elapsedMs(): ?int
    {
        $start = Session::get('auth_flow_started_at');

        return $start ? (int) round((microtime(true) - $start) * 1000) : null;
    }
}
