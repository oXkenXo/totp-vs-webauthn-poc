<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * One-time challenges for the periocular authenticator, kept in the session.
 *
 * The browser signs a message that binds the challenge to its purpose (register or
 * login) and to the site's origin, so a signature cannot be replayed on another site
 * or reused for a different ceremony.
 */
class PeriocularChallenge
{
    public const PURPOSE_REGISTER = 'register';

    public const PURPOSE_LOGIN = 'login';

    public const PURPOSE_ADAPT = 'adapt';

    private const SESSION_KEY = 'periocular_challenge';

    /** Long enough to load the model on a slow connection and to repeat a missed movement. */
    private const TTL_SECONDS = 300;

    /**
     * @return string The challenge, base64url-encoded.
     */
    public function issue(Request $request, string $purpose, int $userId): string
    {
        $challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $request->session()->put(self::SESSION_KEY, [
            'purpose' => $purpose,
            'challenge' => $challenge,
            'user_id' => $userId,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ]);

        return $challenge;
    }

    /**
     * Removes the pending challenge from the session and returns it if it is still valid
     * for this purpose. A challenge can only ever be consumed once.
     *
     * @return array{challenge: string, user_id: int}|null
     */
    public function consume(Request $request, string $purpose): ?array
    {
        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! is_array($pending)
            || ($pending['purpose'] ?? null) !== $purpose
            || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return ['challenge' => $pending['challenge'], 'user_id' => (int) $pending['user_id']];
    }

    /**
     * The exact text the browser signs. Must match buildMessage() in resources/js/periocular/keys.js.
     */
    public function message(Request $request, string $purpose, string $challenge): string
    {
        return implode('|', ['igracias-periocular-v1', $purpose, $request->getSchemeAndHttpHost(), $challenge]);
    }
}
