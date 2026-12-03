<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Events\CompensationFailed;
use Vherbaut\LaravelPipelineJobs\Exceptions\UnsupportedQueueInteraction;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\QueueInteractingCompensation;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\QueueInteractingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

beforeEach(function (): void {
    QueueInteractingJob::$interaction = null;
    QueueInteractingCompensation::$interaction = null;
    Event::fake([CompensationFailed::class]);
});

dataset('compensated pipelines', [
    'array API' => [fn (string $compensation): PipelineBuilder => JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation($compensation),
        FailingJob::class,
    ])],
    'fluent API' => [fn (string $compensation): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith($compensation)
        ->step(FailingJob::class)],
]);

dataset('compensation modes', [
    'sync' => [fn (PipelineBuilder $builder): PipelineBuilder => $builder],
    'queued' => [function (PipelineBuilder $builder): PipelineBuilder {
        config()->set('queue.default', 'sync');

        return $builder->shouldBeQueued();
    }],
    'recording' => [function (PipelineBuilder $builder): PipelineBuilder {
        Pipeline::fake()->recording();

        return $builder;
    }],
]);

dataset('compensation shapes', [
    'handle()' => [QueueInteractingJob::class],
    'compensate()' => [QueueInteractingCompensation::class],
]);

it('reports a compensation that calls fail()', function (Closure $makeBuilder, Closure $inMode, string $compensation): void {
    $failure = new RuntimeException('refund refused');
    $compensation::$interaction = fn (object $job) => $job->fail($failure);

    try {
        $inMode($makeBuilder($compensation))->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->run();
    } catch (Throwable) {
    }

    Event::assertDispatched(
        CompensationFailed::class,
        fn (CompensationFailed $event): bool => $event->compensationException === $failure,
    );
})->with('compensated pipelines')->with('compensation modes')->with('compensation shapes');

it('reports a compensation that calls release()', function (Closure $makeBuilder, Closure $inMode, string $compensation): void {
    $compensation::$interaction = fn (object $job) => $job->release(10);

    try {
        $inMode($makeBuilder($compensation))->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->run();
    } catch (Throwable) {
    }

    Event::assertDispatched(
        CompensationFailed::class,
        fn (CompensationFailed $event): bool => $event->compensationException instanceof UnsupportedQueueInteraction,
    );
})->with('compensated pipelines')->with('compensation modes')->with('compensation shapes');
