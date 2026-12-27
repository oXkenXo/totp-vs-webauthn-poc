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
 * one enrollment: enrolling again or deleting the biometrics ends the trust on every device.
 */
class PeriocularDevice
{
    public const TRUST_DAYS = 90;

    private const PREFIX = 'periocular_device_';

    /** Call only once the credential's owner is proven. One cookie per account, for shared browsers. */
    public function cookie(User $user): HttpCookie
    {
        return Cookie::make($this->name($user), json_encode([
            'id' => Str::random(32),
            'user_id' => $user->id,
            'salt' => $user->periocularCredential->helper_data['salt'],
            'expires_at' => now()->addDays(self::TRUST_DAYS)->getTimestamp(),
        ]), self::TRUST_DAYS * 24 * 60);
    }

    /** The device's own id when it is trusted for this account, otherwise null. */
    public function trustedId(Request $request, ?User $user): ?string
    {
        $value = $user ? $request->cookie($this->name($user)) : null;
        $device = is_string($value) ? json_decode($value, true) : null;
        $salt = $user?->periocularCredential?->helper_data['salt'] ?? null;

        if (! is_array($device)
            || $salt === null
            || ($device['user_id'] ?? null) !== $user->id
            || ($device['salt'] ?? null) !== $salt
            || ($device['expires_at'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return $device['id'] ?? null;
    }

    /** Whether this browser is trusted for some account, to decide if the password field starts hidden. */
    public function browserHasAny(Request $request): bool
    {
        return array_filter(array_keys($request->cookies->all()), fn (string|int $name): bool => str_starts_with((string) $name, self::PREFIX)) !== [];
    }

    private function name(User $user): string
    {
        return self::PREFIX.$user->id;
    }
}
