<?php

declare(strict_types=1);

use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Cache;
use Vherbaut\LaravelPipelineJobs\Context\PipelineManifest;
use Vherbaut\LaravelPipelineJobs\Exceptions\ContextSerializationFailed;
use Vherbaut\LaravelPipelineJobs\Execution\ParallelStepJob;
use Vherbaut\LaravelPipelineJobs\Execution\Queued\QueuedParallelBatchCoordinator;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\EnrichContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\IncrementCountJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\ReadContextJob;

// The Laravel 13 skeleton ships `cache.serializable_classes = false`,
// so a cache store refuses to rebuild objects. The parallel fan-in must not
// depend on the cache unserializing a PipelineContext object.

beforeEach(function (): void {
    ReadContextJob::$readName = null;
    ReadContextJob::$readCount = null;
    $this->useDatabaseCacheStore(serializableClasses: false);
});

it('keeps sub step writes through a database cache that refuses objects (array API)', function (): void {
    JobPipeline::make([
        JobPipeline::parallel([EnrichContextJob::class, IncrementCountJob::class]),
        ReadContextJob::class,
    ])
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(ReadContextJob::$readName)->toBe('enriched')
        ->and(ReadContextJob::$readCount)->toBe(1);
});

it('keeps sub step writes through a database cache that refuses objects (fluent API)', function (): void {
    JobPipeline::make()
        ->parallel([EnrichContextJob::class, IncrementCountJob::class])
        ->step(ReadContextJob::class)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(ReadContextJob::$readName)->toBe('enriched')
        ->and(ReadContextJob::$readCount)->toBe(1);
});

it('fails loudly at fan in when a cached sub step context cannot be read back', function (mixed $unreadable): void {
    $manifest = PipelineManifest::create(
        stepClasses: [['type' => 'parallel', 'classes' => [EnrichContextJob::class]], ReadContextJob::class],
        context: new SimpleContext,
    );

    Cache::put(ParallelStepJob::succeededCacheKey($manifest->pipelineId, 0, 0), true, 60);
    Cache::put(ParallelStepJob::contextCacheKey($manifest->pipelineId, 0, 0), $unreadable, 60);

    $batch = Mockery::mock(Batch::class);
    $batch->shouldReceive('hasFailures')->andReturn(false);

    expect(fn () => QueuedParallelBatchCoordinator::finalize(
        $batch,
        $manifest,
        new SimpleContext,
        $manifest->pipelineId,
        0,
        [EnrichContextJob::class],
        1,
    ))->toThrow(ContextSerializationFailed::class);
})->with([
    'a string that is not a serialized context' => ['not a serialized context'],
    'a serialized value that is not a context' => [serialize(['name' => 'enriched'])],
]);
