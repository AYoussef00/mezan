<?php

namespace App\Http\Controllers;

use App\Support\Seo\MarketingPageCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MarketingLandingController extends Controller
{
    public function __invoke(Request $request, ?string $slug = null): View
    {
        $slug ??= (string) $request->route('slug');

        if ($slug === '' && is_string($request->route()?->getName())) {
            $slug = str_replace('marketing.', '', $request->route()->getName());
        }

        $page = MarketingPageCatalog::findBySlug($slug);

        if ($page === null || $slug === 'home') {
            throw new NotFoundHttpException;
        }

        $view = 'marketing.pages.'.$slug;

        if (! view()->exists($view)) {
            throw new NotFoundHttpException;
        }

        return view($view, [
            'seo' => $page,
            'canonical' => MarketingPageCatalog::canonicalUrl($page),
            'registerUrl' => route('home').'#register',
        ]);
    }
}
