<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingThenSucceedingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobB;

// Once a run has been compensated, replaying one of its failed
// forward jobs with queue:retry must not resume the forward path.

beforeEach(function (): void {
    FailingThenSucceedingJob::reset();
    TrackExecutionJob::$executionOrder = [];
    CompensateJobA::$executed = [];
    $this->useDatabaseCacheStore();
});

it('does not resume a compensated run when its failed step is retried', function (Closure $make): void {
    $make()->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->shouldBeQueued()->run();
    $this->drainQueue();

    expect(CompensateJobA::$executed)->toBe([CompensateJobA::class])
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    Log::spy();
    $this->artisan('queue:retry', ['id' => ['all']]);
    $this->drainQueue();

    expect(FailingThenSucceedingJob::$invocationCount)->toBe(1)
        ->and(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobA::class])
        ->and(CompensateJobA::$executed)->toBe([CompensateJobA::class])
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    Log::shouldHaveReceived('warning')->with('Pipeline job skipped: the run was already compensated', Mockery::any())->once();
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
        FailingThenSucceedingJob::class,
        TrackExecutionJobB::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(FailingThenSucceedingJob::class)
        ->step(TrackExecutionJobB::class),
]);

it('does not rerun a failed parallel sub step of a compensated run when it is retried', function (Closure $make): void {
    $make()->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->shouldBeQueued()->run();
    $this->drainQueue();

    expect(CompensateJobA::$executed)->toBe([CompensateJobA::class])
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    $this->artisan('queue:retry', ['id' => ['all']]);
    $this->drainQueue();

    expect(FailingThenSucceedingJob::$invocationCount)->toBe(1)
        ->and(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobA::class])
        ->and(CompensateJobA::$executed)->toBe([CompensateJobA::class]);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([
            Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
            FailingThenSucceedingJob::class,
        ]),
        TrackExecutionJobB::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([
            Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
            FailingThenSucceedingJob::class,
        ])
        ->step(TrackExecutionJobB::class),
]);
