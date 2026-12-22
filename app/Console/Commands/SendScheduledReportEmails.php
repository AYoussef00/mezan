<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForScheduledCompanies;
use App\Jobs\SendScheduledReportEmailsForCompany;
use App\Models\Company;
use App\Services\Recurring\NextRunDateCalculator;
use Illuminate\Console\Command;

class SendScheduledReportEmails extends Command
{
    use RunsForScheduledCompanies;

    protected $signature = 'reports:send-scheduled {company? : Company ID or slug; all companies when omitted} {--sync : Send inline instead of dispatching a queued job per company}';

    protected $description = 'Email memorized reports whose schedule\'s next run date has arrived.';

    public function handle(NextRunDateCalculator $calculator): int
    {
        return $this->runForScheduledCompanies(SendScheduledReportEmailsForCompany::class, function (Company $company) use ($calculator): void {
            $sent = (new SendScheduledReportEmailsForCompany($company->id))->sendDue($company, $calculator);

            $this->line(sprintf('%s — sent %d report email(s).', $company->slug, $sent));
        });
    }
}
