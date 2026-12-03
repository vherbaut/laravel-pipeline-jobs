<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobB;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\QueueInteractingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobB;

beforeEach(function (): void {
    CompensateJobA::$executed = [];
    CompensateJobA::$onHandle = null;
    CompensateJobB::$executed = [];
    CompensateJobB::$onHandle = null;
    QueueInteractingJob::$interaction = null;
    Cache::flush();
});

it('runs the compensation declared on each occurrence of a step class in a parallel group', function (Closure $makeBuilder): void {
    $makeBuilder()
        ->onFailure(FailStrategy::StopAndCompensate)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(CompensateJobA::$executed)->toHaveCount(1)
        ->and(CompensateJobB::$executed)->toHaveCount(1);
})->with([
    'array API' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class)]),
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobB::class),
        FailingJob::class,
    ])],
    'fluent API' => [fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class)])
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobB::class)
        ->step(FailingJob::class)],
    'nested pipeline' => [fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::nest(JobPipeline::make([
            JobPipeline::parallel([Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class)]),
        ])),
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobB::class),
        FailingJob::class,
    ])],
]);

it('keeps compensating after a queued compensation that calls fail()', function (): void {
    QueueInteractingJob::$interaction = fn (QueueInteractingJob $job) => $job->fail(new RuntimeException('refund refused'));

    JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
        Step::make(TrackExecutionJobB::class)->withCompensation(QueueInteractingJob::class),
        FailingJob::class,
    ])
        ->onFailure(FailStrategy::StopAndCompensate)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(CompensateJobA::$executed)->toHaveCount(1);
});
