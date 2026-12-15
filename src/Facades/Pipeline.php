<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Facades;

use Illuminate\Support\Facades\Facade;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\Testing\PipelineFake;

/**
 * Facade proxy for JobPipeline providing a familiar Laravel entry point for building pipelines.
 *
 * @see JobPipeline
 *
 * @method static \Vherbaut\LaravelPipelineJobs\PipelineBuilder|\Vherbaut\LaravelPipelineJobs\Testing\FakePipelineBuilder make(array<int, class-string|\Vherbaut\LaravelPipelineJobs\StepDefinition|\Vherbaut\LaravelPipelineJobs\ParallelStepGroup|\Vherbaut\LaravelPipelineJobs\NestedPipeline|\Vherbaut\LaravelPipelineJobs\ConditionalBranch|\Vherbaut\LaravelPipelineJobs\PipelineBuilder|\Vherbaut\LaravelPipelineJobs\PipelineDefinition> $jobs = [])
 * @method static \Vherbaut\LaravelPipelineJobs\PendingPipelineDispatch dispatch(array<int, class-string|\Vherbaut\LaravelPipelineJobs\StepDefinition|\Vherbaut\LaravelPipelineJobs\ParallelStepGroup|\Vherbaut\LaravelPipelineJobs\NestedPipeline|\Vherbaut\LaravelPipelineJobs\ConditionalBranch|\Vherbaut\LaravelPipelineJobs\PipelineBuilder|\Vherbaut\LaravelPipelineJobs\PipelineDefinition> $jobs = [])
 * @method static void listen(class-string $eventClass, array<int, class-string|\Vherbaut\LaravelPipelineJobs\StepDefinition|\Vherbaut\LaravelPipelineJobs\ParallelStepGroup|\Vherbaut\LaravelPipelineJobs\NestedPipeline|\Vherbaut\LaravelPipelineJobs\ConditionalBranch|\Vherbaut\LaravelPipelineJobs\PipelineBuilder|\Vherbaut\LaravelPipelineJobs\PipelineDefinition> $jobs, \Closure|null $send = null)
 * @method static \Vherbaut\LaravelPipelineJobs\ParallelStepGroup parallel(array<int, class-string|\Vherbaut\LaravelPipelineJobs\StepDefinition> $jobs)
 * @method static \Vherbaut\LaravelPipelineJobs\NestedPipeline nest(\Vherbaut\LaravelPipelineJobs\PipelineBuilder|\Vherbaut\LaravelPipelineJobs\PipelineDefinition $pipeline, string|null $name = null)
 * @method static \Vherbaut\LaravelPipelineJobs\ConditionalBranch branch(\Closure $selector, array $branches, string|null $name = null)
 * @method static \Vherbaut\LaravelPipelineJobs\Testing\PipelineFake recording()
 * @method static bool isRecording()
 * @method static array<int, \Vherbaut\LaravelPipelineJobs\Testing\RecordedPipeline> recordedPipelines()
 * @method static void reset()
 * @method static void assertPipelineRan(\Closure|null $callback = null)
 * @method static void assertPipelineRanWith(array<int, string> $expectedJobs)
 * @method static void assertNoPipelinesRan()
 * @method static void assertPipelineRanTimes(int $count)
 * @method static void assertStepExecuted(string $jobClass, int|null $pipelineIndex = null)
 * @method static void assertStepNotExecuted(string $jobClass, int|null $pipelineIndex = null)
 * @method static void assertStepsExecutedInOrder(array<int, string> $expectedJobs, int|null $pipelineIndex = null)
 * @method static void assertContextHas(string $property, mixed $expected, int|null $pipelineIndex = null)
 * @method static void assertContext(\Closure $callback, int|null $pipelineIndex = null)
 * @method static \Vherbaut\LaravelPipelineJobs\Context\PipelineContext|null getRecordedContext(int|null $pipelineIndex = null)
 * @method static \Vherbaut\LaravelPipelineJobs\Context\PipelineContext|null getContextAfterStep(string $jobClass, int|null $pipelineIndex = null)
 * @method static void assertCompensationWasTriggered(int|null $pipelineIndex = null)
 * @method static void assertCompensationNotTriggered(int|null $pipelineIndex = null)
 * @method static void assertCompensationRan(string $jobClass, int|null $pipelineIndex = null)
 * @method static void assertCompensationNotRan(string $jobClass, int|null $pipelineIndex = null)
 * @method static void assertCompensationExecutedInOrder(array $expectedJobs, int|null $pipelineIndex = null)
 * @method static void assertParallelGroupExecuted(array<int, string> $expectedStepClasses, int|null $pipelineIndex = null)
 * @method static void assertNestedPipelineExecuted(array<int, string> $expectedStepClasses, string|null $name = null, int|null $pipelineIndex = null)
 * @method static void assertConditionalBranchExecuted(array<int, string> $expectedKeys, string|null $name = null, int|null $pipelineIndex = null)
 */
class Pipeline extends Facade
{
    /**
     * Replace the bound instance with a PipelineFake for testing.
     *
     * After calling this method, all Pipeline facade calls resolve to
     * the PipelineFake, and no pipeline jobs will actually execute.
     * Follows the Bus::fake() / Queue::fake() pattern.
     *
     * @return PipelineFake The PipelineFake instance now bound in the container.
     */
    public static function fake(): PipelineFake
    {
        $fake = new PipelineFake;

        static::swap($fake);

        return $fake;
    }

    /**
     * Get the fake currently replacing the pipeline entry point.
     *
     * @internal
     *
     * @return PipelineFake|null The active fake, or null outside of faked tests.
     */
    public static function activeFake(): ?PipelineFake
    {
        $instance = static::$resolvedInstance[static::getFacadeAccessor()] ?? null;

        return $instance instanceof PipelineFake ? $instance : null;
    }

    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor(): string
    {
        return JobPipeline::class;
    }
}
