<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\PipelineConcurrencyGate;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\CompensateJobB;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\SleepingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobB;

beforeEach(function (): void {
    if (! extension_loaded('pcntl') || ! extension_loaded('posix')) {
        $this->markTestSkipped('Job timeouts require the pcntl and posix extensions.');
    }

    $this->directory = sys_get_temp_dir().'/pipeline-timeout-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    touch("{$this->directory}/queue.sqlite");

    config()->set('database.connections.testing.database', "{$this->directory}/queue.sqlite");
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file', ['driver' => 'file', 'path' => "{$this->directory}/cache"]);
    DB::purge('testing');
    Cache::forgetDriver('file');
    $this->defineDatabaseMigrations();

    TrackExecutionJob::$executionOrder = [];
    CompensateJobA::$executed = [];
    CompensateJobA::$onHandle = null;
    CompensateJobB::$executed = [];
    CompensateJobB::$onHandle = null;
});

afterEach(function (): void {
    if (isset($this->directory)) {
        DB::purge('testing');
        (new Filesystem)->deleteDirectory($this->directory);
    }
});

/**
 * Run a real daemon worker in a forked process until the timeout signal kills it.
 *
 * @return void
 */
function workUntilKilledByTimeout(): void
{
    DB::disconnect('testing');
    $workerPid = pcntl_fork();

    if ($workerPid === 0) {
        ob_start();
        // The forked worker inherits the memory of the whole test run: lift
        // the default 128 MB worker threshold so it does not stop early.
        app(Kernel::class)->call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
        posix_kill(getmypid(), SIGKILL);
    }

    pcntl_waitpid($workerPid, $status);
}

dataset('timeout pipelines', [
    'array API' => [fn (): PipelineBuilder => JobPipeline::make([
        Step::make(TrackExecutionJobA::class)->withCompensation(CompensateJobA::class),
        Step::make(SleepingJob::class)->timeout(1),
        TrackExecutionJobB::class,
    ])],
    'fluent API' => [fn (): PipelineBuilder => JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(SleepingJob::class)->timeout(1)
        ->step(TrackExecutionJobB::class)],
]);

it('compensates completed steps when a step times out', function (Closure $makeBuilder): void {
    $makeBuilder()->onFailure(FailStrategy::StopAndCompensate)->send(new SimpleContext)->shouldBeQueued()->run();

    workUntilKilledByTimeout();
    $this->drainQueue();

    expect(DB::table('failed_jobs')->value('exception'))->toContain(TimeoutExceededException::class)
        ->and(CompensateJobA::$executed)->toBe([CompensateJobA::class])
        ->and(TrackExecutionJob::$executionOrder)->toBe([]);
})->with('timeout pipelines');

it('calls the failure hooks and callbacks once when a step times out', function (): void {
    $logFile = "{$this->directory}/callbacks.log";

    $onStepFailed = static function () use ($logFile): void {
        file_put_contents($logFile, "onStepFailed\n", FILE_APPEND);
    };
    $onFailure = static function () use ($logFile): void {
        file_put_contents($logFile, "onFailure\n", FILE_APPEND);
    };
    $onComplete = static function () use ($logFile): void {
        file_put_contents($logFile, "onComplete\n", FILE_APPEND);
    };

    JobPipeline::make()
        ->step(SleepingJob::class)->timeout(1)
        ->onStepFailed($onStepFailed)
        ->onFailure($onFailure)
        ->onComplete($onComplete)
        ->shouldBeQueued()
        ->run();

    workUntilKilledByTimeout();

    expect(is_file($logFile) ? file_get_contents($logFile) : '')->toBe("onStepFailed\nonFailure\nonComplete\n");
});

it('releases the concurrency slot when a step times out', function (): void {
    JobPipeline::make()
        ->step(SleepingJob::class)->timeout(1)
        ->maxConcurrent('timeout', limit: 1)
        ->shouldBeQueued()
        ->run();

    workUntilKilledByTimeout();

    expect((int) Cache::get(PipelineConcurrencyGate::cacheKey('timeout')))->toBe(0);
});

it('skips a timed out step under SkipAndContinue', function (): void {
    JobPipeline::make()
        ->step(SleepingJob::class)->timeout(1)
        ->step(TrackExecutionJobB::class)
        ->onFailure(FailStrategy::SkipAndContinue)
        ->shouldBeQueued()
        ->run();

    workUntilKilledByTimeout();
    $this->drainQueue();

    expect(TrackExecutionJob::$executionOrder)->toBe([TrackExecutionJobB::class]);
});

it('compensates steps that ran inline in the timed out worker', function (): void {
    JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)->timeout(1)
        ->step(TrackExecutionJobB::class)->compensateWith(CompensateJobB::class)->sync()
        ->step(SleepingJob::class)->sync()
        ->onFailure(FailStrategy::StopAndCompensate)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    workUntilKilledByTimeout();
    $this->drainQueue();

    expect(CompensateJobB::$executed)->toBe([CompensateJobB::class])
        ->and(CompensateJobA::$executed)->toBe([CompensateJobA::class]);
});

it('releases the concurrency slot when a parallel sub step times out', function (): void {
    JobPipeline::make([
        JobPipeline::parallel([Step::make(SleepingJob::class)->timeout(1), TrackExecutionJobA::class]),
    ])
        ->maxConcurrent('parallel-timeout', limit: 1)
        ->shouldBeQueued()
        ->run();

    workUntilKilledByTimeout();
    $this->drainQueue();

    expect((int) Cache::get(PipelineConcurrencyGate::cacheKey('parallel-timeout')))->toBe(0);
});

it('compensates only once when a step throws', function (): void {
    JobPipeline::make()
        ->step(TrackExecutionJobA::class)->compensateWith(CompensateJobA::class)
        ->step(FailingJob::class)
        ->onFailure(FailStrategy::StopAndCompensate)
        ->send(new SimpleContext)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect(CompensateJobA::$executed)->toBe([CompensateJobA::class]);
});

it('releases the concurrency slot when the pipeline ends with a parallel group', function (): void {
    JobPipeline::make([JobPipeline::parallel([TrackExecutionJobA::class, TrackExecutionJobB::class])])
        ->maxConcurrent('parallel-tail', limit: 1)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect((int) Cache::get(PipelineConcurrencyGate::cacheKey('parallel-tail')))->toBe(0);
});

it('releases the concurrency slot when a branch selector fails', function (FailStrategy $strategy): void {
    $selector = static function (): string {
        return 'unknown';
    };

    JobPipeline::make([Step::branch($selector, ['known' => TrackExecutionJobA::class])])
        ->onFailure($strategy)
        ->maxConcurrent('selector', limit: 1)
        ->shouldBeQueued()
        ->run();

    $this->drainQueue();

    expect((int) Cache::get(PipelineConcurrencyGate::cacheKey('selector')))->toBe(0);
})->with([
    'stop' => FailStrategy::StopImmediately,
    'skip' => FailStrategy::SkipAndContinue,
]);
