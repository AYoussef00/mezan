<?php

namespace App\Services\Zatca;

use App\Enums\AuditAction;
use App\Enums\ZatcaEvidenceType;
use App\Enums\ZatcaRegulatoryPermission;
use App\Enums\ZatcaRegulatoryPhase;
use App\Enums\ZatcaRegulatoryRecordStatus;
use App\Models\Company;
use App\Models\User;
use App\Models\ZatcaRegulatoryEvidenceFile;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Notifications\Zatca\ZatcaRegulatoryExceptionNotification;
use App\Services\Audit\AccountingAuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Throwable;

/**
 * Records, verifies and rejects versions of a company's ZATCA regulatory
 * phase. Nothing here touches Fatoora credentials, the ICV/PIH chain or any
 * issued document: the phase is recorded, not yet acted on.
 */
class ZatcaRegulatoryPhaseWorkflow
{
    public const MIN_EXCEPTION_REASON = 50;

    public const STEP_UP_MAX_ATTEMPTS = 5;

    public const STEP_UP_DECAY_SECONDS = 900;

    public const MIN_CHANGE_REASON = 20;

    public function __construct(
        private readonly AccountingAuditRecorder $audit,
        private readonly ZatcaRegulatoryEvidenceStore $store,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $files
     */
    public function submit(Company $company, User $actor, array $input, array $files): ZatcaRegulatoryPhaseRecord
    {
        ZatcaRegulatoryAccess::authorize($actor, $company, ZatcaRegulatoryPermission::Manage);

        return DB::transaction(function () use ($company, $actor, $input, $files) {
            $this->lockCompany($company);

            return $this->createPending($company, $input, $files, $actor->id, ZatcaRegulatoryPhaseRecord::VIA_TENANT);
        });
    }

    public function verify(ZatcaRegulatoryPhaseRecord $record, User $actor): ZatcaRegulatoryPhaseRecord
    {
        $company = $this->companyOf($record);
        ZatcaRegulatoryAccess::authorize($actor, $company, ZatcaRegulatoryPermission::Manage);

        return DB::transaction(function () use ($company, $record, $actor) {
            $this->lockCompany($company);
            $locked = $this->lockPending($record);

            if ($this->needsSecondApprover($locked) && (int) $locked->submitted_by === (int) $actor->id) {
                throw ValidationException::withMessages([
                    'record' => __('This change must be verified by a different authorized person.'),
                ]);
            }

            $this->assertEvidence($locked);

            return $this->markVerified($company, $locked, $actor->id);
        });
    }

    public function reject(ZatcaRegulatoryPhaseRecord $record, User $actor, string $reason): ZatcaRegulatoryPhaseRecord
    {
        $company = $this->companyOf($record);
        ZatcaRegulatoryAccess::authorize($actor, $company, ZatcaRegulatoryPermission::Manage);

        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['rejection_reason' => __('Explain why this record is rejected.')]);
        }

        return DB::transaction(function () use ($company, $record, $actor, $reason) {
            $this->lockCompany($company);
            $locked = $this->lockPending($record);

            $locked->forceFill([
                'status' => ZatcaRegulatoryRecordStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseRejected, $locked, [
                'version' => $locked->version,
                'reason' => $reason,
            ]);

            return $locked;
        });
    }

