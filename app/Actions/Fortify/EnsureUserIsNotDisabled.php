<?php

namespace App\Actions\Fortify;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Login-pipeline step that stops a site-admin-disabled account from signing in.
 *
 * Runs *after* AttemptToAuthenticate on purpose: credentials are validated
 * first, so the response can't be used as an oracle for whether a given email
 * belongs to a disabled account. The EnsureUserIsActive middleware is the
 * authoritative gate (it also covers the two-factor challenge, passkey login,
 * and already-open sessions); this step sends the visitor to the dedicated
 * account-disabled page instead of leaving them on the login form.
 */
class EnsureUserIsNotDisabled
{
    /**
     * @param  Closure(Request): mixed  $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (Auth::guard('web')->user()?->isDisabled()) {
            Auth::guard('web')->logout();

            return redirect()->route('account.disabled');
        }

        return $next($request);
    }
}
