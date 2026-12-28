<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\PeriocularCredential;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularApproval;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularDevice;
use App\Services\PeriocularEmailCode;
use App\Services\PeriocularFailure;
use App\Services\PeriocularMatcher;
use App\Services\PeriocularTemplates;
use App\Services\UserSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Enrolls a periocular credential for a user who is already logged in.
 *
 * The camera, feature extraction, fuzzy extractor and key derivation all run in the
 * browser; this controller receives the resulting public key and helper data, plus a
 * signature proving the browser really holds the matching private key, and the eyes'
 * projections, used once to refuse a face that already has another account. The helper data
 * holds one template per enrolled condition (e.g. with and without glasses), all locking
 * the same secret, so any of them leads to the same key.
 */
class PeriocularRegisterController extends Controller
{
    /** Held while comparing with and storing enrollments. */
    public const LOCK = 'periocular-enrollment';

    public function show(Request $request, PeriocularEmailCode $emailCode): View
    {
        $user = $request->user();
        $canUseEmail = $emailCode->canEnroll($user);
        $isEmailConfirmed = $canUseEmail && $emailCode->isConfirmed($request, $user, PeriocularEmailCode::ENROLL);

        // Someone who cannot get the email can still enroll in front of an admin.
        if ($canUseEmail && ! $isEmailConfirmed && ! $request->boolean('tanpa_email')) {
            return view('periocular.email-code', [
                'isPending' => $emailCode->isPending($request, $user, PeriocularEmailCode::ENROLL),
                'isExtraRecording' => false,
            ]);
        }

        return view('periocular.register', [
            'credential' => $user->periocularCredential,
            'isEmailConfirmed' => $isEmailConfirmed,
            'isActiveAtOnce' => $isEmailConfirmed && ! $user->periocular_needs_admin,
        ]);
    }

