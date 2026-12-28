<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Services\PeriocularEmailCode;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * Before eyes are enrolled or recorded again: the emailed code is enough, so the password is only asked
 * from someone who cannot use that code ("tanpa_email", or a site that cannot send email).
 */
class ConfirmPeriocularChange extends RequirePassword
{
    /**
     * {@inheritDoc}
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        return $this->isSettledByEmail($request, app(PeriocularEmailCode::class))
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

        // The pages only show the step that asks for the code until it was entered.
        return $emailCode->isConfirmed($request, $user, PeriocularEmailCode::ENROLL)
            || $request->routeIs('periocular.email-code.*')
            || ($request->isMethod('GET') && ! $request->boolean('tanpa_email'));
    }
}
