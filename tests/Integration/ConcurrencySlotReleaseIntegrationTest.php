<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Exceptions\ContextSerializationFailed;
use Vherbaut\LaravelPipelineJobs\Exceptions\PipelineConcurrencyLimitExceeded;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingThenSucceedingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\HookRecorder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\PutClosureInContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\ReadContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

// Concurrency slots must be released exactly once per admission, whatever
// path ends the run (queue:retry, throwing hook, failed next-step dispatch).

beforeEach(function (): void {
    FailingThenSucceedingJob::reset();
    HookRecorder::reset();
    CompensateJobA::$executed = [];
    CompensateJobA::$onHandle = null;
    $this->useDatabaseCacheStore();
    Cache::flush();
});

function slotCount(string $key): int
{
    return (int) Cache::get('pipeline:concurrent:'.$key);
}

it('releases the slot once when a failed step is replayed with queue:retry', function (Closure $make): void {
    $make()->run();
    $this->drainQueue();

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(slotCount('retry-slot'))->toBe(0);

    $this->artisan('queue:retry', ['id' => ['all']]);
    $this->drainQueue();

    expect(FailingThenSucceedingJob::$invocationCount)->toBe(2)
        ->and(slotCount('retry-slot'))->toBe(0);

    // The limit still holds for the next runs: one admitted, one rejected.
    JobPipeline::make([TrackExecutionJobA::class])->maxConcurrent('retry-slot', limit: 1)->shouldBeQueued()->run();

    expect(fn () => JobPipeline::make([TrackExecutionJobA::class])->maxConcurrent('retry-slot', limit: 1)->shouldBeQueued()->run())
        ->toThrow(PipelineConcurrencyLimitExceeded::class);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([FailingThenSucceedingJob::class])
        ->maxConcurrent('retry-slot', limit: 1)->send(new SimpleContext)->shouldBeQueued(),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->step(FailingThenSucceedingJob::class)
        ->maxConcurrent('retry-slot', limit: 1)->send(new SimpleContext)->shouldBeQueued(),
]);

it('releases the slot when an onStepFailed hook throws in queued mode', function (): void {
    JobPipeline::make([FailingJob::class])
        ->maxConcurrent('hook-slot', limit: 1)
        ->onStepFailed(static function (): void {
            throw new RuntimeException('hook boom');
        })
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(DB::table('failed_jobs')->value('exception'))->toContain('hook boom')
        ->and(slotCount('hook-slot'))->toBe(0);
});

it('releases the slot when an onStepFailed hook throws in sync mode', function (): void {
    expect(fn () => JobPipeline::make([FailingJob::class])
        ->maxConcurrent('hook-slot', limit: 1)
        ->onStepFailed(static function (): void {
            throw new RuntimeException('hook boom');
        })
        ->send(new SimpleContext)
        ->run())->toThrow(RuntimeException::class);

    expect(slotCount('hook-slot'))->toBe(0);
});

it('routes a next step that cannot be dispatched through the failure path', function (Closure $make): void {
    CompensateJobA::$onHandle = static function (): void {
        HookRecorder::$fired[] = 'undo';
    };

    $make()
        ->onFailure(static function (): void {
            HookRecorder::$fired[] = 'onFailure';
        })
        ->onComplete(static function (): void {
            HookRecorder::$fired[] = 'onComplete';
        })
        ->maxConcurrent('dispatch-slot', limit: 1)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    // The compensation chain carries the same non-serializable context, so
    // it runs inline in the worker that holds the live context.
    expect(HookRecorder::$fired)->toBe(['undo', 'onFailure', 'onComplete'])
        ->and(slotCount('dispatch-slot'))->toBe(0)
        ->and(DB::table('failed_jobs')->value('exception'))->toContain(ContextSerializationFailed::class);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        Step::make(PutClosureInContextJob::class)->withCompensation(CompensateJobA::class),
        ReadContextJob::class,
    ])
        ->onFailure(FailStrategy::StopAndCompensate),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->step(PutClosureInContextJob::class)
        ->compensateWith(CompensateJobA::class)
        ->step(ReadContextJob::class)
        ->onFailure(FailStrategy::StopAndCompensate),
]);

it('rejects a nested closure before any dispatch and keeps the slot free', function (): void {
    $context = new SimpleContext;
    $context->tags = ['callback' => static fn (): int => 1];

    expect(fn () => JobPipeline::make([TrackExecutionJobA::class])
        ->maxConcurrent('nested-slot', limit: 1)
        ->send($context)
        ->shouldBeQueued()
        ->run())->toThrow(ContextSerializationFailed::class);

    expect(slotCount('nested-slot'))->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('does not consume a rate limit token when maxConcurrent() rejects the run', function (Closure $make): void {
    $make()->run();

    expect(fn () => $make()->run())->toThrow(PipelineConcurrencyLimitExceeded::class);

    expect(RateLimiter::attempts('admission-rate'))->toBe(1);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([TrackExecutionJobA::class])
        ->rateLimit('admission-rate', max: 10, perSeconds: 60)
        ->maxConcurrent('admission-slot', limit: 1)
        ->shouldBeQueued(),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->step(TrackExecutionJobA::class)
        ->rateLimit('admission-rate', max: 10, perSeconds: 60)
        ->maxConcurrent('admission-slot', limit: 1)
        ->shouldBeQueued(),
]);

it('still runs a sync pipeline whose step stores a closure in the context', function (): void {
    expect(fn () => JobPipeline::make([PutClosureInContextJob::class, ReadContextJob::class])
        ->maxConcurrent('sync-slot', limit: 1)
        ->send(new SimpleContext)
        ->run())->not->toThrow(Throwable::class);

    expect(slotCount('sync-slot'))->toBe(0);
});

it('keeps the slot free when the first dispatch fails for another reason', function (Closure $make): void {
    expect(fn () => $make()->run())->toThrow(InvalidArgumentException::class);

    expect(slotCount('dispatch-error-slot'))->toBe(0);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([Step::make(TrackExecutionJobA::class)->onConnection('missing-connection')])
        ->maxConcurrent('dispatch-error-slot', limit: 1)->shouldBeQueued(),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->step(TrackExecutionJobA::class)->onConnection('missing-connection')
        ->maxConcurrent('dispatch-error-slot', limit: 1)->shouldBeQueued(),
]);
