<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuthLog;
use App\Models\PeriocularCredential;
use App\Services\PeriocularApproval;
use App\Services\UserSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Lets an admin approve enrollments. The server cannot know whose eyes were enrolled, only whether
 * they already have another account: a person has to watch the scan and compare the face with the student card.
 * The short-lived code shown after the scan ties that moment to the right account.
 */
class PeriocularReviewController extends Controller
{
    private const LOG_METHOD = 'periocular-review';

    public function index(): View
    {
        return view('admin.periocular', [
            'pending' => PeriocularCredential::with(['user', 'similarUser'])->whereNull('approved_at')->latest('updated_at')->get(),
            'approved' => PeriocularCredential::with(['user', 'approver'])->whereNotNull('approved_at')->latest('approved_at')->paginate(25),
            'duplicates' => AuthLog::with(['user', 'matchedUser'])->where('detail', 'duplicate_face')->latest()->limit(10)->get(),
        ]);
    }

    public function approve(Request $request, PeriocularCredential $credential): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        if ($credential->user_id === $request->user()->id) {
            return back()->withErrors(['code' => 'Kamu tidak bisa menyetujui akunmu sendiri. Minta admin lain.']);
        }

        // The conditions are repeated in the update, so an enrollment replaced meanwhile is not approved.
        $approved = PeriocularCredential::whereKey($credential->getKey())
            ->whereNull('approved_at')
            ->where('approval_code', $validated['code'])
            ->where('approval_code_expires_at', '>', now())
            ->update([
                'approved_at' => now(),
                'approved_by' => $request->user()->id,
                'approval_code' => null,
                'approval_code_expires_at' => null,
            ]);

        if ($approved === 0) {
            return back()->withErrors(['code' => "Kode untuk {$credential->user->name} salah atau kedaluwarsa. Minta dia daftar ulang di depanmu."]);
        }

        $credential->user->forceFill(['periocular_needs_admin' => false])->save();
        AuthLog::record($request, self::LOG_METHOD, 'success', $credential->user, null, 'approved');

        return redirect()->route('admin.periocular.index')->with('status', "Mata {$credential->user->name} disetujui.");
    }

    /** Rejects a pending enrollment, or withdraws an approved one. */
    public function destroy(Request $request, PeriocularCredential $credential, UserSessions $sessions, PeriocularApproval $approval): RedirectResponse
    {
        $credential->delete();
        $approval->requireAdmin($credential->user);

        // Whoever used the eyes withdrawn here may still be logged in. A rejected scan never logged anyone in.
        if ($credential->isApproved()) {
            $sessions->endOthers($credential->user, $request->session()->getId());
        }

        AuthLog::record($request, self::LOG_METHOD, 'failed', $credential->user, null, $credential->isApproved() ? 'revoked' : 'rejected');

        return redirect()->route('admin.periocular.index')->with('status', "Pendaftaran mata {$credential->user->name} dihapus.");
    }
}
