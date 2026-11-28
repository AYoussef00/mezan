<?php

namespace App\Http\Controllers;

use App\Http\Responses\Concerns\RedirectsToCurrentCompany;
use App\Support\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

class HomeController extends Controller
{
    use RedirectsToCurrentCompany;

    public function __invoke(Request $request): RedirectResponse|View
    {
        if (! $request->user()) {
            // First visit: open the marketing page in Arabic (Saudi-facing product).
            if ($request->query(Locales::QUERY) === null && ! $request->cookies->has(Locales::COOKIE)) {
                return redirect()->route('home', [Locales::QUERY => 'ar']);
            }

            return view('marketing.home');
        }

        return redirect($this->redirectPathForCurrentCompany($request, Fortify::redirects('login')));
    }
}