    /**
     * A high-impact correction approved by the only person able to manage the
     * phase. Needs fresh authentication, a detailed reason, new evidence and
     * explicit confirmation; every Owner is told afterwards.
     *
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $files
     */
    public function correctAsSingleApprover(
        Company $company,
        User $actor,
        array $input,
        array $files,
        string $password,
        ?string $twoFactorCode,
        bool $confirmed,
    ): ZatcaRegulatoryPhaseRecord {
        ZatcaRegulatoryAccess::authorize($actor, $company, ZatcaRegulatoryPermission::Manage);

        $reason = trim((string) ($input['exception_reason'] ?? ''));
        $errors = [];
        if (! $confirmed) {
            $errors['exception_confirmed'] = __('Confirm that you are making this change without a second approver.');
        }
        if (mb_strlen($reason) < self::MIN_EXCEPTION_REASON) {
            $errors['exception_reason'] = __('Explain in detail (at least :min characters) why no second approver is available.', ['min' => self::MIN_EXCEPTION_REASON]);
        }
        if ($files === []) {
            $errors['evidence'] = __('Attach new evidence for this change.');
        }
        if (ZatcaEvidenceType::tryFrom((string) ($input['phase_verification_source'] ?? ''))?->requiresFile() === false) {
            $errors['phase_verification_source'] = __('An administrative verification always needs a second approver.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Eligibility first, so the password and code are only ever checked
        // for someone actually entitled to use the exception. Re-checked
        // under the company lock below.
        $this->assertSoleManager($company, $actor);

        $method = $this->stepUp($company, $actor, $password, $twoFactorCode);

        $record = DB::transaction(function () use ($company, $actor, $input, $files, $reason, $method) {
            $this->lockCompany($company);
            $this->assertSoleManager($company, $actor);

            foreach ($files as $file) {
                $sha = hash_file('sha256', $file->getRealPath());
                if (ZatcaRegulatoryEvidenceFile::query()->where('company_id', $company->id)->where('sha256', $sha)->exists()) {
                    throw ValidationException::withMessages(['evidence' => __('The single-person exception needs evidence not already on file.')]);
                }
            }

            $record = $this->createPending($company, $input, $files, $actor->id, ZatcaRegulatoryPhaseRecord::VIA_TENANT);

            if (! $record->isHighImpact()) {
                throw ValidationException::withMessages([
                    'record' => __('This change does not need the single-person exception. Submit it normally.'),
                ]);
            }

            if (! $record->phase_verification_source->requiresFile()) {
                throw ValidationException::withMessages([
                    'phase_verification_source' => __('An administrative verification always needs a second approver.'),
                ]);
            }

            $this->assertEvidence($record);
            $this->assertSoleManager($company, $actor);

            return $this->markVerified($company, $record, $actor->id, [
                'single_person_exception' => true,
                'exception_reason' => $reason,
                'step_up_method' => $method,
            ]);
        });

        $this->notifyOwners($company, $record, $actor->name);

        return $record->refresh();
    }

    /**
     * Platform-initiated correction. The record stays pending until a tenant
     * manager verifies it; the platform can never verify on its own.
     *
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $files
     */
    public function submitFromPlatform(Company $company, User $operator, array $input, array $files, string $reason): ZatcaRegulatoryPhaseRecord
    {
        if (! $operator->isPlatformOwner() || $company->trashed()) {
            throw new AuthorizationException(__('Only the platform owner can submit a platform correction.'));
        }

        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_CHANGE_REASON || $files === []) {
            throw ValidationException::withMessages([
                'record' => __('A platform correction needs a detailed reason and supporting evidence.'),
            ]);
        }

        return DB::transaction(function () use ($company, $operator, $input, $files, $reason) {
            $this->lockCompany($company);
            $record = $this->createPending($company, [...$input, 'change_reason' => $reason], $files, $operator->id, ZatcaRegulatoryPhaseRecord::VIA_PLATFORM);

            $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhasePlatformCorrection, $record, [
                'version' => $record->version,
                'operator_user_id' => $operator->id,
                'operator_email' => $operator->email,
                'reason' => $reason,
            ]);

            return $record;
        });
    }

