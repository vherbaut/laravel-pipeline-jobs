<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Events\PipelineStepFailed;
use Vherbaut\LaravelPipelineJobs\Exceptions\StepExecutionFailed;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\HookRecorder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\WriteBagBJob;

// PipelineStepFailed and onStepFailed must carry the exception the
// failing sub step threw, identically in sync and queued mode.

beforeEach(function (): void {
    HookRecorder::reset();
    $this->useDatabaseCacheStore(serializableClasses: false);
    $this->ignoreArgs = ini_get('zend.exception_ignore_args');
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', $this->ignoreArgs);
});

it('hands the sub step exception to PipelineStepFailed and onStepFailed', function (string $mode, Closure $make): void {
    // Production php.ini: traces carry no arguments, the exception serializes.
    ini_set('zend.exception_ignore_args', '1');

    Event::listen(PipelineStepFailed::class, static function (PipelineStepFailed $event): void {
        HookRecorder::$fired[] = 'event:'.$event->exception::class.':'.$event->exception->getMessage().':'.$event->stepClass;
    });

    $builder = $make()
        ->dispatchEvents()
        ->onStepFailed(static function ($step, $context, Throwable $exception): void {
            HookRecorder::$fired[] = 'hook:'.$exception::class.':'.$exception->getMessage();
        })
        ->send(new MergeContext);

    if ($mode === 'queued') {
        $builder->shouldBeQueued()->run();
        $this->drainQueue();
    } else {
        try {
            $builder->run();
        } catch (Throwable) {
        }
    }

    expect(HookRecorder::$fired)->toEqualCanonicalizing([
        'event:'.RuntimeException::class.':Job failed intentionally:'.FailingJob::class,
        'hook:'.RuntimeException::class.':Job failed intentionally',
    ]);
})->with(['sync', 'queued'])->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([JobPipeline::parallel([FailingJob::class, WriteBagBJob::class])]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->parallel([FailingJob::class, WriteBagBJob::class]),
]);

it('fires PipelineStepFailed for a skipped sub step failure in both modes', function (string $mode, Closure $make): void {
    Event::listen(PipelineStepFailed::class, static function (PipelineStepFailed $event): void {
        HookRecorder::$fired[] = 'event:'.$event->exception->getMessage().':'.$event->stepClass;
    });

    $builder = $make()
        ->dispatchEvents()
        ->onFailure(FailStrategy::SkipAndContinue)
        ->send(new MergeContext);

    if ($mode === 'queued') {
        $builder->shouldBeQueued()->run();
        $this->drainQueue();
    } else {
        $builder->run();
    }

    expect(HookRecorder::$fired)->toBe(['event:Job failed intentionally:'.FailingJob::class]);
})->with(['sync', 'queued'])->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([JobPipeline::parallel([FailingJob::class, WriteBagBJob::class])]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->parallel([FailingJob::class, WriteBagBJob::class]),
]);

it('keeps the sub step message when its exception cannot be serialized', function (Closure $make): void {
    // Development php.ini: trace arguments include closures, serialize() fails.
    ini_set('zend.exception_ignore_args', '0');

    Event::listen(PipelineStepFailed::class, static function (PipelineStepFailed $event): void {
        HookRecorder::$fired[] = $event->exception::class.':'.$event->exception->getMessage().':'.$event->stepClass;
    });

    $make()->dispatchEvents()->send(new MergeContext)->shouldBeQueued()->run();
    $this->drainQueue();

    expect(HookRecorder::$fired)->toBe([StepExecutionFailed::class.':Job failed intentionally:'.FailingJob::class]);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([JobPipeline::parallel([FailingJob::class, WriteBagBJob::class])]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()->parallel([FailingJob::class, WriteBagBJob::class]),
]);
