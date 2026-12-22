<?php

namespace App\Console\Concerns;

use App\Models\Company;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;

trait RunsForScheduledCompanies
{
    use ResolvesCompanyArgument;

    /**
     * @param  class-string<ShouldQueue>  $job
     * @param  Closure(Company): void  $runInline
     */
    protected function runForScheduledCompanies(string $job, Closure $runInline): int
    {
        // Keep the soft-delete scope: jobs can't load deleted companies.
        $query = Company::query();
        $arg = $this->argument('company');
        if ($arg !== null) {
            $this->whereCompanyArgument($query, $arg);
        } else {
            // Don't extend a running schedule to newly created tenants.
            $query->where('id', '<=', Company::query()->max('id') ?? 0);
        }

        $sync = $this->option('sync');
        if (! $sync) {
            $query->select(['id', 'slug']);
        }

        $matched = false;
        foreach ($query->lazyById(250) as $company) {
            $matched = true;
            if ($sync) {
                $runInline($company);
            } else {
                dispatch(new $job($company->id));
                $this->line(sprintf('%s — queued.', $company->slug));
            }
        }

        if (! $matched) {
            $this->error('No matching company.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
