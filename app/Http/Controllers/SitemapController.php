<?php

namespace App\Http\Controllers;

use App\Support\Seo\MarketingPageCatalog;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $urls = MarketingPageCatalog::sitemapEntries();

        $xml = view('marketing.sitemap', [
            'urls' => $urls,
        ])->render();

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }
}
