<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\EcdsaVerifier;
use App\Services\LoginLockout;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularDevice;
use App\Services\PeriocularEmailCode;
use App\Services\PeriocularFailure;
use App\Services\PeriocularTestSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Login with the periocular authenticator, without a password. A device that is not trusted yet also needs a
 * code sent by email, or the password on a site that cannot send email.
 *
 * The server hands out a challenge plus the user's helper data. Helper data can be used to test
 * guessed eyes offline, so it never goes to someone who only knows the email. The browser re-derives
 * the private key from a fresh eye scan and the PIN, signs the challenge, and discards
 * the key. Here we only check that signature against the stored public key.
 */
class PeriocularLoginController extends Controller
{
    public const SCENARIOS = ['genuine', 'impostor', 'spoof'];

    public function show(Request $request, PeriocularDevice $devices, PeriocularTestSession $testSession): View
    {
        Session::put('auth_flow_started_at', microtime(true));

        return view('periocular.login', [
            'email' => $devices->rememberedEmail($request),
            'usesEmailCode' => PeriocularEmailCode::canSendEmail(),
            'askScenario' => $testSession->isActive($request),
        ]);
    }

    public function options(Request $request, PeriocularChallenge $challenges, PeriocularDevice $devices, LoginLockout $lockout, PeriocularEmailCode $emailCode): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['nullable', 'string'],
            'code' => ['nullable', 'digits:6'],
            'resend' => ['nullable', 'boolean'],
        ], ['code' => 'Isi 6 angka dari email.']);

        $email = $validated['email'];
        $user = User::findByEmail($email);

        if ($devices->trustedId($request, $user) === null) {
            $refused = PeriocularEmailCode::canSendEmail()
                ? $this->checkEmailCode($request, $user, $validated, $emailCode)
                : $this->checkPassword($request, $user, $validated, $lockout);

            if ($refused !== null) {
                return $refused;
            }
        }

        // Tell the user before the camera starts, not after a full scan.
        if ($lockout->isLocked($request, LoginLockout::SIGNATURE, $email, $user)) {
            return response()->json(['message' => $lockout->message($request, LoginLockout::SIGNATURE, $email, $user)], 429);
        }

        $credential = $user->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Akun ini belum mendaftarkan biometrik periokular.'], 422);
        }

        if (! $credential->isApproved()) {
            return response()->json(['message' => $credential->hasActiveApprovalCode()
                ? 'Pendaftaran matamu masih menunggu persetujuan admin. Masuk dengan password dulu.'
                : 'Pendaftaran matamu belum disetujui admin. Masuk dengan password, lalu daftar ulang mata di depan admin.'], 422);
        }

        // Eyes of another version were never compared with the other accounts.
        if (! $credential->hasCurrentModel()) {
            return response()->json(['message' => 'Metode pengenalan mata sudah diperbarui sejak kamu mendaftar. Daftarkan ulang matamu.'], 422);
        }

        if (! $lockout->begin($request, LoginLockout::SCAN, $email, $user)) {
            AuthLog::record($request, 'periocular', 'failed', $user, null, 'too_many_scans');

            return response()->json(['message' => $lockout->message($request, LoginLockout::SCAN, $email, $user)], 429);
        }

        Session::put('periocular_scan_started_at', microtime(true));

        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_LOGIN, $user->id),
            'helper_data' => $credential->helper_data,
            'model_version' => $credential->model_version,
        ]);
    }

    public function login(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularDevice $devices, LoginLockout $lockout, PeriocularTestSession $testSession, PeriocularEmailCode $emailCode): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['nullable', 'required_without:failure', 'string', 'regex:/^[0-9a-f]{128}$/'],
            ...PeriocularFailure::rules('required_without:signature'),
            'template' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'scenario' => ['nullable', Rule::in(self::SCENARIOS)],
            'bit_errors' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'code_length' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'trust_device' => ['nullable', 'boolean'],
            ...PeriocularFailure::retryRules(),
        ]);

        $pending = $challenges->consume($request, PeriocularChallenge::PURPOSE_LOGIN);
        $user = $pending ? User::find($pending['user_id']) : null;
        $credential = $user?->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Challenge kedaluwarsa. Ulangi login.'], 422);
        }

        // The eyes may have been enrolled again since the challenge was issued.
        if (! $credential->isApproved()) {
            return response()->json(['message' => 'Pendaftaran matamu masih menunggu persetujuan admin. Masuk dengan password dulu.'], 422);
        }

        // Outside a test session nobody knows who is in front of the camera, so the attempt gets no label.
        $scenario = $testSession->isActive($request) ? $validated['scenario'] ?? null : null;
        [$bitErrors, $codeLength] = $this->bitErrors($validated, $credential);

        if (! empty($validated['failure'])) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), PeriocularFailure::detail($validated), $bitErrors, $codeLength, $scenario, $this->totalMs());

            return response()->json(['message' => 'Login periokular gagal.'], 422);
        }

        if (! $lockout->begin($request, LoginLockout::SIGNATURE, $user->email, $user)) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), 'locked', $bitErrors, $codeLength, $scenario, $this->totalMs());

            return response()->json(['message' => $lockout->message($request, LoginLockout::SIGNATURE, $user->email, $user)], 429);
        }

        $message = $challenges->message($request, PeriocularChallenge::PURPOSE_LOGIN, $pending['challenge']);

        if (! $verifier->verify($message, $validated['signature'], $credential->public_key)) {
            AuthLog::record($request, 'periocular', 'failed', $user, $this->elapsedMs(), 'bad_signature', $bitErrors, $codeLength, $scenario, $this->totalMs());

            return response()->json(['message' => 'Mata atau PIN tidak cocok.'], 422);
        }

        $lockout->clear($request, LoginLockout::SIGNATURE, $user->email, $user);
        $lockout->clear($request, LoginLockout::SCAN, $user->email, $user);
        $credential->forceFill(['last_used_at' => now()])->save();

        // Which enrolled condition matched, as reported by the browser (it cannot be verified here),
        // e.g. to measure how often people log in without the glasses they enrolled with.
        // "combined" means only all templates together opened the account.
        $labels = [...array_column($credential->helper_data['templates'] ?? [], 'label'), 'combined'];
        $template = in_array($validated['template'] ?? null, $labels, true) ? 'template:'.$validated['template'] : null;

        AuthLog::record($request, 'periocular', 'success', $user, $this->elapsedMs(), PeriocularFailure::withRetries($template, $validated), $bitErrors, $codeLength, $scenario, $this->totalMs(isFinished: true));

        $isTrusted = $devices->trustedId($request, $user) !== null;

        // A picture of the eyes can be faked, so a new device needs a second proof: the emailed code, or else the
        // authenticator app when there is one.
        if ($user->totp_enabled && ! $isTrusted && ! $emailCode->isConfirmed($request, $user, PeriocularEmailCode::LOGIN)) {
            Session::put('totp_pending_user_id', $user->id);
            Session::put('totp_pending_trust_device', $request->boolean('trust_device'));

            return response()->json(['redirect' => route('login.totp'), 'logged_in' => false]);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $devices->markProven($request);
        $response = response()->json(['redirect' => route('dashboard'), 'logged_in' => true]);

        if ($request->boolean('trust_device') && ! $isTrusted) {
            $response->withCookie($devices->cookie($user));
        }

        return $response;
    }

    /**
     * Sends a code to the account's email, or checks the one typed here. The answers are the same whether
     * or not the account exists or has biometrics.
     *
     * @param  array{email: string, code?: ?string, resend?: ?bool}  $validated
     */
    private function checkEmailCode(Request $request, ?User $user, array $validated, PeriocularEmailCode $emailCode): ?JsonResponse
    {
        $isResend = $request->boolean('resend');

        if (! $isResend && $user !== null && $emailCode->isConfirmed($request, $user, PeriocularEmailCode::LOGIN)) {
            return null;
        }

        if (! $isResend && ! empty($validated['code'])) {
            if ($user !== null && $emailCode->confirm($request, $user, PeriocularEmailCode::LOGIN, $validated['code'])) {
                return null;
            }

            AuthLog::record($request, 'periocular', 'failed', $user, null, 'bad_email_code');

            return response()->json(['message' => 'Kode salah atau sudah tidak berlaku.', 'proof_required' => true], 422);
        }

        if ($user !== null
            && ($isResend || ! $emailCode->isPending($request, $user, PeriocularEmailCode::LOGIN))
            && ! $emailCode->send($request, $user, PeriocularEmailCode::LOGIN)) {
            return response()->json(['message' => 'Kode gagal dikirim. Coba lagi nanti, atau masuk dengan cara lain.'], 503);
        }

        return response()->json([
            'message' => 'Perangkat ini belum dikenal. Ketik kode yang kami kirim ke email akun ini, lalu tekan Masuk lagi.',
            'proof_required' => true,
        ], 422);
    }

    /**
     * @param  array{email: string, password?: ?string}  $validated
     */
    private function checkPassword(Request $request, ?User $user, array $validated, LoginLockout $lockout): ?JsonResponse
    {
        $email = $validated['email'];

        // The same answer whether or not the account exists or has biometrics.
        if (empty($validated['password'])) {
            return response()->json([
                'message' => 'Perangkat ini belum dikenal. Isi password akun, lalu tekan Masuk lagi.',
                'proof_required' => true,
            ], 422);
        }

        if (! $lockout->begin($request, LoginLockout::PASSWORD, $email, $user)) {
            return response()->json(['message' => $lockout->message($request, LoginLockout::PASSWORD, $email, $user)], 429);
        }

        if (! User::passwordMatches($user, $validated['password'])) {
            AuthLog::record($request, 'periocular', 'failed', $user, null, 'bad_password');

            return response()->json(['message' => 'Email atau password salah.', 'proof_required' => true], 422);
        }

        $lockout->clear($request, LoginLockout::PASSWORD, $email, $user);

        return null;
    }

    /**
     * The wrong bits counted by the browser. The server cannot count them itself, because the eyes are never
     * sent at login, but it does know how long this account's codes are.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: ?int, 1: ?int}
     */
    private function bitErrors(array $validated, PeriocularCredential $credential): array
    {
        $codeLength = (int) ($validated['code_length'] ?? 0);

        if (! isset($validated['bit_errors']) || ! in_array($codeLength, array_column($credential->helper_data['templates'], 'codeLength'), true)) {
            return [null, null];
        }

        return [(int) $validated['bit_errors'], $codeLength];
    }

    /** From the start of the scan, so without typing and without waiting for the email. */
    private function elapsedMs(): ?int
    {
        $start = Session::get('periocular_scan_started_at');

        return $start ? (int) round((microtime(true) - $start) * 1000) : null;
    }

    /**
     * From opening the page, like the other login methods. This page stays open after a failure, so the next
     * attempt is counted from there.
     */
    private function totalMs(bool $isFinished = false): ?int
    {
        $start = Session::get('auth_flow_started_at');

        if (! $isFinished) {
            Session::put('auth_flow_started_at', microtime(true));
        }

        return $start ? (int) round((microtime(true) - $start) * 1000) : null;
    }
}
