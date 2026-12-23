<?php

namespace App\Notifications\Zatca;

use App\Models\Company;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Support\Http\CanonicalUrl;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells every Owner that a high-impact regulatory phase correction was
 * approved by one person alone. Sent inline, not queued, so the outcome can be
 * recorded on the record itself.
 */
class ZatcaRegulatoryExceptionNotification extends Notification
{
    public function __construct(
        public Company $company,
        public ZatcaRegulatoryPhaseRecord $record,
        public string $approverName,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('ZATCA regulatory phase changed by a single approver'))
            ->greeting(__('A regulatory phase correction was approved without a second approver'))
            ->line(__(':name changed the ZATCA regulatory phase of :company to version :version (:phase) under the single-person exception.', [
                'name' => $this->approverName,
                'company' => $this->company->name,
                'version' => $this->record->version,
                'phase' => $this->record->regulatory_phase->label(),
            ]))
            ->line(__('If you did not expect this change, review the regulatory phase history and its evidence now.'))
            ->action(__('Review regulatory phase'), CanonicalUrl::route('zatca.regulatory', $this->company));
    }
}
