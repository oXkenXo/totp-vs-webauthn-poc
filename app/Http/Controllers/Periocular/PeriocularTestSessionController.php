<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Services\PeriocularTestSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Opens an admin's test link: from then on the login page asks which scenario is being tested. */
class PeriocularTestSessionController extends Controller
{
    public function show(Request $request, PeriocularTestSession $testSession): RedirectResponse
    {
        abort_unless($request->hasValidRelativeSignature(), 403, 'Link uji ini salah atau sudah kedaluwarsa. Minta link baru ke admin.');

        return redirect()->route('periocular.login')->withCookie($testSession->cookie($request));
    }
}
