<?php

namespace App\Http\Controllers;

use App\Support\Http\CanonicalUrl;
use Illuminate\Http\Response;

class RobotsController extends Controller
{
    public function __invoke(): Response
    {
        $sitemap = CanonicalUrl::route('sitemap');

        $body = <<<TXT
User-agent: *
Allow: /
Allow: /accounting-software
Allow: /invoicing
Allow: /financial-reports
Allow: /sales-and-purchases
Allow: /vat-management
Allow: /multi-company-accounting
Allow: /sitemap.xml

# Authenticated / private surfaces (auth still required; crawl guidance only)
Disallow: /admin
Disallow: /companies
Disallow: /settings
Disallow: /pay/
Disallow: /my-pay/
Disallow: /portal/
Disallow: /docs
Disallow: /livewire
Disallow: /interest-requests
Disallow: /account-disabled

Sitemap: {$sitemap}

TXT;

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
