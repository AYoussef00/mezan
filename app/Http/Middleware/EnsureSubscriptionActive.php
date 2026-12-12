<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds authenticated (non–site-admin) users whose subscription end date has
 * passed on a renew screen. They stay signed in so they can read the message
 * and sign out, but they cannot use the rest of the app until an admin
 * extends their dates.
 */
class EnsureSubscriptionActive
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        if (! $user || $this->isExempt($request)) {
            return $next($request);
        }

        if (! $user->subscriptionRequiresRenewal()) {
            return $next($request);
        }

        return redirect()->route('subscription.expired');
    }

    protected function isExempt(Request $request): bool
    {
        if ($request->routeIs(
            'subscription.expired',
            'account.disabled',
            'impersonation.stop',
            'logout',
            'login',
            'invoices.public',
            'register',
            'register.store',
            'password.request',
            'password.reset',
            'password.email',
            'password.update',
            'two-factor.login',
            'two-factor.login.store',
            'verification.notice',
            'verification.verify',
            'verification.send',
            'legal.accept',
            'edit-locks.heartbeat',
            'edit-locks.release',
        )) {
            return true;
        }

        return preg_match('#^livewire(-[a-z0-9]+)?/#', ltrim($request->path(), '/')) === 1;
    }
}
