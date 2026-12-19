<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCompanyArgument;
use App\Models\Company;
use App\Services\Migration\ContactLinkBackfiller;
use Illuminate\Console\Command;

class BackfillContactLinksCommand extends Command
{
    use ResolvesCompanyArgument;

    protected $signature = 'migration:backfill-contact-links {company? : Company ID or slug; all companies when omitted}';

    protected $description = 'Report missing AR/AP contact links without rewriting historical journal lines.';

    public function __construct(private ContactLinkBackfiller $backfiller)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $arg = $this->argument('company');

        $companies = $arg !== null
            ? $this->whereCompanyArgument(Company::query()->withoutGlobalScopes(), $arg)->get()
            : Company::query()->withoutGlobalScopes()->orderBy('id')->get();

        if ($companies->isEmpty()) {
            $this->error('No matching company.');

            return self::FAILURE;
        }

        foreach ($companies as $company) {
            $result = $this->backfiller->backfill($company->id);

            $this->line(sprintf('Company %s — left %d journal line(s) with missing contact links unchanged.', $company->slug, $result['skipped']));
        }

        return self::SUCCESS;
    }
}
