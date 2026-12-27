<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularChallenge;
use App\Services\PeriocularTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
    public function create(Request $request): View|RedirectResponse
    {
        $credential = $request->user()->periocularCredential;

        if ($credential === null) {
            return redirect()->route('periocular.register');
        }

        return view('periocular.add-session', ['remaining' => PeriocularTemplates::remainingSessions($credential->helper_data['templates'])]);
    }

    public function options(Request $request, PeriocularChallenge $challenges): JsonResponse
    {
        $credential = $request->user()->periocularCredential;

        if ($credential === null) {
            return response()->json(['message' => 'Akun ini belum mendaftarkan biometrik periokular.'], 422);
        }

        return response()->json([
            'challenge' => $challenges->issue($request, PeriocularChallenge::PURPOSE_ADAPT, $request->user()->id),
            'helper_data' => $credential->helper_data,
            'model_version' => $credential->model_version,
        ]);
    }

    public function store(Request $request, PeriocularChallenge $challenges, EcdsaVerifier $verifier): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{128}$/'],
            'kind' => ['required', Rule::in(array_keys(PeriocularTemplates::PREFIXES))],
            'template' => ['required', 'array'],
            ...PeriocularTemplates::rules('template'),
        ]);

        $user = $request->user();
        $credential = $user->periocularCredential;
        $pending = $challenges->consume($request, PeriocularChallenge::PURPOSE_ADAPT);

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
