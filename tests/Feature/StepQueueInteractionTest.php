<?php

declare(strict_types=1);

use Illuminate\Queue\ManuallyFailedException;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Exceptions\StepExecutionFailed;
use Vherbaut\LaravelPipelineJobs\Exceptions\UnsupportedQueueInteraction;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\QueueInteractingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobB;

beforeEach(function (): void {
    QueueInteractingJob::$interaction = null;
    QueueInteractingJob::$attempts = 0;
    TrackExecutionJob::$executionOrder = [];
    CompensateJobA::$executed = [];
    CompensateJobA::$onHandle = null;
});

dataset('pipeline apis', [
    'array API' => [fn (): PipelineBuilder => JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
        QueueInteractingJob::class,
        TrackExecutionJobB::class,
    ])],
    'fluent API' => [fn (): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(QueueInteractingJob::class)
        ->step(TrackExecutionJobB::class)],
]);

dataset('execution modes', [
    'sync' => [fn (PipelineBuilder $builder): PipelineBuilder => $builder],
    'queued' => [function (PipelineBuilder $builder): PipelineBuilder {
        config()->set('queue.default', 'sync');

        return $builder->shouldBeQueued();
    }],
]);

it('stops the pipeline and compensates when a step calls fail()', function (Closure $makeBuilder, Closure $inMode): void {
    $failure = new RuntimeException('card declined');
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail($failure);
    $caught = null;

    try {
        $inMode($makeBuilder())
            ->onFailure(FailStrategy::StopAndCompensate)
            ->send(new SimpleContext)
            ->run();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught instanceof StepExecutionFailed ? $caught->getPrevious() : $caught)->toBe($failure)
        ->and(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobA::class])
        ->and(CompensateJobA::$executed)->toBe([CompensateJobA::class]);
})->with('pipeline apis')->with('execution modes');

it('turns a string passed to fail() into a ManuallyFailedException', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail('nope');

    try {
        JobPipeline::make([QueueInteractingJob::class])->run();
    } catch (StepExecutionFailed $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(ManuallyFailedException::class)
            ->and($exception->getPrevious()?->getMessage())->toBe('nope');

        return;
    }

    $this->fail('The pipeline should have failed.');
});

it('fails the step when fail() is called without an exception', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail();

    expect(fn () => JobPipeline::make([QueueInteractingJob::class])->send(new SimpleContext)->run())->toThrow(StepExecutionFailed::class);
});

it('does not retry a step that calls fail()', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail('nope');

    expect(fn () => JobPipeline::make()->step(QueueInteractingJob::class)->retry(3)->run())
        ->toThrow(StepExecutionFailed::class)
        ->and(QueueInteractingJob::$attempts)->toBe(1);
});

it('rejects release() with an explicit exception', function (Closure $makeBuilder, Closure $inMode): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->release(10);
    $caught = null;

    try {
        $inMode($makeBuilder())->send(new SimpleContext)->run();
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    $cause = $caught instanceof StepExecutionFailed ? $caught->getPrevious() : $caught;

    expect($cause)->toBeInstanceOf(UnsupportedQueueInteraction::class)
        ->and($cause?->getMessage())->toContain(QueueInteractingJob::class)
        ->and(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobA::class]);
})->with('pipeline apis')->with('execution modes');

it('does not record a step that calls fail() as executed', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail('nope');
    Pipeline::fake()->recording();

    expect(fn () => Pipeline::make([QueueInteractingJob::class, TrackExecutionJobB::class])->run())
        ->toThrow(StepExecutionFailed::class);

    Pipeline::assertStepNotExecuted(QueueInteractingJob::class);
    Pipeline::assertStepNotExecuted(TrackExecutionJobB::class);
});

it('still treats delete() as a completed step', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->delete();

    JobPipeline::make([QueueInteractingJob::class, TrackExecutionJobB::class])->run();

    expect(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobB::class]);
});
