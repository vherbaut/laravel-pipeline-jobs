<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\FailingJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\HookRecorder;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\MergeLog;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\ObserveMergeContextJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\WriteBagAJob;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge\WriteBagBJob;

// A Laravel batch pushes every job on the batch's own connection and
// queue, so per sub step onQueue() / onConnection() and the pipeline
// defaults must be honoured by the way the group is batched.

beforeEach(function (): void {
    MergeLog::reset();
    HookRecorder::reset();
    $this->useDatabaseCacheStore();

    config(['queue.connections.database-alt' => [
        'driver' => 'database',
        'connection' => 'testing',
        'table' => 'jobs_alt',
        'queue' => 'default',
        'retry_after' => 90,
        'after_commit' => false,
    ]]);

    Schema::create('jobs_alt', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

/**
 * Run the outer wrapper that fans the parallel group out.
 *
 * @return void
 */
function fanOutGroup(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096, '--queue' => 'default']);
}

/**
 * Work every queue of both connections until no job is left.
 *
 * @param string $queues Comma separated queues to listen on.
 * @return void
 */
function drainEveryQueue(string $queues): void
{
    for ($pass = 0; $pass < 50 && DB::table('jobs')->count() + DB::table('jobs_alt')->count() > 0; $pass++) {
        foreach (['database', 'database-alt'] as $connection) {
            Artisan::call('queue:work', ['connection' => $connection, '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096, '--queue' => $queues]);
        }
    }
}

it('pushes a sub step on its own queue', function (Closure $make): void {
    $make()->send(new MergeContext)->shouldBeQueued()->run();

    fanOutGroup();

    expect(DB::table('jobs')->orderBy('id')->pluck('queue')->all())->toBe(['pdf', 'default']);

    drainEveryQueue('default,pdf');

    expect(MergeLog::$observed)->toHaveCount(1)
        ->and(MergeLog::$observed[0]->bag)->toBe(['a' => 'A', 'b' => 'B']);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([Step::make(WriteBagAJob::class)->onQueue('pdf'), WriteBagBJob::class]),
        ObserveMergeContextJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([Step::make(WriteBagAJob::class)->onQueue('pdf'), WriteBagBJob::class])
        ->step(ObserveMergeContextJob::class),
]);

it('applies defaultQueue() to the sub steps of a group', function (Closure $make): void {
    $make()->defaultQueue('orders')->send(new MergeContext)->shouldBeQueued()->run();

    fanOutGroup();

    expect(DB::table('jobs')->pluck('queue')->unique()->values()->all())->toBe(['orders']);

    drainEveryQueue('orders,default');

    expect(MergeLog::$observed)->toHaveCount(1);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([WriteBagAJob::class, WriteBagBJob::class]),
        ObserveMergeContextJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([WriteBagAJob::class, WriteBagBJob::class])
        ->step(ObserveMergeContextJob::class),
]);

it('pushes a sub step on its own connection', function (Closure $make): void {
    $make()->send(new MergeContext)->shouldBeQueued()->run();

    fanOutGroup();

    expect(DB::table('jobs_alt')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    drainEveryQueue('default');

    expect(MergeLog::$observed)->toHaveCount(1)
        ->and(MergeLog::$observed[0]->bag)->toBe(['a' => 'A', 'b' => 'B']);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([Step::make(WriteBagAJob::class)->onConnection('database-alt'), WriteBagBJob::class]),
        ObserveMergeContextJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([Step::make(WriteBagAJob::class)->onConnection('database-alt'), WriteBagBJob::class])
        ->step(ObserveMergeContextJob::class),
]);

it('sees a failure raised in any of the batches of a split group', function (Closure $make): void {
    $make()
        ->onFailure(static function (): void {
            HookRecorder::$fired[] = 'onFailure';
        })
        ->send(new MergeContext)
        ->shouldBeQueued()
        ->run();

    drainEveryQueue('default,pdf');

    expect(HookRecorder::$fired)->toBe(['onFailure'])
        ->and(MergeLog::$observed)->toBe([]);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([Step::make(FailingJob::class)->onQueue('pdf'), WriteBagBJob::class]),
        ObserveMergeContextJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([Step::make(FailingJob::class)->onQueue('pdf'), WriteBagBJob::class])
        ->step(ObserveMergeContextJob::class),
]);

it('applies defaultConnection() to the sub steps of a group', function (Closure $make): void {
    $make()->defaultConnection('database-alt')->send(new MergeContext)->shouldBeQueued()->run();

    fanOutGroup();

    expect(DB::table('jobs_alt')->count())->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0);

    drainEveryQueue('default');

    expect(MergeLog::$observed)->toHaveCount(1)
        ->and(MergeLog::$observed[0]->bag)->toBe(['a' => 'A', 'b' => 'B']);
})->with([
    'array API' => fn (): PipelineBuilder => JobPipeline::make([
        JobPipeline::parallel([WriteBagAJob::class, WriteBagBJob::class]),
        ObserveMergeContextJob::class,
    ]),
    'fluent API' => fn (): PipelineBuilder => JobPipeline::make()
        ->parallel([WriteBagAJob::class, WriteBagBJob::class])
        ->step(ObserveMergeContextJob::class),
]);
