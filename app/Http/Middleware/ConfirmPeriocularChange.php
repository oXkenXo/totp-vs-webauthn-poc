<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Services\PeriocularDevice;
use App\Services\PeriocularEmailCode;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * Before eyes are enrolled or recorded again.
 *
 * Enrolling decides whose eyes open the account, and a computer left open often has its owner's email open
 * too. So besides the emailed code it needs a login a moment ago, with the eyes or the password, or else the
 * password again. An added recording must match the enrolled eyes, so there the emailed code is enough, and
 * the password is for someone who cannot use that code ("tanpa_email", or a site that cannot send email).
 */
class ConfirmPeriocularChange extends RequirePassword
{
    /**
     * {@inheritDoc}
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        $isSettled = $request->routeIs('periocular.register*')
            ? app(PeriocularDevice::class)->isRecentlyProven($request)
            : $this->isSettledByEmail($request, app(PeriocularEmailCode::class));

        return $isSettled
            ? $next($request)
            : parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds ?? ConfirmPasswordController::TIMEOUT_SECONDS);
    }

    /**
     * @param  Request  $request
     */
    private function isSettledByEmail($request, PeriocularEmailCode $emailCode): bool
    {
        $user = $request->user();

        if (! $emailCode->canEnroll($user)) {
            return false;
        }

        // The page only shows the step that asks for the code until it was entered.
        return $emailCode->isConfirmed($request, $user, PeriocularEmailCode::ENROLL)
            || $request->routeIs('periocular.email-code.*')
            || ($request->isMethod('GET') && ! $request->boolean('tanpa_email'));
    }
}
