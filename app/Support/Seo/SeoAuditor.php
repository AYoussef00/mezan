<?php

namespace App\Support\Seo;

use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Support\Http\CanonicalUrl;
use App\Support\Locales;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Scores the public marketing pages for search readiness and builds
 * a Google-style result preview from the live title, URL, and description.
 */
final class SeoAuditor
{
    public const CACHE_KEY = 'site-analysis.seo-audit';

    /**
     * @return array{
     *     score: int,
     *     grade: string,
     *     passed: int,
     *     failed: int,
     *     warnings: int,
     *     checks: list<array{status: string, message: string, page: string|null}>,
     *     improvements: list<string>,
     *     pages: array<string, array{slug: string, title: string, description: string, url: string, display_url: string}>
     * }
     */
    public function audit(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        /** @var array<string, mixed> $result */
        $result = Cache::remember(self::CACHE_KEY, now()->addMinutes(10), fn (): array => $this->run());

        return $result;
    }

    /**
     * @return array{
     *     score: int,
     *     grade: string,
     *     passed: int,
     *     failed: int,
     *     warnings: int,
     *     checks: list<array{status: string, message: string, page: string|null}>,
     *     improvements: list<string>,
     *     pages: array<string, array{slug: string, title: string, description: string, url: string, display_url: string}>
     * }
     */
    private function run(): array
    {
        $checks = [];
        $pages = [];
        $previousLocale = app()->getLocale();

        Locales::apply('ar');

        try {
            foreach (MarketingPageCatalog::all() as $page) {
                $slug = (string) $page['slug'];
                $html = $this->renderPage($page);
                $parsed = $html === null ? null : $this->parseHtml($html);

                $title = $parsed['title'] ?? (string) $page['title'];
                $description = $parsed['description'] ?? (string) $page['description'];
                $url = $parsed['canonical'] ?? MarketingPageCatalog::canonicalUrl($page);

                $pages[$slug] = [
                    'slug' => $slug,
                    'title' => $title,
                    'description' => $description,
                    'url' => $url,
                    'display_url' => $this->displayUrl($url),
                ];

                $checks = [...$checks, ...$this->pageChecks($slug, $parsed)];
            }

            $checks = [...$checks, ...$this->siteChecks()];
        } finally {
            Locales::apply($previousLocale);
        }

        $earned = 0.0;
        $possible = 0.0;
        $passed = 0;
        $failed = 0;
        $warnings = 0;
        $improvements = [];

        foreach ($checks as $check) {
            $weight = $check['weight'];
            $possible += $weight;

            if ($check['status'] === 'pass') {
                $earned += $weight;
                $passed++;
            } elseif ($check['status'] === 'warn') {
                $earned += $weight / 2;
                $warnings++;
                $improvements[] = $check['message'];
            } else {
                $failed++;
                $improvements[] = $check['message'];
            }
        }

        $score = $possible > 0 ? (int) round(($earned / $possible) * 100) : 0;

        return [
            'score' => $score,
            'grade' => $this->grade($score),
            'passed' => $passed,
            'failed' => $failed,
            'warnings' => $warnings,
            'checks' => array_map(fn (array $check): array => [
                'status' => $check['status'],
                'message' => $check['message'],
                'page' => $check['page'],
            ], $checks),
            'improvements' => $improvements,
            'pages' => $pages,
        ];
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private function renderPage(array $page): ?string
    {
        try {
            if (($page['slug'] ?? '') === 'home') {
                return view('marketing.home')->render();
            }

            $slug = (string) $page['slug'];

            return view('marketing.pages.'.$slug, [
                'seo' => $page,
                'canonical' => MarketingPageCatalog::canonicalUrl($page),
                'registerUrl' => route('home').'#register',
            ])->render();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{title: string, description: string, canonical: string, h1: int, og: bool, jsonld: bool, robots: string, lang: string, missing_alt: int}|null
     */
    private function parseHtml(string $html): ?array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $title = trim((string) $xpath->evaluate('string(//title)'));
        $description = trim((string) $xpath->evaluate('string(//meta[@name="description"]/@content)'));
        $canonical = trim((string) $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
        $robots = trim((string) $xpath->evaluate('string(//meta[@name="robots"]/@content)'));
        $lang = trim((string) $xpath->evaluate('string(/html/@lang)'));
        $h1 = $xpath->query('//h1')?->length ?? 0;
        $ogTitle = trim((string) $xpath->evaluate('string(//meta[@property="og:title"]/@content)'));
        $ogDescription = trim((string) $xpath->evaluate('string(//meta[@property="og:description"]/@content)'));
        $ogImage = trim((string) $xpath->evaluate('string(//meta[@property="og:image"]/@content)'));
        $jsonld = ($xpath->query('//script[@type="application/ld+json"]')?->length ?? 0) > 0;
        $missingAlt = 0;

        foreach ($xpath->query('//img') ?: [] as $img) {
            $alt = trim((string) $img->attributes?->getNamedItem('alt')?->nodeValue);
            if ($alt === '') {
                $missingAlt++;
            }
        }

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'h1' => $h1,
            'og' => $ogTitle !== '' && $ogDescription !== '' && $ogImage !== '',
            'jsonld' => $jsonld,
            'robots' => $robots,
            'lang' => $lang,
            'missing_alt' => $missingAlt,
        ];
    }

    /**
     * @param  array{title: string, description: string, canonical: string, h1: int, og: bool, jsonld: bool, robots: string, lang: string, missing_alt: int}|null  $parsed
     * @return list<array{status: string, message: string, page: string|null, weight: float}>
     */
    private function pageChecks(string $slug, ?array $parsed): array
    {
        if ($parsed === null) {
            return [[
                'status' => 'fail',
                'message' => __(':page could not be analyzed.', ['page' => $slug]),
                'page' => $slug,
                'weight' => 10,
            ]];
        }

        $titleLength = mb_strlen($parsed['title']);
        $descriptionLength = mb_strlen($parsed['description']);

        return [
            $this->check(
                $parsed['title'] !== '' && $titleLength >= 15 && $titleLength <= 70,
                $parsed['title'] !== '' && ($titleLength < 15 || $titleLength > 70),
                __('Title length should be between 15 and 70 characters on :page.', ['page' => $slug]),
                __('Title is ready on :page.', ['page' => $slug]),
                $slug,
                8,
            ),
            $this->check(
                $parsed['description'] !== '' && $descriptionLength >= 50 && $descriptionLength <= 160,
                $parsed['description'] !== '' && ($descriptionLength < 50 || $descriptionLength > 160),
                __('Meta description length should be between 50 and 160 characters on :page.', ['page' => $slug]),
                __('Meta description is ready on :page.', ['page' => $slug]),
                $slug,
                8,
            ),
            $this->check(
                $parsed['h1'] === 1,
                false,
                __(':page is missing a unique H1.', ['page' => $slug]),
                __(':page has a single H1.', ['page' => $slug]),
                $slug,
                6,
            ),
            $this->check(
                $parsed['canonical'] !== '',
                false,
                __(':page is missing a canonical URL.', ['page' => $slug]),
                __(':page has a canonical URL.', ['page' => $slug]),
                $slug,
                5,
            ),
            $this->check(
                $parsed['og'],
                false,
                __(':page is missing Open Graph tags.', ['page' => $slug]),
                __(':page has Open Graph tags.', ['page' => $slug]),
                $slug,
                4,
            ),
            $this->check(
                $parsed['jsonld'],
                false,
                __(':page is missing structured data.', ['page' => $slug]),
                __(':page has structured data.', ['page' => $slug]),
                $slug,
                4,
            ),
            $this->check(
                $parsed['lang'] !== '',
                false,
                __('HTML language is missing on :page.', ['page' => $slug]),
                __('HTML language is set on :page.', ['page' => $slug]),
                $slug,
                3,
            ),
            $this->check(
                str_contains(strtolower($parsed['robots']), 'index'),
                $parsed['robots'] === '',
                __(':page is not marked for indexing.', ['page' => $slug]),
                __(':page is marked for indexing.', ['page' => $slug]),
                $slug,
                3,
            ),
            $this->check(
                $parsed['missing_alt'] === 0,
                $parsed['missing_alt'] > 0,
                __(':page has images without alt text.', ['page' => $slug]),
                __(':page images include alt text.', ['page' => $slug]),
                $slug,
                3,
            ),
        ];
    }

    /**
     * @return list<array{status: string, message: string, page: string|null, weight: float}>
     */
    private function siteChecks(): array
    {
        $robots = '';
        $sitemap = '';

        try {
            $robots = app(RobotsController::class)()->getContent() ?: '';
            $sitemap = app(SitemapController::class)()->getContent() ?: '';
        } catch (Throwable) {
            // Fall through to failed site checks.
        }

        $checks = [
            $this->check(
                str_contains($robots, 'Sitemap: '.CanonicalUrl::route('sitemap')),
                false,
                __('robots.txt does not advertise the sitemap.'),
                __('robots.txt advertises the sitemap.'),
                null,
                6,
            ),
        ];

        foreach (MarketingPageCatalog::all() as $page) {
            $url = MarketingPageCatalog::canonicalUrl($page);
            $slug = (string) $page['slug'];
            $path = (string) $page['path'];

            $checks[] = $this->check(
                str_contains($sitemap, '<loc>'.$url.'</loc>'),
                false,
                __('The sitemap is missing :page.', ['page' => $slug]),
                __('The sitemap includes :page.', ['page' => $slug]),
                $slug,
                2,
            );

            if ($path !== '/') {
                $checks[] = $this->check(
                    str_contains($robots, 'Allow: '.$path),
                    false,
                    __('robots.txt does not allow :page.', ['page' => $slug]),
                    __('robots.txt allows :page.', ['page' => $slug]),
                    $slug,
                    1,
                );
            }
        }

        return $checks;
    }

    /**
     * @return array{status: string, message: string, page: string|null, weight: float}
     */
    private function check(bool $pass, bool $warn, string $failMessage, string $passMessage, ?string $page, float $weight): array
    {
        if ($pass && ! $warn) {
            return [
                'status' => 'pass',
                'message' => $passMessage,
                'page' => $page,
                'weight' => $weight,
            ];
        }

        return [
            'status' => $warn ? 'warn' : 'fail',
            'message' => $failMessage,
            'page' => $page,
            'weight' => $weight,
        ];
    }

    private function grade(int $score): string
    {
        return match (true) {
            $score >= 90 => 'excellent',
            $score >= 75 => 'good',
            $score >= 60 => 'fair',
            default => 'weak',
        };
    }

    private function displayUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST) ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        if ($path === '') {
            return (string) $host;
        }

        return $host.' › '.str_replace('/', ' › ', $path);
    }
}
