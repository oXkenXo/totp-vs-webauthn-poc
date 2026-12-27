<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\User;
use App\Services\EcdsaVerifier;
use App\Services\LoginLockout;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Login with the periocular authenticator: passwordless on a trusted device, with the password elsewhere.
 *
 * The server hands out a challenge plus the user's helper data. Helper data can be used to test
 * guessed eyes offline, so it never goes to someone who only knows the email. The browser re-derives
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

    /** Which part of the movement challenge stopped a 'liveness_failed' attempt. */
    public const LIVENESS_CAUSES = ['timeout', 'wrong_movement', 'not_centered', 'flat'];

    public const LIVENESS_ACTIONS = ['left', 'right', 'up', 'down', 'blink'];

    public const SCENARIOS = ['genuine', 'impostor', 'spoof'];

    public function show(Request $request, PeriocularDevice $devices): View
    {
        Session::put('auth_flow_started_at', microtime(true));

        return view('periocular.login', ['askPassword' => ! $devices->browserHasAny($request)]);
    }

    public function options(Request $request, PeriocularChallenge $challenges, PeriocularDevice $devices, LoginLockout $lockout): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['nullable', 'string'],
        ]);

        $email = $validated['email'];
        $user = User::where('email', $email)->first();

        if ($devices->trustedId($request, $user) === null) {
            // The same answer whether or not the account exists or has biometrics.
            if (empty($validated['password'])) {
                return response()->json([
                    'message' => 'Perangkat ini belum dipercaya untuk akun itu. Isi password juga.',
                    'password_required' => true,
                ], 422);
            }

            if (! $lockout->begin($request, LoginLockout::PASSWORD, $email, $user)) {
                return response()->json(['message' => $lockout->message($request, LoginLockout::PASSWORD, $email, $user)], 429);
            }

            if (! Auth::validate(['email' => $email, 'password' => $validated['password']])) {
                AuthLog::record($request, 'periocular', 'failed', $user, null, 'bad_password');

                return response()->json(['message' => 'Email atau password salah.', 'password_required' => true], 422);
            }

            $lockout->clear($request, LoginLockout::PASSWORD, $email, $user);
        }

        // Tell the user before the camera starts, not after a full scan.
        if ($lockout->isLocked($request, LoginLockout::SIGNATURE, $email, $user)) {
            return response()->json(['message' => $lockout->message($request, LoginLockout::SIGNATURE, $email, $user)], 429);
        }

        $credential = $user->periocularCredential;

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

    public function login(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularDevice $devices, LoginLockout $lockout): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['nullable', 'required_without:failure', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'failure' => ['nullable', 'required_without:signature', Rule::in(self::CLIENT_FAILURES)],
            'liveness' => ['nullable', 'array:cause,asked,seen,value'],
            'liveness.cause' => ['required_with:liveness', Rule::in(self::LIVENESS_CAUSES)],
            'liveness.asked' => ['nullable', Rule::in(self::LIVENESS_ACTIONS)],
            'liveness.seen' => ['nullable', Rule::in(self::LIVENESS_ACTIONS)],
            'liveness.value' => ['nullable', 'numeric', 'between:0,10'],
            'template' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'scenario' => ['nullable', Rule::in(self::SCENARIOS)],
            'bit_errors' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'code_length' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'trust_device' => ['nullable', 'boolean'],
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
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), $this->failureDetail($validated), $bitErrors, $codeLength, $scenario);

            return response()->json(['message' => 'Login periokular gagal.'], 422);
        }

        if (! $lockout->begin($request, LoginLockout::SIGNATURE, $user->email, $user)) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), 'locked', $bitErrors, $codeLength, $scenario);

            return response()->json(['message' => $lockout->message($request, LoginLockout::SIGNATURE, $user->email, $user)], 429);
        }

        $message = $challenges->message($request, PeriocularChallenge::PURPOSE_LOGIN, $pending['challenge']);

        if (! $verifier->verify($message, $validated['signature'], $credential->public_key)) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), 'bad_signature', $bitErrors, $codeLength, $scenario);

            return response()->json(['message' => 'Mata atau PIN tidak cocok.'], 422);
        }

        $lockout->clear($request, LoginLockout::SIGNATURE, $user->email, $user);
        Auth::login($user);
        $request->session()->regenerate();
        $credential->forceFill(['last_used_at' => now()])->save();

        // Which enrolled condition matched, as reported by the browser (it cannot be verified here),
        // e.g. to measure how often people log in without the glasses they enrolled with.
        // "combined" means only all templates together opened the account.
        $labels = [...array_column($credential->helper_data['templates'] ?? [], 'label'), 'combined'];
        $template = in_array($validated['template'] ?? null, $labels, true) ? 'template:'.$validated['template'] : null;

        AuthLog::record($request, 'periocular', 'success', $user, $this->elapsedMs(), $template, $bitErrors, $codeLength, $scenario);

        $response = response()->json(['redirect' => route('dashboard')]);

        if ($request->boolean('trust_device') && $devices->trustedId($request, $user) === null) {
            $response->withCookie($devices->cookie($user));
        }

        return $response;
    }

    /**
     * The failure reason, plus the cause and the measurement for a failed movement challenge,
     * e.g. "liveness_failed:wrong_movement:left>right:0.231" (asked left, turned right).
     *
     * @param  array{failure: string, liveness?: array{cause: string, asked?: ?string, seen?: ?string, value?: int|float|string|null}|null}  $validated
     */
    private function failureDetail(array $validated): string
    {
        $liveness = $validated['liveness'] ?? null;

        if ($validated['failure'] !== 'liveness_failed' || $liveness === null) {
            return $validated['failure'];
        }

        $movement = implode('>', array_filter([$liveness['asked'] ?? null, $liveness['seen'] ?? null]));
        $value = isset($liveness['value']) ? sprintf('%.3F', $liveness['value']) : null;

        return implode(':', array_filter(['liveness_failed', $liveness['cause'], $movement, $value], fn (?string $part): bool => $part !== null && $part !== ''));
    }

    private function elapsedMs(): ?int
    {
        $start = Session::get('auth_flow_started_at');

        return $start ? (int) round((microtime(true) - $start) * 1000) : null;
    }
}
