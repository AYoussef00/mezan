<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Services\Zatca\ZatcaRegulatoryPhaseWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Platform-side tools for the ZATCA regulatory phase. A platform correction
 * only ever creates a pending record that a tenant manager must verify.
 */
class ZatcaRegulatoryPhaseCommand extends Command
{
    protected $signature = 'zatca:regulatory-phase
        {action : submit | retry-notification}
        {company : Company id}
        {--operator= : Email of the platform owner submitting the correction}
        {--phase= : unknown | phase_1 | phase_2}
        {--enforcement-date= : Phase 2 enforcement date (Y-m-d)}
        {--wave= : Phase 2 wave}
        {--notification-date= : ZATCA notification date (Y-m-d)}
        {--notification-reference= : ZATCA notification reference}
        {--voluntary-date= : Voluntary Phase 2 effective date (Y-m-d)}
        {--source= : official_zatca_notification | official_document | documented_administrative_verification}
        {--notes= : Verification notes}
        {--reason= : Why the platform is correcting this record}
        {--evidence=* : Path to an evidence file (PDF, PNG or JPG)}
        {--confirm-historical : Acknowledge the change affects documents already issued}
        {--record= : Record id, for retry-notification}';

    protected $description = 'Submit a platform correction of a company\'s ZATCA regulatory phase, or retry an owner notification';

    public function handle(ZatcaRegulatoryPhaseWorkflow $workflow): int
    {
        $company = Company::query()->find((int) $this->argument('company'));
        if ($company === null) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'submit' => $this->submit($workflow, $company),
            'retry-notification' => $this->retry($workflow, $company),
            default => $this->unknownAction(),
        };
    }

    private function submit(ZatcaRegulatoryPhaseWorkflow $workflow, Company $company): int
    {
        $operator = User::query()->where('email', (string) $this->option('operator'))->first();
        if ($operator === null || ! $operator->isPlatformOwner()) {
            $this->error('A platform owner must be named with --operator.');

            return self::FAILURE;
        }

        $files = [];
        foreach ((array) $this->option('evidence') as $path) {
            if (! is_file($path)) {
                $this->error("Evidence file not found: {$path}");

                return self::FAILURE;
            }
            $files[] = new UploadedFile($path, basename($path), null, null, true);
        }

        $voluntaryDate = $this->option('voluntary-date');

        try {
            $record = $workflow->submitFromPlatform($company, $operator, [
                'regulatory_phase' => $this->option('phase'),
                'phase_2_enforcement_date' => $this->option('enforcement-date'),
                'phase_2_wave' => $this->option('wave'),
                'phase_2_notification_date' => $this->option('notification-date'),
                'phase_2_notification_reference' => $this->option('notification-reference'),
                'voluntary_phase_2_enabled' => filled($voluntaryDate),
                'voluntary_phase_2_effective_date' => $voluntaryDate,
                'phase_verification_source' => $this->option('source'),
                'verification_notes' => $this->option('notes'),
                'confirm_historical' => (bool) $this->option('confirm-historical'),
            ], $files, (string) $this->option('reason'));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        } catch (AuthorizationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Version {$record->version} submitted. It applies only after a company manager verifies it.");

        return self::SUCCESS;
    }

    private function retry(ZatcaRegulatoryPhaseWorkflow $workflow, Company $company): int
    {
        $record = ZatcaRegulatoryPhaseRecord::query()
            ->where('company_id', $company->id)
            ->find((int) $this->option('record'));

        if ($record === null) {
            $this->error('Record not found for this company.');

            return self::FAILURE;
        }

        if (! $workflow->retryExceptionNotification($record)) {
            $this->error('Nothing sent: the record has no failed exception notification, or sending failed again.');

            return self::FAILURE;
        }

        $this->info('Owners notified.');

        return self::SUCCESS;
    }

    private function unknownAction(): int
    {
        $this->error('Unknown action. Use submit or retry-notification.');

        return self::FAILURE;
    }
}
