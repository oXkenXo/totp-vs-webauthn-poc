<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Services\PeriocularEmailCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The email code asked before eyes are enrolled; see PeriocularEmailCode. */
class PeriocularEmailCodeController extends Controller
{
    /** Sends a new code, which replaces the previous one. */
    public function store(Request $request, PeriocularEmailCode $emailCode): RedirectResponse
    {
        $user = $request->user();
        abort_unless($emailCode->canEnroll($user), 404);

        return $emailCode->send($request, $user, PeriocularEmailCode::ENROLL)
            ? redirect()->route('periocular.register')->with('status', "Kode sudah dikirim ke {$user->email}. Cek juga folder spam.")
            : redirect()->route('periocular.register')->withErrors(['code' => 'Kode gagal dikirim. Coba lagi nanti, atau daftar di depan admin.']);
    }

    public function update(Request $request, PeriocularEmailCode $emailCode): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']], ['code' => 'Isi 6 angka dari email.']);

        if (! $emailCode->confirm($request, $request->user(), PeriocularEmailCode::ENROLL, $validated['code'])) {
            return redirect()->route('periocular.register')->withErrors(['code' => $emailCode->isPending($request, $request->user(), PeriocularEmailCode::ENROLL)
                ? 'Kode salah. Cek lagi email terbaru dari kami.'
                : 'Kode sudah tidak berlaku. Minta kode baru.']);
        }

        return redirect()->route('periocular.register')->with('status', 'Email terbukti. Sekarang pindai matamu.');
    }
}
