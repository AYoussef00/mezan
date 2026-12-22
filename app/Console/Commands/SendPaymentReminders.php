<?php

namespace App\Console\Commands;

use App\Actions\Sales\SendInvoiceReminder;
use App\Console\Concerns\RunsForScheduledCompanies;
use App\Jobs\SendPaymentRemindersForCompany;
use App\Models\Company;
use App\Services\Reminders\DueReminderResolver;
use Illuminate\Console\Command;

class SendPaymentReminders extends Command
{
    use RunsForScheduledCompanies;

    protected $signature = 'reminders:send {company? : Company ID or slug; all companies when omitted} {--sync : Send inline instead of dispatching a queued job per company}';

    protected $description = 'Email automated payment reminders for invoices whose due date has reached a reminder tier.';

    public function handle(DueReminderResolver $resolver, SendInvoiceReminder $sender): int
    {
        return $this->runForScheduledCompanies(SendPaymentRemindersForCompany::class, function (Company $company) use ($resolver, $sender): void {
            $sent = (new SendPaymentRemindersForCompany($company->id))->sendDue($company, $resolver, $sender);

            $this->line(sprintf('%s — sent %d reminder(s).', $company->slug, $sent));
        });
    }
}
