<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Locks an account after repeated wrong guesses, across all IP addresses. Passwords,
 * periocular signatures (a wrong PIN), eye scans and TOTP codes are counted apart, so knowing the password does
 * not reset the other counts.
 *
 * Someone who only knows the email can trigger the lock, so a trusted device has its own count: the
 * owner can still log in from there while guesses from elsewhere are blocked.
 */
class LoginLockout
{
    public const PASSWORD = 'password';

    public const SIGNATURE = 'signature';

    public const TOTP = 'totp';

    /**
     * Eye scans started without a login. The browser judges the scan, so its failures cannot be trusted
     * to be reported, but every scan needs a challenge from the server, and that is what is counted.
     */
    public const SCAN = 'scan';

    /**
     * The password asked again inside a session, counted per session: guesses on the login page or in
     * another session must not stop the owner from, say, logging out a stolen device.
     */
    public const CONFIRM = 'confirm';

    public const MAX_FAILURES = ['password' => 10, 'signature' => 5, 'totp' => 5, 'scan' => 10, 'confirm' => 10];

    private const LOCK_SECONDS = 900;

    public function __construct(private PeriocularDevice $devices) {}

    /**
     * Counts this attempt as failed until clear() is called, before anything is verified, so
     * parallel requests cannot get more guesses than the limit.
     *
     * @param  key-of<self::MAX_FAILURES>  $kind
     * @return bool False when the account is locked and the attempt must not be verified.
     */
    public function begin(Request $request, string $kind, string $email, ?User $user): bool
    {
        return RateLimiter::hit($this->key($request, $kind, $email, $user), self::LOCK_SECONDS) <= self::MAX_FAILURES[$kind];
    }

    /**
     * @param  key-of<self::MAX_FAILURES>  $kind
     */
    public function isLocked(Request $request, string $kind, string $email, ?User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->key($request, $kind, $email, $user), self::MAX_FAILURES[$kind]);
    }

    /**
     * @param  key-of<self::MAX_FAILURES>  $kind
     */
    public function clear(Request $request, string $kind, string $email, ?User $user): void
    {
        RateLimiter::clear($this->key($request, $kind, $email, $user));
    }

    /**
     * @param  key-of<self::MAX_FAILURES>  $kind
     */
    public function message(Request $request, string $kind, string $email, ?User $user): string
    {
        $minutes = max(1, (int) ceil(RateLimiter::availableIn($this->key($request, $kind, $email, $user)) / 60));

        return "Terlalu banyak percobaan salah. Akun dikunci sementara, coba lagi dalam {$minutes} menit.";
    }

    /** Keyed by email, not user, so unknown emails lock the same way and reveal nothing. */
    private function key(Request $request, string $kind, string $email, ?User $user): string
    {
        $source = $kind === self::CONFIRM
            ? 'session:'.hash('sha256', $request->session()->getId())
            : $this->devices->trustedId($request, $user) ?? 'other';

        return "lockout|{$kind}|{$source}|".hash('sha256', Str::lower($email));
    }
}
