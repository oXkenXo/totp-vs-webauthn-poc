<?php

namespace App\Services;

use App\Mail\PeriocularNeedsAdminMail;
use App\Models\PeriocularCredential;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Decides whether newly enrolled eyes can be used at once or have to wait for an admin, and tells the
 * admins by email when someone waits for them.
 */
class PeriocularApproval
{
    public function __construct(private PeriocularEmailCode $emailCode) {}

    /**
     * Attributes for a new or replaced enrollment.
     *
     * @return array<string, mixed>
     */
    public function attributes(Request $request, User $user, ?PeriocularCredential $similar): array
    {
        $isConfirmed = $this->emailCode->canEnroll($user) && $this->emailCode->isConfirmed($request, $user, PeriocularEmailCode::ENROLL);

        if ($similar !== null) {
            $this->requireAdmin($user);
        }

        $approval = $isConfirmed && ! $user->periocular_needs_admin
            ? PeriocularCredential::approvedByEmail()
            : PeriocularCredential::awaitingApproval($isConfirmed);

        return ['similar_user_id' => $similar?->user_id, ...$approval];
    }

    /**
     * From now on only an admin can approve this account's eyes. Otherwise someone whose face already
     * has an account could keep trying in other light until the comparison misses it.
     */
    public function requireAdmin(User $user): void
    {
        $user->forceFill(['periocular_needs_admin' => true])->save();
    }

    /** At most one email per account per hour. Never stops the enrollment when it cannot be sent. */
    public function notifyAdmins(User $user, string $reason): void
    {
        $admins = config('auth.admin_emails');

        if ($admins === [] || ! PeriocularEmailCode::canSendEmail()) {
            return;
        }

        RateLimiter::attempt(
            "periocular-needs-admin|{$user->id}",
            1,
            fn () => rescue(fn () => Mail::to($admins)->send(new PeriocularNeedsAdminMail($user, $reason))),
            3600,
        );
    }

    public function reason(PeriocularCredential $credential): string
    {
        return match (true) {
            $credential->similar_user_id !== null => 'matanya mirip akun lain. Pastikan ini dua orang yang berbeda.',
            $credential->email_confirmed_at !== null => 'akun ini pernah ditolak, jadi perlu diperiksa lagi.',
            default => 'emailnya belum dibuktikan dengan kode. Cocokkan orangnya dengan kartu mahasiswa.',
        };
    }
}
