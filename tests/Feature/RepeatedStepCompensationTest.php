<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\StepDefinition;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobB;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

function compensatedWith(string $compensation): StepDefinition
{
    return Step::make(TrackExecutionJobA::class)->withCompensation($compensation);
}

beforeEach(function (): void {
    CompensateJobA::$executed = [];
    CompensateJobB::$executed = [];
    TrackExecutionJob::$executionOrder = [];
});

dataset('repeated steps', [
    'array API' => [fn (): PipelineBuilder => JobPipeline::make([
        compensatedWith(CompensateJobA::class),
        compensatedWith(CompensateJobB::class),
        FailingJob::class,
    ]), 1, 1],
    'fluent API' => [fn (): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobB::class)
        ->step(FailingJob::class), 1, 1],
    'same compensation' => [fn (): PipelineBuilder => JobPipeline::make([
        compensatedWith(CompensateJobA::class),
        compensatedWith(CompensateJobA::class),
        FailingJob::class,
    ]), 2, 0],
    'one occurrence without compensation' => [fn (): PipelineBuilder => JobPipeline::make([
        compensatedWith(CompensateJobA::class),
        TrackExecutionJobA::class,
        FailingJob::class,
    ]), 1, 0],
    'nested pipeline' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([compensatedWith(CompensateJobA::class)])),
        compensatedWith(CompensateJobB::class),
        FailingJob::class,
    ]), 1, 1],
    'doubly nested pipeline' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([
            JobPipeline::nest(JobPipeline::make([compensatedWith(CompensateJobA::class)])),
        ])),
        compensatedWith(CompensateJobB::class),
        FailingJob::class,
    ]), 1, 1],
    'branches' => [fn (): PipelineBuilder => JobPipeline::make([
        Step::branch(fn (): string => 'first', [
            'first' => compensatedWith(CompensateJobA::class),
            'second' => compensatedWith(CompensateJobB::class),
        ]),
        FailingJob::class,
    ]), 1, 0],
    'nested pipeline in a branch' => [fn (): PipelineBuilder => JobPipeline::make([
        Step::branch(fn (): string => 'first', [
            'first' => JobPipeline::nest(JobPipeline::make([compensatedWith(CompensateJobA::class)])),
            'second' => compensatedWith(CompensateJobB::class),
        ]),
        FailingJob::class,
    ]), 1, 0],
    'branch in a nested pipeline' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([
            Step::branch(fn (): string => 'first', [
                'first' => compensatedWith(CompensateJobA::class),
                'second' => compensatedWith(CompensateJobB::class),
            ]),
        ])),
        FailingJob::class,
    ]), 1, 0],
]);

dataset('repeated steps in a parallel group', [
    'parallel group' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([compensatedWith(CompensateJobA::class)]),
        compensatedWith(CompensateJobB::class),
        FailingJob::class,
    ]), 1, 1],
    'parallel group in a nested pipeline' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([JobPipeline::parallel([compensatedWith(CompensateJobA::class)])])),
        compensatedWith(CompensateJobB::class),
        FailingJob::class,
    ]), 1, 1],
]);

dataset('inline modes', [
    'sync' => [fn (PipelineBuilder $builder): PipelineBuilder => $builder],
    'recording' => [function (PipelineBuilder $builder): PipelineBuilder {
        Pipeline::fake()->recording();

        return $builder;
    }],
]);

dataset('repeated step modes', [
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

it('runs the compensation declared on each occurrence of a step class', function (Closure $makeBuilder, int $timesA, int $timesB, Closure $inMode): void {
    $builder = $inMode($makeBuilder());

    try {
        $builder->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->run();
    } catch (Throwable) {
    }

    expect(CompensateJobA::$executed)->toHaveCount($timesA)
        ->and(CompensateJobB::$executed)->toHaveCount($timesB);
})->with('repeated steps')->with('repeated step modes');

it('runs the compensation declared on each occurrence of a step class in a parallel group', function (Closure $makeBuilder, int $timesA, int $timesB, Closure $inMode): void {
    $builder = $inMode($makeBuilder());

    try {
        $builder->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->run();
    } catch (Throwable) {
    }

    expect(CompensateJobA::$executed)->toHaveCount($timesA)
        ->and(CompensateJobB::$executed)->toHaveCount($timesB);
})->with('repeated steps in a parallel group')->with('inline modes');

it('applies the condition of a branch value inside a nested pipeline', function (Closure $inMode): void {
    $builder = JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([
            Step::branch(fn (): string => 'only', [
                'only' => Step::when(fn (): bool => false, TrackExecutionJobA::class),
            ]),
        ])),
    ]);

    $inMode($builder)->send(new SimpleContext)->run();

    expect(TrackExecutionJob::$executionOrder)->toBe([]);
})->with('repeated step modes');