    /**
     * Retry the Owner notification for a single-approver exception whose
     * earlier attempt failed.
     */
    public function retryExceptionNotification(ZatcaRegulatoryPhaseRecord $record): bool
    {
        if (! $record->single_person_exception || $record->exception_notification_status === 'sent') {
            return false;
        }

        $approver = User::query()->find($record->verified_by);
        $this->notifyOwners($this->companyOf($record), $record, $approver?->name ?? '#'.$record->verified_by);

        return $record->refresh()->exception_notification_status === 'sent';
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $files
     */
    private function createPending(Company $company, array $input, array $files, int $submittedBy, string $via): ZatcaRegulatoryPhaseRecord
    {
        $profile = ZatcaRegulatoryProfile::for($company);

        if ($profile->pending() !== null) {
            throw ValidationException::withMessages([
                'record' => __('Another regulatory phase change is waiting for verification. Verify or reject it first.'),
            ]);
        }

        $previous = $profile->current();
        $data = $this->validated($company, $input, $previous);
        $source = ZatcaEvidenceType::from($data['phase_verification_source']);

        if ($source->requiresFile() && $files === []) {
            throw ValidationException::withMessages(['evidence' => __('Attach the document this phase is based on.')]);
        }

        $version = (int) ZatcaRegulatoryPhaseRecord::query()->where('company_id', $company->id)->max('version') + 1;

        $record = new ZatcaRegulatoryPhaseRecord;
        $record->forceFill([
            ...$data,
            'company_id' => $company->id,
            'version' => $version,
            'supersedes_id' => $previous?->id,
            'status' => ZatcaRegulatoryRecordStatus::Pending,
            'submitted_via' => $via,
            'submitted_by' => $submittedBy,
            'submitted_at' => now(),
        ])->save();

        $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseSubmitted, $record, [
            'version' => $version,
            'submitted_via' => $via,
            'regulatory_phase' => $record->regulatory_phase->value,
            'phase_2_enforcement_date' => $record->phase_2_enforcement_date?->toDateString(),
            'voluntary_phase_2_effective_date' => $record->voluntary_phase_2_effective_date?->toDateString(),
            'phase_verification_source' => $source->value,
            'is_backdated' => $record->is_backdated,
            'is_downgrade' => $record->is_downgrade,
            'supersedes_id' => $previous?->id,
        ]);

        foreach ($files as $file) {
            $evidence = $this->store->put($record, $file, $submittedBy);

            $this->audit->record($company->id, AuditAction::ZatcaRegulatoryEvidenceUploaded, $evidence, [
                'phase_record_id' => $record->id,
                'sha256' => $evidence->sha256,
                'size_bytes' => $evidence->size_bytes,
                'mime_type' => $evidence->mime_type,
            ]);
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(Company $company, array $input, ?ZatcaRegulatoryPhaseRecord $previous): array
    {
        $input = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $input);

        $data = Validator::make($input, [
            'regulatory_phase' => ['required', Rule::enum(ZatcaRegulatoryPhase::class)],
            'phase_2_enforcement_date' => ['nullable', 'date_format:Y-m-d'],
            'phase_2_wave' => ['nullable', 'string', 'max:64'],
            'phase_2_notification_date' => ['nullable', 'date_format:Y-m-d'],
            'phase_2_notification_reference' => ['nullable', 'string', 'max:191'],
            'voluntary_phase_2_enabled' => ['boolean'],
            'voluntary_phase_2_effective_date' => ['nullable', 'date_format:Y-m-d'],
            'phase_verification_source' => ['required', Rule::enum(ZatcaEvidenceType::class)],
            'evidence_effective_date' => ['nullable', 'date_format:Y-m-d'],
            'verification_notes' => ['nullable', 'string', 'max:5000'],
            'change_reason' => ['nullable', 'string', 'max:5000'],
            'confirm_historical' => ['boolean'],
        ])->validate();

        $phase = ZatcaRegulatoryPhase::from($data['regulatory_phase']);
        $voluntary = (bool) ($data['voluntary_phase_2_enabled'] ?? false);
        $mandatoryDate = $data['phase_2_enforcement_date'] ?? null;
        $voluntaryDate = $data['voluntary_phase_2_effective_date'] ?? null;
        $phase2Facts = array_filter([
            $mandatoryDate, $data['phase_2_wave'] ?? null, $data['phase_2_notification_date'] ?? null,
            $data['phase_2_notification_reference'] ?? null, $voluntaryDate,
        ]);
        $errors = [];

        if ($phase !== ZatcaRegulatoryPhase::Phase2 && ($phase2Facts !== [] || $voluntary)) {
            $errors['regulatory_phase'] = __('Phase 2 dates can only be recorded with Phase 2.');
        }
        if ($phase === ZatcaRegulatoryPhase::Phase2 && $mandatoryDate === null && ! $voluntary) {
            $errors['phase_2_enforcement_date'] = __('Enter the Phase 2 enforcement date from the ZATCA notification, or record a voluntary adoption.');
        }
        if ($voluntary !== ($voluntaryDate !== null)) {
            $errors['voluntary_phase_2_effective_date'] = __('A voluntary adoption needs its effective date, and the date needs the adoption.');
        }
        if (ZatcaEvidenceType::from($data['phase_verification_source']) === ZatcaEvidenceType::DocumentedAdministrativeVerification
            && mb_strlen(trim((string) ($data['verification_notes'] ?? ''))) < self::MIN_EXCEPTION_REASON) {
            $errors['verification_notes'] = __('Describe how the phase was verified (at least :min characters).', ['min' => self::MIN_EXCEPTION_REASON]);
        }
        if ($previous !== null && mb_strlen(trim((string) ($data['change_reason'] ?? ''))) < self::MIN_CHANGE_REASON) {
            $errors['change_reason'] = __('Explain why the recorded phase is being corrected (at least :min characters).', ['min' => self::MIN_CHANGE_REASON]);
        }

        $starts = fn (?string $mandatory, ?string $voluntaryOn): ?string => collect([$mandatory, $voluntaryOn])->filter()->min();
        $today = CarbonImmutable::now($company->timezone ?: ZatcaRegulatoryProfile::DEFAULT_TIMEZONE)->toDateString();
        $newStart = $starts($mandatoryDate, $voluntaryDate);
        $oldStart = $previous ? $starts($previous->phase_2_enforcement_date?->toDateString(), $previous->voluntary_phase_2_effective_date?->toDateString()) : null;

        $backdated = $previous !== null && collect([
            [$mandatoryDate, $previous->phase_2_enforcement_date?->toDateString()],
            [$voluntaryDate, $previous->voluntary_phase_2_effective_date?->toDateString()],
        ])->contains(fn (array $pair): bool => $pair[0] !== null && $pair[0] !== $pair[1] && $pair[0] < $today);

        $downgrade = $previous !== null && (
            ($oldStart !== null && ($newStart === null || $newStart > $oldStart))
            || ($previous->regulatory_phase !== ZatcaRegulatoryPhase::Unknown && $phase === ZatcaRegulatoryPhase::Unknown)
        );

        if (($backdated || $downgrade) && ! ($data['confirm_historical'] ?? false)) {
            $errors['confirm_historical'] = __('This change affects documents already issued. Confirm that you understand before submitting.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'regulatory_phase' => $phase,
            'phase_2_enforcement_date' => $mandatoryDate,
            'phase_2_wave' => $data['phase_2_wave'] ?? null,
            'phase_2_notification_date' => $data['phase_2_notification_date'] ?? null,
            'phase_2_notification_reference' => $data['phase_2_notification_reference'] ?? null,
            'voluntary_phase_2_enabled' => $voluntary,
            'voluntary_phase_2_effective_date' => $voluntaryDate,
            'phase_verification_source' => $data['phase_verification_source'],
            'evidence_effective_date' => $data['evidence_effective_date'] ?? null,
            'verification_notes' => $data['verification_notes'] ?? null,
            'change_reason' => $data['change_reason'] ?? null,
            'is_backdated' => $backdated,
            'is_downgrade' => $downgrade,
        ];
    }

    private function needsSecondApprover(ZatcaRegulatoryPhaseRecord $record): bool
    {
        return $record->isHighImpact() || ! $record->phase_verification_source->requiresFile();
    }

    private function assertEvidence(ZatcaRegulatoryPhaseRecord $record): void
    {
        if (! $record->phase_verification_source->requiresFile()) {
            return;
        }

        $files = $record->evidence()->get();

        if ($files->isEmpty() || $files->contains(fn (ZatcaRegulatoryEvidenceFile $f): bool => ! $this->store->isIntact($f))) {
            throw ValidationException::withMessages([
                'evidence' => __('The evidence for this record is missing or failed its integrity check.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $exception
     */
    private function markVerified(Company $company, ZatcaRegulatoryPhaseRecord $record, int $verifiedBy, array $exception = []): ZatcaRegulatoryPhaseRecord
    {
        $previous = ZatcaRegulatoryPhaseRecord::query()
            ->where('company_id', $company->id)
            ->where('status', ZatcaRegulatoryRecordStatus::Verified->value)
            ->lockForUpdate()
            ->get();

        foreach ($previous as $old) {
            $old->forceFill([
                'status' => ZatcaRegulatoryRecordStatus::Superseded,
                'superseded_by_id' => $record->id,
                'superseded_at' => now(),
            ])->save();

            $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseSuperseded, $old, [
                'version' => $old->version,
                'superseded_by_version' => $record->version,
            ]);
        }

        $record->forceFill([
            ...$exception,
            'status' => ZatcaRegulatoryRecordStatus::Verified,
            'verified_by' => $verifiedBy,
            'verified_at' => now(),
        ])->save();

        $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseVerified, $record, [
            'version' => $record->version,
            'regulatory_phase' => $record->regulatory_phase->value,
            'submitted_by' => $record->submitted_by,
            'verified_by' => $verifiedBy,
            'single_person_exception' => (bool) ($exception['single_person_exception'] ?? false),
        ]);

        if ($exception !== []) {
            $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseSingleApproverException, $record, [
                'version' => $record->version,
                'approver_user_id' => $verifiedBy,
                'reason' => $exception['exception_reason'],
                'step_up_method' => $exception['step_up_method'],
                'evidence_sha256' => $record->evidence()->pluck('sha256')->all(),
            ]);
        }

        return $record;
    }

    private function assertSoleManager(Company $company, User $actor): void
    {
        try {
            $others = app(ZatcaRegulatoryAccess::class)->otherManagers($company, $actor);
        } catch (Throwable $e) {
            Log::warning('ZATCA regulatory approver lookup failed', ['company_id' => $company->id, 'user_id' => $actor->id, 'exception' => $e::class]);

            throw ValidationException::withMessages([
                'record' => __('Could not confirm who else can approve this change. Try again later.'),
            ]);
        }

        if ($others > 0) {
            throw ValidationException::withMessages([
                'record' => __('Another authorized person can approve this change. Ask them to verify it.'),
            ]);
        }
    }

    private function stepUp(Company $company, User $actor, string $password, ?string $code): string
    {
        $throttleKey = 'zatca-regulatory-stepup:'.$company->id.':'.$actor->id;

        $audit = fn (string $failed) => DB::transaction(fn () => $this->audit->record($company->id, AuditAction::ZatcaRegulatoryPhaseStepUpFailed, $company, [
            'user_id' => $actor->id,
            'failed' => $failed,
        ]));

        if (RateLimiter::tooManyAttempts($throttleKey, self::STEP_UP_MAX_ATTEMPTS)) {
            $audit('throttled');

            throw ValidationException::withMessages([
                'password' => __('Too many attempts. Try again in :minutes minutes.', [
                    'minutes' => (int) ceil(RateLimiter::availableIn($throttleKey) / 60),
                ]),
            ]);
        }

        $failed = function (string $field, string $message) use ($audit, $throttleKey): never {
            RateLimiter::hit($throttleKey, self::STEP_UP_DECAY_SECONDS);
            $audit($field);

            throw ValidationException::withMessages([$field => $message]);
        };

        if ($password === '' || ! Hash::check($password, (string) $actor->getAuthPassword())) {
            $failed('password', __('The password is incorrect.'));
        }

        if (! $actor->hasEnabledTwoFactorAuthentication()) {
            RateLimiter::clear($throttleKey);

            return 'password';
        }

        try {
            $valid = filled($code) && $this->verifyTwoFactorCode(
                Fortify::currentEncrypter()->decrypt($actor->two_factor_secret),
                (string) $code,
            );
        } catch (Throwable $e) {
            Log::warning('ZATCA regulatory step-up could not verify the two-factor code', [
                'company_id' => $company->id,
                'user_id' => $actor->id,
                'exception' => $e::class,
            ]);
            $failed('two_factor_code', __('The two-factor code could not be verified right now. Try again later.'));
        }

        if (! $valid) {
            $failed('two_factor_code', __('The two-factor code is invalid.'));
        }

        RateLimiter::clear($throttleKey);

        return 'password_and_two_factor';
    }

    /**
     * Fortify's TOTP check, failing closed: when the replay record cannot be
     * read or written the code is refused, never accepted twice. Shares
     * Fortify's cache key, so a code used to sign in cannot be reused here.
     */
    private function verifyTwoFactorCode(string $secret, string $code): bool
    {
        $engine = app(Google2FA::class);
        if (is_int($window = config('fortify-options.two-factor-authentication.window'))) {
            $engine->setWindow($window);
        }

        $key = 'fortify.2fa_timestep.'.hash_hmac('sha256', $secret, (string) config('app.key'));
        $last = Cache::get($key);

        $timestamp = $engine->verifyKeyNewer($secret, $code, is_int($last) ? $last : 0);
        if ($timestamp === false) {
            return false;
        }

        if (! Cache::put($key, $timestamp, ($engine->getWindow() * 2 + 1) * $engine->getKeyRegeneration())) {
            throw new RuntimeException('Two-factor replay record was not stored.');
        }

        return true;
    }

    private function notifyOwners(Company $company, ZatcaRegulatoryPhaseRecord $record, string $approverName): void
    {
        try {
            $owners = User::query()->whereKey(ZatcaRegulatoryAccess::ownerIds($company))->get();

            if ($owners->isEmpty()) {
                throw new RuntimeException('No owners to notify.');
            }

            Notification::sendNow($owners, new ZatcaRegulatoryExceptionNotification($company, $record, $approverName));
            $status = 'sent';
        } catch (Throwable $e) {
            Log::error('ZATCA regulatory exception notification failed', ['company_id' => $company->id, 'record_id' => $record->id, 'exception' => $e::class]);
            $status = 'failed';
        }

        $record->forceFill([
            'exception_notified_at' => now(),
            'exception_notification_status' => $status,
        ])->save();
    }

    private function lockCompany(Company $company): void
    {
        Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
    }

    private function lockPending(ZatcaRegulatoryPhaseRecord $record): ZatcaRegulatoryPhaseRecord
    {
        $locked = ZatcaRegulatoryPhaseRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== ZatcaRegulatoryRecordStatus::Pending) {
            throw ValidationException::withMessages(['record' => __('This record is no longer waiting for verification.')]);
        }

        return $locked;
    }

    private function companyOf(ZatcaRegulatoryPhaseRecord $record): Company
    {
        return Company::query()->findOrFail($record->company_id);
    }
}
