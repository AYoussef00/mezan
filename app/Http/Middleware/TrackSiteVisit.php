<?php

namespace App\Http\Middleware;

use App\Support\Analytics\SiteVisitRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records public marketing page views after the response is built.
 * Redirects, signed-in staff, and bots are skipped.
 */
class TrackSiteVisit
{
    public function __construct(private SiteVisitRecorder $recorder) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $this->recorder->record($request, $response);

        return $response;
    }
}
