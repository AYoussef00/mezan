<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Pos\PosAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;

/**
 * The installable cashier app: its shell page, web manifest and service
 * worker. The worker is served under /{company}/pos/ so its scope covers the
 * terminal and nothing else in the product.
 */
class PosTerminalController extends Controller
{
    public function show(Request $request, Company $company): View
    {
        abort_unless(PosAccess::sells($request->user(), $company), 403);

        return view('pos.terminal', [
            'company' => $company,
            'config' => [
                'company' => $company->slug,
                'locale' => app()->getLocale(),
                'base' => url($company->slug.'/pos'),
                'home' => route('dashboard', $company),
                'login' => route('login'),
                'isManager' => PosAccess::manages($request->user(), $company),
            ],
        ]);
    }

    public function manifest(Company $company): Response
    {
        $manifest = [
            'name' => __('pos.app_name').' · '.$company->brandDisplayName(),
            'short_name' => __('pos.app_short'),
            'start_url' => url($company->slug.'/pos/terminal'),
            'scope' => url($company->slug.'/pos/'),
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#0f172a',
            'theme_color' => '#0f766e',
            'dir' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
            'lang' => app()->getLocale(),
            'icons' => [
                ['src' => asset('apple-touch-icon.png'), 'sizes' => '180x180', 'type' => 'image/png'],
                ['src' => asset('favicon-96x96.png'), 'sizes' => '96x96', 'type' => 'image/png'],
            ],
        ];

        return response(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/manifest+json',
        ]);
    }

    /**
     * The worker precaches the terminal shell and its built assets. The
     * version changes with every build, which retires the old cache.
     */
    public function worker(Company $company): Response
    {
        $assets = [];
        foreach (['resources/js/pos/app.js', 'resources/css/pos.css'] as $entry) {
            try {
                $assets[] = Vite::asset($entry);
            } catch (\Throwable) {
            }
        }

        $manifestPath = public_path('build/manifest.json');
        $version = is_file($manifestPath) ? substr(md5_file($manifestPath), 0, 12) : 'dev';

        $script = view('pos.worker', [
            'version' => $version,
            'shell' => url($company->slug.'/pos/terminal'),
            'scope' => '/'.$company->slug.'/pos/',
            'assets' => $assets,
        ])->render();

        return response($script, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'Service-Worker-Allowed' => '/'.$company->slug.'/pos/',
        ]);
    }
}
