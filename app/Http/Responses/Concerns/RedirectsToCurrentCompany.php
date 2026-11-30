<?php

namespace App\Http\Responses\Concerns;

use App\Models\User;
use App\Support\SyncsUserLocale;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

trait RedirectsToCurrentCompany
{
    use SyncsUserLocale;

    protected function redirectPathForCurrentCompany($request, string $redirect): string
    {
        $company = $this->currentCompany($request);

        if (! $company) {
            return route('welcome.create-company', absolute: false);
        }

        URL::defaults(['company' => $company->slug]);

        return "/{$company->slug}{$redirect}";
    }

    protected function currentCompany($request)
    {
        $user = $request->user();

        if (! $user) {
            return null;
        }

        return $user->currentCompany ?? $user->personalCompany();
    }

    /**
     * Start every login with sidebar groups collapsed. The client cookie is
     * rewritten as the user opens groups during the session.
     */
    protected function withCollapsedSidebarGroups(Response $response): Response
    {
        $response->headers->setCookie(Cookie::create(
            'sidebar_groups',
            '',
            now()->addYear()->getTimestamp(),
            '/',
            null,
            null,
            false,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
    }

    /**
     * Carry the marketing/login locale into the staff session by storing it on
     * the user, then collapse sidebar groups for a clean first paint.
     */
    protected function finalizeLoginResponse($request, Response $response): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $this->syncUserLocaleFromRequest($user, $request);
        }

        return $this->withCollapsedSidebarGroups($response);
    }
}