    public function options(Request $request, PeriocularChallenge $challenges): JsonResponse
    {
        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_REGISTER, $request->user()->id),
        ]);
    }

    public function store(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularDevice $devices, PeriocularMatcher $matcher, UserSessions $sessions, PeriocularApproval $approval, PeriocularEmailCode $emailCode): JsonResponse
    {
        $validated = $request->validate([
            'public_key' => ['required', 'string', 'regex:/^04[0-9a-f]{128}$/'],
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'model_version' => ['required', 'string', Rule::in([PeriocularMatcher::MODEL_VERSION])],
            'trust_device' => ['nullable', 'boolean'],
            'helper_data' => ['required', 'array'],
            'helper_data.salt' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'helper_data.check' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'helper_data.templates' => ['required', 'list', 'min:1', 'max:'.PeriocularTemplates::MAX_ENROLLED],
            // "adapt-*" and "session-*" labels are reserved for templates added later.
            'helper_data.templates.*.label' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/', 'not_regex:/^(adapt|session)-/', 'distinct'],
            ...PeriocularTemplates::rules('helper_data.templates.*'),
            'projections' => ['required', 'list', 'max:'.PeriocularTemplates::MAX_ENROLLED],
            'projections.*' => PeriocularMatcher::rule(),
            ...PeriocularFailure::retryRules(),
        ], ['model_version.in' => 'Halaman ini sudah usang. Muat ulang, lalu daftar lagi.']);

        $helper = $validated['helper_data'];

        if (! PeriocularTemplates::shareSecretLength($helper['templates'])
            || array_filter($helper['templates'], fn (array $t): bool => ! PeriocularTemplates::isConsistent($t)) !== []) {
            return response()->json(['message' => 'Helper data tidak konsisten.'], 422);
        }

        if (strlen(json_encode($helper)) > 32_000 * PeriocularTemplates::MAX_ENROLLED) {
            return response()->json(['message' => 'Helper data terlalu besar.'], 422);
        }

        $user = $request->user();
        $pending = $challenges->consume($request, PeriocularChallenge::PURPOSE_REGISTER);

        if ($pending === null || $pending['user_id'] !== $user->id) {
            return response()->json(['message' => 'Challenge kedaluwarsa. Ulangi pendaftaran.'], 422);
        }

        $message = $challenges->message($request, PeriocularChallenge::PURPOSE_REGISTER, $pending['challenge']);

        if (! $verifier->verify($message, $validated['signature'], $validated['public_key'])) {
            AuthLog::record($request, 'periocular-register', 'failed', $user, null, 'bad_signature');

            return response()->json(['message' => 'Tanda tangan tidak valid.'], 422);
        }

        if (! $matcher->belongTogether($validated['projections'], $helper)) {
            return response()->json(['message' => 'Data pemindaian tidak konsisten. Ulangi pendaftaran.'], 422);
        }

        if (! $matcher->areOnePerson($validated['projections'])) {
            AuthLog::record($request, 'periocular-register', 'failed', $user, null, 'different_people');

            return response()->json(['message' => 'Rekaman pakai dan tanpa kacamata tidak terlihat seperti orang yang sama. Ulangi di tempat yang terang.'], 422);
        }

        // One at a time, so the same face cannot be enrolled for two accounts at the same moment.
        $refused = Cache::lock(self::LOCK, 60)->block(30, function () use ($request, $matcher, $validated, $user, $approval): ?JsonResponse {
            $match = $matcher->findOtherAccount($validated['projections'], $user);

            if ($match !== null) {
                return self::refuseDuplicate($request, 'periocular-register', $match);
            }

            $user->periocularCredential()->updateOrCreate([], [
                'public_key' => $validated['public_key'],
                'helper_data' => $validated['helper_data'],
                'model_version' => $validated['model_version'],
                'last_used_at' => null,
                ...$approval->attributes($request, $user, $matcher->findSimilarAccount($validated['projections'], $user)),
            ]);

            return null;
        });

        if ($refused !== null) {
            return $refused;
        }

        $sessions->endOthers($user, $request->session()->getId());
        $labels = implode('+', array_column($helper['templates'], 'label'));
        AuthLog::record($request, 'periocular-register', 'success', $user, null, Str::limit(PeriocularFailure::withRetries('templates:'.$labels, $validated), 64, ''));

        $emailCode->forget($request);
        $credential = $user->load('periocularCredential')->periocularCredential;

        if (! $credential->isApproved()) {
            defer(fn () => $approval->notifyAdmins($user, $approval->reason($credential)));
        }

        $response = response()->json(['message' => 'Biometrik periokular berhasil didaftarkan.', 'active' => $credential->isApproved()], 201);

        if ($request->boolean('trust_device')) {
            $response->withCookie($devices->cookie($user));
        }

        return $response;
    }

    /** Says the eyes are taken without telling whose they are; only an admin sees the other account. */
    public static function refuseDuplicate(Request $request, string $method, PeriocularCredential $match): JsonResponse
    {
        AuthLog::record($request, $method, 'failed', $request->user(), null, 'duplicate_face')
            ->update(['matched_user_id' => $match->user_id]);

        $approval = app(PeriocularApproval::class);
        $approval->requireAdmin($request->user());
        // After the response, because the caller still holds the lock. "Always": the response is an error.
        defer(fn () => $approval->notifyAdmins($request->user(), 'matanya ditolak karena sudah terdaftar di akun lain.'), always: true);

        return response()->json(['message' => 'Muka ini sudah terdaftar di akun lain. Hubungi admin.', 'duplicate_face' => true], 422);
    }

    /** Logs a scan that failed in the browser, before there was anything to store. */
    public function failure(Request $request): JsonResponse
    {
        $validated = $request->validate(PeriocularFailure::rules());

        AuthLog::record($request, 'periocular-register', 'failed', $request->user(), null, PeriocularFailure::detail($validated));

        return response()->json(['message' => 'Kegagalan dicatat.']);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->user()->periocularCredential()->delete();

        return redirect()->route('account.security')->with('status', 'Biometrik periokular dihapus.');
    }
}
