<?php

namespace App\Http\Responses\Concerns;

use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

trait RedirectsToCurrentCompany
{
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
}
