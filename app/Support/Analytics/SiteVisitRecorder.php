<?php

namespace App\Support\Analytics;

use App\Models\SiteVisit;
use App\Support\Seo\MarketingPageCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SiteVisitRecorder
{
    public function record(Request $request, Response $response): void
    {
        if (! $this->shouldRecord($request, $response)) {
            return;
        }

        try {
            if (! Schema::hasTable('site_visits')) {
                return;
            }

            $country = VisitorCountry::fromRequest($request);
            $slug = $this->pageSlug($request);

            if ($slug === null) {
                return;
            }

            SiteVisit::query()->create([
                'visited_at' => now(),
                'path' => '/'.ltrim($request->path() === '/' ? '' : $request->path(), '/'),
                'page_slug' => $slug,
                'locale' => app()->getLocale(),
                'country_code' => $country['country_code'],
                'is_local' => $country['is_local'],
                'visitor_hash' => $this->visitorHash($request),
            ]);
        } catch (Throwable) {
            // Analytics must never break a public page.
        }
    }

    private function shouldRecord(Request $request, Response $response): bool
    {
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200) {
            return false;
        }

        if ($request->user() !== null) {
            return false;
        }

        if ($this->pageSlug($request) === null) {
            return false;
        }

        return ! $this->isBot((string) $request->userAgent());
    }

    private function pageSlug(Request $request): ?string
    {
        if ($request->routeIs('home')) {
            return 'home';
        }

        if (! $request->routeIs('marketing.*')) {
            return null;
        }

        $name = (string) $request->route()?->getName();
        $slug = str_replace('marketing.', '', $name);

        return MarketingPageCatalog::findBySlug($slug) !== null ? $slug : null;
    }

    private function isBot(string $userAgent): bool
    {
        if (trim($userAgent) === '') {
            return true;
        }

        return preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|quora link preview|whatsapp|telegrambot|preview/i', $userAgent) === 1;
    }

    private function visitorHash(Request $request): string
    {
        return hash_hmac(
            'sha256',
            (string) $request->ip().'|'.(string) $request->userAgent(),
            (string) config('app.key'),
        );
    }
}
