<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Exceptions\StepExecutionFailed;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

// Recording mode must let StepExecutionFailed reach the caller, as
// run() does in production, and keep the recorded trace for assertions.

dataset('failing recorded pipelines', [
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
        FailingJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(FailingJob::class),
]);

it('lets StepExecutionFailed reach the caller in recording mode', function (PipelineBuilder $builder): void {
    $fake = Pipeline::fake()->recording();

    $caught = null;

    try {
        $builder->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->run();
    } catch (StepExecutionFailed $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(StepExecutionFailed::class);

    $fake->assertCompensationWasTriggered();
    $fake->assertCompensationRan(CompensateJobA::class);
})->with('failing recorded pipelines');

it('lets StepExecutionFailed reach the caller of a recorded listener', function (PipelineBuilder $builder): void {
    Pipeline::fake()->recording();

    $listener = $builder->send(new SimpleContext)->toListener();

    expect(fn () => $listener(new stdClass))->toThrow(StepExecutionFailed::class);
})->with('failing recorded pipelines');
