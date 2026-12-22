<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForScheduledCompanies;
use App\Jobs\GenerateDailyInsightForCompany;
use App\Models\Company;
use App\Services\Insights\DailyInsightGenerator;
use Illuminate\Console\Command;

class GenerateDailyInsights extends Command
{
    use RunsForScheduledCompanies;

    protected $signature = 'insights:generate {company? : Company ID or slug; all companies when omitted} {--sync : Generate inline instead of dispatching a queued job per company}';

    protected $description = 'Compute and store each company\'s daily "Did you know?" insight.';

    public function handle(DailyInsightGenerator $generator): int
    {
        return $this->runForScheduledCompanies(GenerateDailyInsightForCompany::class, function (Company $company) use ($generator): void {
            $insight = $generator->generate($company, $company->currentDateTime());

            $this->line($insight === null
                ? sprintf('%s — no insight today.', $company->slug)
                : sprintf('%s — %s (%s).', $company->slug, $insight->headline, $insight->source->value));
        });
    }
}
