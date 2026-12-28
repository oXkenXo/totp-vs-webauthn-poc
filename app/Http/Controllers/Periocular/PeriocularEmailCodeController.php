<?php

namespace App\Http\Controllers\Periocular;

use App\Http\Controllers\Controller;
use App\Services\PeriocularEmailCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The email code asked before eyes are enrolled or recorded again; see PeriocularEmailCode. */
class PeriocularEmailCodeController extends Controller
{
    /** Sends a new code, which replaces the previous one. */
    public function store(Request $request, PeriocularEmailCode $emailCode): RedirectResponse
    {
        $user = $request->user();
        abort_unless($emailCode->canEnroll($user), 404);

        return $emailCode->send($request, $user, PeriocularEmailCode::ENROLL)
            ? $this->backToPage($request)->with('status', "Kode sudah dikirim ke {$user->email}. Cek juga folder spam.")
            : $this->backToPage($request)->withErrors(['code' => 'Kode gagal dikirim. Coba lagi nanti, atau pakai cara lain di bawah.']);
    }

    public function update(Request $request, PeriocularEmailCode $emailCode): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']], ['code' => 'Isi 6 angka dari email.']);

        if (! $emailCode->confirm($request, $request->user(), PeriocularEmailCode::ENROLL, $validated['code'])) {
            return $this->backToPage($request)->withErrors(['code' => $emailCode->isPending($request, $request->user(), PeriocularEmailCode::ENROLL)
                ? 'Kode salah. Cek lagi email terbaru dari kami.'
                : 'Kode sudah tidak berlaku. Minta kode baru.']);
        }

        return $this->backToPage($request)->with('status', 'Email terbukti. Sekarang pindai matamu.');
    }

    /** The step is part of two pages: enrolling, and adding a recording. */
    private function backToPage(Request $request): RedirectResponse
    {
        return redirect()->route($request->boolean('extra_recording') ? 'periocular.templates.create' : 'periocular.register');
    }
}
