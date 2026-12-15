<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\StaticAnalysis;

use Throwable;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\StepDefinition;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobB;

/**
 * Usages copied from the documentation, analysed by PHPStan (never executed).
 *
 * PHPStan must report no error on this file: user closures are typed with a
 * context subclass, and composite steps are mixed into make() arrays, as the
 * docs show.
 */
final class DocumentedUsageContext extends PipelineContext
{
    public string $status = 'pending';

    public string $customerType = 'b2c';
}

/**
 * Call every documented form once so PHPStan checks its argument types.
 *
 * @return void
 */
function documentedUsages(): void
{
    JobPipeline::make([
        TrackExecutionJobA::class,
        JobPipeline::parallel([TrackExecutionJobA::class, TrackExecutionJobB::class]),
        JobPipeline::nest(JobPipeline::make([TrackExecutionJobA::class])),
        JobPipeline::branch(fn (DocumentedUsageContext $ctx) => $ctx->customerType, ['b2c' => TrackExecutionJobA::class]),
        Step::when(fn (DocumentedUsageContext $ctx) => $ctx->status === 'pending', TrackExecutionJobB::class),
        Step::unless(fn (DocumentedUsageContext $ctx) => $ctx->status === 'paid', TrackExecutionJobB::class),
        Step::branch(fn (DocumentedUsageContext $ctx) => $ctx->customerType, ['b2c' => TrackExecutionJobA::class]),
    ]);

    JobPipeline::make()
        ->step(TrackExecutionJobA::class)
        ->when(fn (DocumentedUsageContext $ctx) => $ctx->status === 'pending', TrackExecutionJobB::class)
        ->unless(fn (DocumentedUsageContext $ctx) => $ctx->status === 'paid', TrackExecutionJobB::class)
        ->branch(fn (DocumentedUsageContext $ctx) => $ctx->customerType, ['b2c' => TrackExecutionJobA::class])
        ->beforeEach(function (StepDefinition $step, ?DocumentedUsageContext $ctx): void {})
        ->afterEach(function (StepDefinition $step, ?DocumentedUsageContext $ctx): void {})
        ->onStepFailed(function (StepDefinition $step, ?DocumentedUsageContext $ctx, Throwable $exception): void {})
        ->onSuccess(function (?DocumentedUsageContext $ctx): void {})
        ->onComplete(function (?DocumentedUsageContext $ctx): void {})
        ->rateLimit(fn (?DocumentedUsageContext $ctx) => 'orders:'.$ctx?->customerType, 10, 60)
        ->maxConcurrent(fn (?DocumentedUsageContext $ctx) => 'orders:'.$ctx?->customerType, 2)
        ->return(fn (DocumentedUsageContext $ctx) => $ctx->status);

    JobPipeline::make([TrackExecutionJobA::class])
        ->onFailure(function (?DocumentedUsageContext $ctx, Throwable $exception): void {});

    JobPipeline::make([TrackExecutionJobA::class])->onFailure(FailStrategy::StopAndCompensate);

    Pipeline::dispatch([TrackExecutionJobA::class, JobPipeline::parallel([TrackExecutionJobB::class])])->reverse();

    Pipeline::assertParallelGroupExecuted([TrackExecutionJobA::class, TrackExecutionJobB::class]);
    Pipeline::assertNestedPipelineExecuted([TrackExecutionJobA::class]);
    Pipeline::assertConditionalBranchExecuted(['b2c']);
    Pipeline::assertContext(fn (DocumentedUsageContext $ctx) => $ctx->status === 'shipped');
}
