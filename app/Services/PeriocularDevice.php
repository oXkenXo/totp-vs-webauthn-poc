<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Trusted devices for periocular login. Helper data lets anyone test guessed eyes offline, so it is
 * only released after the password, or to a browser that already proved the periocular key or enrolled
 * it. Such a browser holds a cookie, encrypted and authenticated by Laravel, tied to one account and
 * one enrollment: enrolling again, deleting the biometrics or signing out the other devices ends the
 * trust everywhere else.
 */
class PeriocularDevice
{
    public const TRUST_DAYS = 90;

    /** How long a session may fetch helper data after the password or the eyes were checked. */
    private const PROVEN_SECONDS = 900;

    private const PROVEN_AT = 'periocular_proven_at';

    private const PREFIX = 'periocular_device_';

    /** Call only once the credential's owner is proven. One cookie per account, for shared browsers. */
    public function cookie(User $user): HttpCookie
    {
        return Cookie::make($this->name($user), json_encode([
            'id' => Str::random(32),
            'user_id' => $user->id,
            'salt' => $user->periocularCredential->helper_data['salt'],
            'version' => $user->periocularCredential->device_version,
            'expires_at' => now()->addDays(self::TRUST_DAYS)->getTimestamp(),
        ]), self::TRUST_DAYS * 24 * 60);
    }

    /** The device's own id when it is trusted for this account, otherwise null. */
    public function trustedId(Request $request, ?User $user): ?string
    {
        $value = $user ? $request->cookie($this->name($user)) : null;
        $device = is_string($value) ? json_decode($value, true) : null;
        $credential = $user?->periocularCredential;

        if (! is_array($device)
            || $credential === null
            || ($device['user_id'] ?? null) !== $user->id
            || ($device['salt'] ?? null) !== $credential->helper_data['salt']
            || ($device['version'] ?? 0) !== $credential->device_version
            || ($device['expires_at'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return $device['id'] ?? null;
    }

    /** The account that trusted this device last, so its owner does not have to type the email again. */
    public function rememberedEmail(Request $request): ?string
    {
        return collect($request->cookies->all())
            ->filter(fn (mixed $value, string $name): bool => is_string($value) && str_starts_with($name, self::PREFIX))
            ->map(fn (string $value): mixed => json_decode($value, true))
            ->filter(fn (mixed $device): bool => is_array($device))
            ->sortByDesc('expires_at')
            ->map(fn (array $device): ?User => User::find($device['user_id'] ?? null))
            ->first(fn (?User $user): bool => $this->trustedId($request, $user) !== null)
            ?->email;
    }

    /** Remembers in this session that a periocular login just succeeded. */
    public function markProven(Request $request): void
    {
        $request->session()->put(self::PROVEN_AT, now()->getTimestamp());
    }

    /**
     * Whether a logged-in session may have its helper data: a trusted device, or the password or the eyes
     * checked a moment ago. Being logged in is not enough, since anyone can use a session left open.
     */
    public function mayFetchHelperData(Request $request): bool
    {
        return $this->isRecentlyProven($request) || $this->trustedId($request, $request->user()) !== null;
    }

    /** Whether the password or the eyes were checked in this session a moment ago. */
    public function isRecentlyProven(Request $request): bool
    {
        $provenAt = max(
            (int) $request->session()->get(self::PROVEN_AT, 0),
            (int) $request->session()->get('auth.password_confirmed_at', 0),
        );

        return now()->getTimestamp() - $provenAt <= self::PROVEN_SECONDS;
    }

    private function name(User $user): string
    {
        return self::PREFIX.$user->id;
    }
}
