<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Test sessions for the research. Only a browser that opened an admin's link may say who is in front of
 * the camera (the owner, someone else, or a photo), so nobody else can add labeled attempts to the data.
 * The browser keeps this in a cookie, encrypted and authenticated by Laravel, because testers log out
 * between attempts and that ends the session.
 */
class PeriocularTestSession
{
    public const HOURS = 3;

    private const COOKIE = 'periocular_test_session';

    /** Signed without the host, so it also works when a proxy changes how the site sees its own address. */
    public function link(): string
    {
        return url(URL::temporarySignedRoute('periocular.test-session', now()->addHours(self::HOURS), absolute: false));
    }

    /** Ends together with the link, however late it is opened. Call only for a link with a valid signature. */
    public function cookie(Request $request): HttpCookie
    {
        $expiresAt = $request->integer('expires');

        return Cookie::make(self::COOKIE, (string) $expiresAt, (int) ceil(($expiresAt - now()->getTimestamp()) / 60));
    }

    public function isActive(Request $request): bool
    {
        $expiresAt = $request->cookie(self::COOKIE);

        return is_string($expiresAt) && (int) $expiresAt > now()->getTimestamp();
    }
}
