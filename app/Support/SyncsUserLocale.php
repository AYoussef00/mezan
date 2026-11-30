<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Keep the staff UI language aligned with the locale the visitor already chose
 * on marketing / login (cookie or ?lang=), without overwriting an intentional
 * profile preference the user set later.
 */
trait SyncsUserLocale
{
    /**
     * Persist the current request locale onto the user when their profile
     * locale is empty or differs from an explicit guest choice.
     *
     * On login we adopt the guest cookie / app locale so Arabic marketing
     * leads into an Arabic dashboard (and English into English).
     */
    protected function syncUserLocaleFromRequest(User $user, Request $request): void
    {
        $locale = $this->resolvedGuestLocale($request);

        if ($locale === null || ! Locales::isSupported($locale)) {
            return;
        }

        if ($user->locale === $locale) {
            return;
        }

        // Always adopt the locale the visitor used to reach login/register so
        // marketing language carries into the staff app for this session/user.
        $user->forceFill(['locale' => $locale])->save();
    }

    protected function resolvedGuestLocale(Request $request): ?string
    {
        $fromQuery = $request->query(Locales::QUERY);

        if (is_string($fromQuery) && Locales::isSupported($fromQuery)) {
            return $fromQuery;
        }

        $fromCookie = $request->cookie(Locales::COOKIE);

        if (is_string($fromCookie) && Locales::isSupported($fromCookie)) {
            return $fromCookie;
        }

        $current = app()->getLocale();

        return Locales::isSupported($current) ? $current : null;
    }
}
