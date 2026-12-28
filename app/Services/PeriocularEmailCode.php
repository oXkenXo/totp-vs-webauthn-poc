<?php

namespace App\Services;

use App\Mail\PeriocularEmailCodeMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Proves that whoever sits at this browser can read the account's email, with a one-time code.
 *
 * To enroll, it takes the place of an admin who compares the person with the student card, so a stolen
 * password is not enough to put someone else's eyes on an account. To log in on a device that is not
 * trusted, it takes the place of the password before the helper data is released. The proof belongs to
 * one session and one purpose.
 */
class PeriocularEmailCode
{
    public const ENROLL = 'enroll';

    public const LOGIN = 'login';

    public const CODE_MINUTES = 10;

    /** How long after the code was entered the eyes can be enrolled, or scanned to log in. */
    public const PROOF_MINUTES = 30;

    public const MAX_GUESSES = 5;

    /** Per account. Each email gives new guesses, so this also limits those. Anyone can ask for the ones to log in. */
    public const MAX_EMAILS_PER_DAY = [self::ENROLL => 10, self::LOGIN => 20];

    private const PENDING = 'periocular_email_code_';

    private const PROOF = 'periocular_email_proof_';

    /** Whether this site can send email. Without it, enrollments wait for an admin and logins ask for the password. */
    public static function canSendEmail(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true) || app()->environment('local');
    }

    /** Whether a code to this address says enough about who the user is to activate their eyes. */
    public function canEnroll(User $user): bool
    {
        $domains = config('auth.periocular_email_domains');

        return self::canSendEmail() && ($domains === [] || in_array(Str::afterLast($user->email, '@'), $domains, true));
    }

    /**
     * @param  key-of<self::MAX_EMAILS_PER_DAY>  $purpose
     * @return bool False when it could not be sent.
     */
    public function send(Request $request, User $user, string $purpose): bool
    {
        if (RateLimiter::hit("periocular-email-code|{$purpose}|{$user->id}", 86_400) > self::MAX_EMAILS_PER_DAY[$purpose]) {
            return false;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        try {
            Mail::to($user->email)->send(new PeriocularEmailCodeMail($code, self::CODE_MINUTES, $purpose === self::LOGIN));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return false;
        }

        $request->session()->put(self::PENDING.$purpose, [
            'id' => Str::random(32),
            'user_id' => $user->id,
            'hash' => $this->hash($code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES)->getTimestamp(),
        ]);

        return true;
    }

    public function isPending(Request $request, User $user, string $purpose): bool
    {
        return $this->current($request, self::PENDING.$purpose, $user) !== null;
    }

    /** Checks a typed code. A right one works once, and too many wrong ones end it. */
    public function confirm(Request $request, User $user, string $purpose, string $code): bool
    {
        $pending = $this->current($request, self::PENDING.$purpose, $user);

        // Counted before comparing, so requests sent at the same moment do not get more guesses.
        if ($pending === null || RateLimiter::hit("periocular-email-guess|{$pending['id']}", self::CODE_MINUTES * 60) > self::MAX_GUESSES) {
            $request->session()->forget(self::PENDING.$purpose);

            return false;
        }

        if (! hash_equals($pending['hash'], $this->hash($code))) {
            return false;
        }

        $request->session()->forget(self::PENDING.$purpose);
        $request->session()->put(self::PROOF.$purpose, [
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(self::PROOF_MINUTES)->getTimestamp(),
        ]);
        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();

        return true;
    }

    public function isConfirmed(Request $request, User $user, string $purpose): bool
    {
        return $this->current($request, self::PROOF.$purpose, $user) !== null;
    }

    /** After an enrollment: the next one needs a new code. */
    public function forget(Request $request): void
    {
        $request->session()->forget([self::PENDING.self::ENROLL, self::PROOF.self::ENROLL]);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function current(Request $request, string $key, User $user): ?array
    {
        $value = $request->session()->get($key);

        return is_array($value) && $value['user_id'] === $user->id && $value['expires_at'] > now()->getTimestamp() ? $value : null;
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }
}
