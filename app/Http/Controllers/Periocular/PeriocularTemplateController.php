<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularDevice;
use App\Services\PeriocularEmailCode;
use App\Services\PeriocularMatcher;
use App\Services\PeriocularTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Extra templates for an enrolled account, in two ways. The user records another session on purpose
 * (other light, another day), or adaptive enrollment: right after a periocular login that matched with many bit errors (a new room,
 * light from another side), the browser still holds the unlocked secret and the private key. It
 * locks the same secret with that login's bits and sends the new template, signed with the key
 * together with the template's digest, so only the key holder can add or alter templates.
 */
class PeriocularTemplateController extends Controller
{
    public function create(Request $request, PeriocularDevice $devices, PeriocularEmailCode $emailCode): View|RedirectResponse
    {
        $user = $request->user();
        $credential = $user->periocularCredential;

        if ($credential === null) {
            return redirect()->route('periocular.register');
        }

        $remaining = PeriocularTemplates::remainingSessions($credential->helper_data['templates']);

        if ($remaining > 0
            && ! $devices->mayFetchHelperData($request)
            && ! $emailCode->isConfirmed($request, $user, PeriocularEmailCode::ENROLL)) {
            return view('periocular.email-code', [
                'isPending' => $emailCode->isPending($request, $user, PeriocularEmailCode::ENROLL),
                'isExtraRecording' => true,
            ]);
        }

        return view('periocular.add-session', ['remaining' => $remaining]);
    }

    public function options(Request $request, PeriocularChallenge $challenges, PeriocularDevice $devices, PeriocularEmailCode $emailCode): JsonResponse
    {
        $credential = $request->user()->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Akun ini belum mendaftarkan biometrik periokular.'], 422);
        }

        // Eyes of another version were never compared with the other accounts.
        if (! $credential->hasCurrentModel()) {
            return response()->json(['message' => 'Metode pengenalan mata sudah diperbarui sejak kamu mendaftar. Daftarkan ulang matamu.'], 422);
        }

        if (! $devices->mayFetchHelperData($request) && ! $emailCode->isConfirmed($request, $request->user(), PeriocularEmailCode::ENROLL)) {
            return response()->json(['message' => 'Buktikan dulu ini kamu.'], 423);
        }

        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_ADAPT, $request->user()->id),
            'helper_data' => $credential->helper_data,
            'model_version' => $credential->model_version,
        ]);
    }

    public function store(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularMatcher $matcher): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'kind' => ['required', Rule::in(array_keys(PeriocularTemplates::PREFIXES))],
            'template' => ['required', 'array'],
            ...PeriocularTemplates::rules('template'),
            // Also for a learned one: that it just opened this account is only the browser's word.
            'projections' => ['required', 'list', 'size:1'],
            'projections.*' => PeriocularMatcher::rule(),
        ]);

        $pending = $challenges->consume($request, PeriocularChallenge::PURPOSE_ADAPT);

        // Shared with enrollment: two templates arriving together must not overwrite each other, and
        // an enrollment replaced meanwhile must not get a template of the old one.
        return Cache::lock(PeriocularRegisterController::LOCK, 60)
            ->block(30, fn (): JsonResponse => $this->add($request, $validated, $pending, $challenges, $verifier, $matcher));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array{challenge: string, user_id: int}|null  $pending
     */
    private function add(Request $request, array $validated, ?array $pending, PeriocularChallenge $challenges, EcdsaVerifier $verifier, PeriocularMatcher $matcher): JsonResponse
    {
        $user = $request->user();
        $credential = $user->periocularCredential()->first();

        if ($credential === null || $pending === null || $pending['user_id'] !== $user->id) {
            return response()->json(['message' => 'Challenge kedaluwarsa.'], 422);
        }

        $template = $validated['template'];
        $templates = $credential->helper_data['templates'];

        if (! PeriocularTemplates::isConsistent($template) || ! PeriocularTemplates::shareSecretLength([...$templates, $template])) {
            return response()->json(['message' => 'Template tidak konsisten.'], 422);
        }

        $message = $challenges->message(
            $request,
            PeriocularChallenge::PURPOSE_ADAPT,
            $pending['challenge'].'|'.PeriocularTemplates::digest($template),
        );

        if (! $verifier->verify($message, $validated['signature'], $credential->public_key)) {
            AuthLog::record($request, 'periocular-adapt', 'failed', $user, null, 'bad_signature');

            return response()->json(['message' => 'PIN tidak cocok dengan PIN saat mendaftar.'], 422);
        }

        if (! $matcher->belongTogether($validated['projections'], ['templates' => [$template]] + $credential->helper_data)) {
            return response()->json(['message' => 'Data pemindaian tidak konsisten. Ulangi rekaman.'], 422);
        }

        // Before openAccount(), so an admin sees whose eyes they were.
        $match = $matcher->findOtherAccount($validated['projections'], $user);

        if ($match !== null) {
            return PeriocularRegisterController::refuseDuplicate($request, 'periocular-adapt', $match);
        }

        if (! $matcher->openAccount($validated['projections'], $credential->helper_data)) {
            AuthLog::record($request, 'periocular-adapt', 'failed', $user, null, 'not_recognized');

            return response()->json(['message' => 'Mata tidak cocok dengan akun ini.'], 422);
        }

        $result = PeriocularTemplates::add($templates, $template, $validated['kind']);

        if ($result === null) {
            return response()->json(['message' => 'Tidak ada slot untuk template baru.'], 409);
        }

        $credential->forceFill(['helper_data' => ['templates' => $result['templates']] + $credential->helper_data])->save();

        AuthLog::record(
            $request,
            'periocular-adapt',
            'success',
            $user,
            null,
            'template:'.$result['label'].($result['replaced'] ? ' replaced:'.$result['replaced'] : ''),
        );

        return response()->json([
            'label' => $result['label'],
            'replaced' => $result['replaced'],
            'remaining' => PeriocularTemplates::remainingSessions($result['templates']),
        ], 201);
    }
}
