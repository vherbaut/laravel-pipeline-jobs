<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Events\TestOrderPlacedEvent;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\EnrichContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

beforeEach(function (): void {
    TrackExecutionJob::$executionOrder = [];
});

dataset('job pipelines', [
    'array API' => [fn (): PipelineBuilder => JobPipeline::make([TrackExecutionJobA::class])],
    'fluent API' => [fn (): PipelineBuilder => JobPipeline::make()->step(TrackExecutionJobA::class)],
]);

it('fakes pipelines created with JobPipeline::make()', function (Closure $makeBuilder): void {
    Pipeline::fake();

    expect($makeBuilder()->send(new SimpleContext)->run())->toBeNull();

    expect(TrackExecutionJob::$executionOrder)->toBe([]);
    Pipeline::assertPipelineRanWith([TrackExecutionJobA::class]);
})->with('job pipelines');

it('fakes queued pipelines created with JobPipeline::make()', function (Closure $makeBuilder): void {
    config()->set('queue.default', 'sync');
    Pipeline::fake();

    $makeBuilder()->shouldBeQueued()->run();

    expect(TrackExecutionJob::$executionOrder)->toBe([]);
    Pipeline::assertPipelineRanTimes(1);
})->with('job pipelines');

it('fakes pipelines created with JobPipeline::dispatch()', function (): void {
    Pipeline::fake();

    JobPipeline::dispatch([TrackExecutionJobA::class]);

    expect(TrackExecutionJob::$executionOrder)->toBe([]);
    Pipeline::assertPipelineRanTimes(1);
});

it('records the steps of pipelines created with JobPipeline::make()', function (): void {
    Pipeline::fake()->recording();

    $result = JobPipeline::make([EnrichContextJob::class])
        ->send(new SimpleContext)
        ->return(fn (SimpleContext $context): string => $context->name)
        ->run();

    expect($result)->toBe('enriched');
    Pipeline::assertStepExecuted(EnrichContextJob::class);
});

it('fakes a listener registered before the fake', function (): void {
    JobPipeline::listen(
        TestOrderPlacedEvent::class,
        [TrackExecutionJobA::class],
        function (TestOrderPlacedEvent $event): SimpleContext {
            $context = new SimpleContext;
            $context->name = $event::class;

            return $context;
        },
    );

    Pipeline::fake();
    Event::dispatch(new TestOrderPlacedEvent('order'));

    expect(TrackExecutionJob::$executionOrder)->toBe([])
        ->and(Pipeline::getRecordedContext()?->name)->toBe(TestOrderPlacedEvent::class);
});

it('still runs a listener when no fake is active', function (): void {
    JobPipeline::listen(TestOrderPlacedEvent::class, [TrackExecutionJobA::class]);

    Event::dispatch(new TestOrderPlacedEvent('order'));

    expect(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobA::class]);
});

it('accepts an event closure in toListener() under the fake', function (): void {
    Pipeline::fake();

    $listener = Pipeline::make([TrackExecutionJobA::class])
        ->send(fn (TestOrderPlacedEvent $event): SimpleContext => new SimpleContext)
        ->toListener();

    expect($listener)->toBeInstanceOf(Closure::class);
    Pipeline::assertPipelineRanWith([TrackExecutionJobA::class]);
});

it('accepts an event closure in listen() under the fake', function (bool $recording): void {
    $fake = Pipeline::fake();

    if ($recording) {
        $fake->recording();
    }

    Pipeline::listen(
        TestOrderPlacedEvent::class,
        [TrackExecutionJobA::class],
        fn (TestOrderPlacedEvent $event): SimpleContext => new SimpleContext,
    );

    Pipeline::assertPipelineRanWith([TrackExecutionJobA::class]);
    expect(TrackExecutionJob::$executionOrder)->toBe([]);
})->with(['fake' => false, 'recording' => true]);
