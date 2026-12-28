<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();

        return view('account.security', [
            'passkeys' => $user->webAuthnCredentials()->latest()->get(),
            'periocular' => $user->periocularCredential,
            'periocularRejected' => $user->authLogs()
                ->where('method', 'periocular-review')
                ->latest('id')
                ->first()?->status === 'failed',
            'authLogs' => $user->authLogs()->latest()->limit(15)->get(),
        ]);
    }
}
