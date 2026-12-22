<?php

use App\Jobs\GenerateDailyInsightForCompany;
use App\Jobs\GenerateDepreciationForCompany;
use App\Jobs\GenerateRecurringDocumentsForCompany;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Jobs\SendPaymentRemindersForCompany;
use App\Jobs\SendScheduledReportEmailsForCompany;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('reserves shared queues past the ledger replay timeout and honours driver overrides', function (string $driver, string $key) {
    $timeout = get_class_vars(ReplayGeneralLedgerImport::class)['timeout'];
    $original = $_SERVER[$key] ?? null;

    if (env($key) === null) {
        expect(config("queue.connections.$driver.retry_after"))->toBeGreaterThan($timeout);
    }

    try {
        $_SERVER[$key] = '4150';
        $queue = require config_path('queue.php');
        expect($queue['connections'][$driver]['retry_after'])->toBe(4150);
    } finally {
        if ($original === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $original;
        }
    }
})->with([
    ['database', 'DB_QUEUE_RETRY_AFTER'],
    ['redis', 'REDIS_QUEUE_RETRY_AFTER'],
    ['beanstalkd', 'BEANSTALKD_QUEUE_RETRY_AFTER'],
]);

it('queues every live company once in bounded ID pages', function (string $command, string $job) {
    Queue::fake();
    // Skip provisioning charts for these dispatch-only fixtures.
    Company::query()->insert(array_map(fn (int $i) => [
        'name' => "Company $i",
        'slug' => "company-$i",
        'deleted_at' => $i === 250 ? now() : null,
    ], range(1, 252)));
    $ids = Company::query()->orderBy('id')->pluck('id')->all();

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $this->artisan($command)->assertSuccessful();
        $reads = collect(DB::getQueryLog())
            ->map(fn ($entry) => str_replace(['`', '"'], '', strtolower($entry['query'])))
            ->filter(fn ($sql) => str_contains($sql, 'from companies') && ! str_contains($sql, 'max('))
            ->values();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(Queue::pushed($job)->pluck('companyId')->all())->toBe($ids)
        ->and($reads)->toHaveCount(2);
    foreach ($reads as $sql) {
        expect($sql)->toContain('select id, slug from companies', 'limit 250')->not->toContain('offset');
    }
    expect($reads[1])->toContain('id > ?');
})->with([
    ['recurring:generate', GenerateRecurringDocumentsForCompany::class],
    ['depreciation:generate', GenerateDepreciationForCompany::class],
    ['insights:generate', GenerateDailyInsightForCompany::class],
    ['reminders:send', SendPaymentRemindersForCompany::class],
    ['reports:send-scheduled', SendScheduledReportEmailsForCompany::class],
]);

it('reports an empty schedule without dispatching', function () {
    Queue::fake();

    $this->artisan('insights:generate')->expectsOutput('No matching company.')->assertFailed();

    Queue::assertNothingPushed();
});
