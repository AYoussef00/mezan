<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForScheduledCompanies;
use App\Jobs\GenerateDepreciationForCompany;
use App\Models\Company;
use App\Services\Assets\DepreciationGenerator;
use Illuminate\Console\Command;

class GenerateDepreciationEntries extends Command
{
    use RunsForScheduledCompanies;

    protected $signature = 'depreciation:generate {company? : Company ID or slug; all companies when omitted} {--sync : Generate inline instead of dispatching a queued job per company}';

    protected $description = 'Generate Draft monthly book-depreciation journal entries for assets with auto-depreciation enabled.';

    public function handle(DepreciationGenerator $generator): int
    {
        return $this->runForScheduledCompanies(GenerateDepreciationForCompany::class, function (Company $company) use ($generator): void {
            $today = $company->currentDateTime()->startOfDay();

            $count = $generator->generateDue($company, $today)->count();

            $this->line(sprintf('%s — generated %d draft(s).', $company->slug, $count));
        });
    }
}
