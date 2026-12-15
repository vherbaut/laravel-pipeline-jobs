<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\AppendItemAJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\AppendItemBJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\ClearNoteJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\IncrementMergeCountJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\MergeLog;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\MutateBoxJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\NoopMergeJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\ObserveMergeContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\SetHiddenJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\SetSecretJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\WriteBagAJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\WriteBagBJob;

// A parallel group must merge its sub steps identically in sync and queued
// mode, through the array API and the fluent API.

beforeEach(function (): void {
    MergeLog::reset();
    $this->useDatabaseCacheStore(serializableClasses: false);
});

dataset('merge modes', ['sync', 'queued', 'recording']);
dataset('merge apis', ['array', 'fluent']);

/**
 * Run a parallel group followed by an observer step and return the context the observer received.
 *
 * @param Closure $drain Drains the queue in queued mode.
 * @param array<int, string> $subSteps Sub step classes of the group.
 * @param string $mode One of "sync", "queued" or "recording".
 * @param string $api Either "array" or "fluent".
 * @return MergeContext
 */
function runMergeGroup(Closure $drain, array $subSteps, string $mode, string $api): MergeContext
{
    $builder = $api === 'array'
        ? JobPipeline::make([JobPipeline::parallel($subSteps), ObserveMergeContextJob::class])
        : JobPipeline::make()->parallel($subSteps)->step(ObserveMergeContextJob::class);

    $builder->send(new MergeContext);

    if ($mode === 'queued') {
        $builder->shouldBeQueued()->run();
        $drain();
    } elseif ($mode === 'recording') {
        Pipeline::fake()->recording();
        $builder->run();
    } else {
        $builder->run();
    }

    return end(MergeLog::$observed);
}

it('merges string keys written by two sub steps', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [WriteBagAJob::class, WriteBagBJob::class], $mode, $api);

    expect($context->bag)->toBe(['a' => 'A', 'b' => 'B']);
})->with('merge modes')->with('merge apis');

it('concatenates list elements appended by two sub steps in declaration order', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [AppendItemAJob::class, AppendItemBJob::class], $mode, $api);

    expect($context->items)->toBe(['item-a', 'item-b']);
})->with('merge modes')->with('merge apis');

it('keeps an object mutated by one sub step when a sibling leaves it untouched', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [MutateBoxJob::class, NoopMergeJob::class], $mode, $api);

    expect($context->box->state)->toBe('mutated');
})->with('merge modes')->with('merge apis');

it('merges protected and private properties written by a sub step', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [SetSecretJob::class, SetHiddenJob::class, NoopMergeJob::class], $mode, $api);

    expect($context->secret())->toBe('changed')
        ->and($context->hidden())->toBe('changed');
})->with('merge modes')->with('merge apis');

it('gives each sub step an isolated copy of the context', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [WriteBagAJob::class, ObserveMergeContextJob::class], $mode, $api);

    // The observer inside the group does not see its sibling's write...
    expect(MergeLog::$observed[0]->bag)->toBe([])
        // ...but the step after the group sees the merged result.
        ->and($context->bag)->toBe(['a' => 'A']);
})->with('merge modes')->with('merge apis');

it('applies the same counter semantics in both modes', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [IncrementMergeCountJob::class, IncrementMergeCountJob::class], $mode, $api);

    expect($context->count)->toBe(1);
})->with('merge modes')->with('merge apis');

it('ignores a null write in both modes', function (string $mode, string $api): void {
    $context = runMergeGroup(fn () => $this->drainQueue(), [ClearNoteJob::class], $mode, $api);

    expect($context->note)->toBe('keep');
})->with('merge modes')->with('merge apis');

it('keeps updating the context instance passed to send() through a sync parallel group', function (string $mode, string $api): void {
    if ($mode === 'recording') {
        Pipeline::fake()->recording();
    }

    $context = new MergeContext;

    $builder = $api === 'array'
        ? JobPipeline::make([JobPipeline::parallel([WriteBagAJob::class, WriteBagBJob::class]), AppendItemAJob::class])
        : JobPipeline::make()->parallel([WriteBagAJob::class, WriteBagBJob::class])->step(AppendItemAJob::class);

    $returned = $builder->send($context)->run();

    expect($returned)->toBe($context)
        ->and($context->bag)->toBe(['a' => 'A', 'b' => 'B'])
        ->and($context->items)->toBe(['item-a']);
})->with(['sync', 'recording'])->with('merge apis');

it('merges the sub steps that succeeded around a skipped failure', function (string $mode, string $api): void {
    $subSteps = [AppendItemAJob::class, FailingJob::class, AppendItemBJob::class];

    $builder = $api === 'array'
        ? JobPipeline::make([JobPipeline::parallel($subSteps), ObserveMergeContextJob::class])
        : JobPipeline::make()->parallel($subSteps)->step(ObserveMergeContextJob::class);

    $builder->onFailure(FailStrategy::SkipAndContinue)->send(new MergeContext);

    if ($mode === 'queued') {
        $builder->shouldBeQueued()->run();
        $this->drainQueue();
    } else {
        if ($mode === 'recording') {
            Pipeline::fake()->recording();
        }

        $builder->run();
    }

    expect(end(MergeLog::$observed)->items)->toBe(['item-a', 'item-b']);
})->with('merge modes')->with('merge apis');
