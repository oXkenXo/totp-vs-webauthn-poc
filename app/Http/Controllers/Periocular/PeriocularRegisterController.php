<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularDevice;
use App\Services\PeriocularFailure;
use App\Services\PeriocularTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Enrolls a periocular credential for a user who is already logged in.
 *
 * The camera, feature extraction, fuzzy extractor and key derivation all run in the
 * browser; this controller only receives the resulting public key and helper data, plus
 * a signature proving the browser really holds the matching private key. The helper data
 * holds one template per enrolled condition (e.g. with and without glasses), all locking
 * the same secret, so any of them leads to the same key.
 */
class PeriocularRegisterController extends Controller
{
    public function show(Request $request): View
    {
        return view('periocular.register', [
            'credential' => $request->user()->periocularCredential,
        ]);
    }

    public function options(Request $request, PeriocularChallenge $challenges): JsonResponse
    {
        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_REGISTER, $request->user()->id),
        ]);
    }

    public function store(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularDevice $devices): JsonResponse
    {
        $validated = $request->validate([
            'public_key' => ['required', 'string', 'regex:/^04[0-9a-f]{128}$/'],
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'model_version' => ['required', 'string', 'max:64'],
            'trust_device' => ['nullable', 'boolean'],
            'helper_data' => ['required', 'array'],
            'helper_data.salt' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'helper_data.check' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'helper_data.templates' => ['required', 'list', 'min:1', 'max:'.PeriocularTemplates::MAX_ENROLLED],
            // "adapt-*" and "session-*" labels are reserved for templates added later.
            'helper_data.templates.*.label' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/', 'not_regex:/^(adapt|session)-/', 'distinct'],
            ...PeriocularTemplates::rules('helper_data.templates.*'),
        ]);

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

        $user->periocularCredential()->updateOrCreate([], [
            'public_key' => $validated['public_key'],
            'helper_data' => $validated['helper_data'],
            'model_version' => $validated['model_version'],
            'last_used_at' => null,
        ]);

        $labels = implode('+', array_column($helper['templates'], 'label'));
        AuthLog::record($request, 'periocular-register', 'success', $user, null, Str::limit('templates:'.$labels, 64, ''));

        $response = response()->json(['message' => 'Biometrik periokular berhasil didaftarkan.'], 201);

        if ($request->boolean('trust_device')) {
            // The relation may still hold the previous enrollment.
            $response->withCookie($devices->cookie($user->load('periocularCredential')));
        }

        return $response;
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
