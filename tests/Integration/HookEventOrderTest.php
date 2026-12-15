<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vherbaut\LaravelPipelineJobs\Events\PipelineCompleted;
use Vherbaut\LaravelPipelineJobs\Events\PipelineStepCompleted;
use Vherbaut\LaravelPipelineJobs\Events\PipelineStepFailed;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\HookRecorder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

// The order between per step hooks and events, as documented in
// pipeline-events.md: afterEach before PipelineStepCompleted, but
// PipelineStepFailed before onStepFailed.

beforeEach(function (): void {
    HookRecorder::reset();

    Event::listen(PipelineStepCompleted::class, static fn () => HookRecorder::$fired[] = 'event:StepCompleted');
    Event::listen(PipelineStepFailed::class, static fn () => HookRecorder::$fired[] = 'event:StepFailed');
    Event::listen(PipelineCompleted::class, static fn () => HookRecorder::$fired[] = 'event:Completed');
});

/**
 * Attach recording hooks to a builder and run it in the given mode.
 *
 * @param PipelineBuilder $builder The pipeline under test.
 * @param string $mode Either "sync" or "queued".
 * @param Closure(): void $drain Drains the database queue.
 * @return void
 */
function runWithRecordedHooks(PipelineBuilder $builder, string $mode, Closure $drain): void
{
    $builder
        ->dispatchEvents()
        ->beforeEach(static fn () => HookRecorder::$fired[] = 'hook:beforeEach')
        ->afterEach(static fn () => HookRecorder::$fired[] = 'hook:afterEach')
        ->onStepFailed(static fn () => HookRecorder::$fired[] = 'hook:onStepFailed')
        ->send(new SimpleContext);

    if ($mode === 'queued') {
        $builder->shouldBeQueued()->run();
        $drain();

        return;
    }

    try {
        $builder->run();
    } catch (Throwable) {
    }
}

it('fires afterEach before PipelineStepCompleted', function (string $mode, string $api): void {
    $builder = $api === 'array' ? JobPipeline::make([TrackExecutionJobA::class]) : JobPipeline::make()->step(TrackExecutionJobA::class);

    runWithRecordedHooks($builder, $mode, fn () => $this->drainQueue());

    expect(HookRecorder::$fired)->toBe(['hook:beforeEach', 'hook:afterEach', 'event:StepCompleted', 'event:Completed']);
})->with(['sync', 'queued'])->with(['array', 'fluent']);

it('fires PipelineStepFailed before onStepFailed', function (string $mode, string $api): void {
    $builder = $api === 'array' ? JobPipeline::make([FailingJob::class]) : JobPipeline::make()->step(FailingJob::class);

    runWithRecordedHooks($builder, $mode, fn () => $this->drainQueue());

    expect(HookRecorder::$fired)->toBe(['hook:beforeEach', 'event:StepFailed', 'hook:onStepFailed', 'event:Completed']);
})->with(['sync', 'queued'])->with(['array', 'fluent']);

it('fires onStepFailed before PipelineStepFailed for a queued parallel sub step', function (string $api): void {
    $this->useDatabaseCacheStore();
    $builder = $api === 'array'
        ? JobPipeline::make([JobPipeline::parallel([FailingJob::class])])
        : JobPipeline::make()->parallel([FailingJob::class]);

    runWithRecordedHooks($builder, 'queued', fn () => $this->drainQueue());

    expect(HookRecorder::$fired)->toBe(['hook:beforeEach', 'hook:onStepFailed', 'event:StepFailed', 'event:Completed']);
})->with(['array', 'fluent']);
