<?php

namespace App\Http\Controllers\Marketing;

use App\Enums\InterestRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCampaignLead;
use App\Models\InterestRequest;
use App\Models\User;
use App\Notifications\Marketing\CampaignLeadReceived;
use App\Services\Zatca\TlvQrEncoder;
use App\Support\InterestRequestsTable;
use App\Support\Legal\LegalDocuments;
use App\Support\Locales;
use App\Support\Marketing\CampaignCatalog;
use App\Support\Marketing\CampaignContent;
use App\Support\SiteSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use TCPDF2DBarcode;
use Throwable;

class CampaignController extends Controller
{
    /**
     * Below this many milliseconds between page load and submit, the form was
     * filled by a script rather than a person.
     */
    private const MIN_FILL_MS = 2500;

    public function show(string $campaign, LegalDocuments $legal): View
    {
        abort_unless(CampaignCatalog::exists($campaign), 404);

        $locale = app()->getLocale();
        $localeQuery = [Locales::QUERY => $locale];

        return view("marketing.campaigns.{$campaign}", [
            'campaign' => $campaign,
            'seo' => [
                'title' => __("campaigns.{$campaign}.seo_title"),
                'description' => __("campaigns.{$campaign}.seo_description"),
                'robots' => 'noindex,follow',
            ],
            'canonical' => route('campaigns.show', $campaign),
            'offer' => CampaignContent::offer($locale),
            'rating' => CampaignContent::rating(),
            'stats' => CampaignContent::stats($locale),
            'testimonials' => CampaignContent::testimonials($locale),
            'activities' => CampaignCatalog::labels($campaign, 'activities', CampaignCatalog::activities($campaign)),
            'sizes' => CampaignCatalog::labels($campaign, 'sizes', CampaignCatalog::sizes($campaign)),
            'statuses' => CampaignCatalog::labels($campaign, 'business_statuses', CampaignCatalog::BUSINESS_STATUSES),
            'termsUrl' => $legal->url('terms'),
            'privacyUrl' => $legal->url('privacy'),
            'trialUrl' => SiteSettings::registrationsEnabled() && Route::has('register') ? route('register', $localeQuery) : null,
            'demoQr' => $this->demoQr($campaign, $locale),
        ]);
    }

    /**
     * A real, scannable ZATCA QR for the sample receipt in the product demo.
     */
    private function demoQr(string $campaign, string $locale): ?string
    {
        if (! class_exists(TCPDF2DBarcode::class)) {
            return null;
        }

        return Cache::rememberForever("campaigns.{$campaign}.demo_qr.{$locale}", function () use ($campaign) {
            $payload = app(TlvQrEncoder::class)->encode([
                'seller_name' => __("campaigns.{$campaign}.demo.receipt.store"),
                'vat_number' => '300000000000003',
                'timestamp' => '2026-12-22T06:05:00Z',
                'invoice_total' => '32.00',
                'vat_total' => '4.17',
            ]);

            $svg = (new TCPDF2DBarcode($payload, 'QRCODE,M'))->getBarcodeSVGcode(3, 3, '#0a0e24');

            return preg_replace('/^<\?xml[^>]*>\s*(<!DOCTYPE[^>]*>\s*)?/', '', $svg);
        });
    }

    public function store(StoreCampaignLead $request, string $campaign): JsonResponse
    {
        abort_unless(CampaignCatalog::exists($campaign), 404);

        $accepted = response()->json(['message' => __('campaigns.form.success_title')], 201);

        if (filled($request->input('website')) || (int) $request->input('elapsed_ms', 0) < self::MIN_FILL_MS) {
            return $accepted;
        }

        $data = $request->validated();

        try {
            InterestRequestsTable::ensureExists();

            $lead = InterestRequest::query()->create([
                'name' => trim($data['first_name']).' '.trim($data['last_name']),
                'company_name' => trim($data['company']),
                'phone' => CampaignCatalog::e164($data['phone_country'], $data['phone']),
                'email' => mb_strtolower(trim($data['email'])),
                'activity' => $data['activity'],
                'details' => [
                    'first_name' => trim($data['first_name']),
                    'last_name' => trim($data['last_name']),
                    'business_status' => $data['business_status'],
                    'size' => $data['size'],
                    'locale' => app()->getLocale(),
                ],
                'attribution' => $request->attribution() ?: null,
                'status' => InterestRequestStatus::New,
                'source' => $campaign,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => __('campaigns.form.errors.generic')], 503);
        }

        $this->notifySales($lead);

        return $accepted;
    }

    private function notifySales(InterestRequest $lead): void
    {
        try {
            $admins = User::query()->where('site_admin', true)->whereNull('disabled_at')->get();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new CampaignLeadReceived($lead));
            }

            $extra = collect(explode(',', (string) config('marketing.leads_notify')))
                ->map(fn (string $email) => trim($email))
                ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
                ->reject(fn (string $email) => $admins->contains('email', $email));

            foreach ($extra as $email) {
                Notification::route('mail', $email)->notify(new CampaignLeadReceived($lead));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
