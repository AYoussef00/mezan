<?php

namespace App\Notifications\Marketing;

use App\Models\InterestRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CampaignLeadReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public InterestRequest $lead) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lead = $this->lead;
        $campaign = __("campaigns.{$lead->source}.admin_name");
        $attribution = $lead->attribution ?? [];
        $origin = collect([$attribution['utm_source'] ?? null, $attribution['utm_campaign'] ?? null])->filter()->implode(' / ');

        return (new MailMessage)
            ->subject(__('campaigns.mail.subject', ['campaign' => $campaign, 'company' => $lead->company_name]))
            ->greeting(__('campaigns.mail.greeting'))
            ->line(__('campaigns.mail.campaign').': '.$campaign)
            ->line(__('campaigns.mail.name').': '.$lead->name)
            ->line(__('campaigns.mail.company').': '.$lead->company_name)
            ->line(__('campaigns.mail.phone').': '.$lead->phone)
            ->line(__('campaigns.mail.email').': '.$lead->email)
            ->line(__('campaigns.mail.details').': '.($lead->summary() ?: '—'))
            ->line(__('campaigns.mail.origin').': '.($origin ?: (isset($attribution['gclid']) ? 'Google Ads' : '—')))
            ->action(__('campaigns.mail.open'), route('admin.requests', ['source' => $lead->source]));
    }
}
