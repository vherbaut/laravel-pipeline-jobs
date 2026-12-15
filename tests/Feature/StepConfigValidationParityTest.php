<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Exceptions\InvalidPipelineDefinition;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\TrackExecutionJobA;

// The array API (Step::make() mutators) must reject the same
// invalid per step configuration as the fluent builder, with the same
// exception and the same message.

dataset('invalid step configurations', [
    'onQueue("")' => ['onQueue', '', 'Queue name passed to onQueue() cannot be empty.'],
    'onConnection("")' => ['onConnection', '', 'Connection name passed to onConnection() cannot be empty.'],
    'retry(-1)' => ['retry', -1, 'retry must be a non-negative integer, got -1.'],
    'backoff(-1)' => ['backoff', -1, 'backoff must be a non-negative integer, got -1.'],
    'timeout(0)' => ['timeout', 0, 'timeout must be a positive integer (>= 1), got 0.'],
]);

it('rejects an invalid per step configuration through the fluent API', function (string $method, string|int $value, string $message): void {
    expect(fn () => JobPipeline::make()->step(TrackExecutionJobA::class)->{$method}($value))
        ->toThrow(InvalidPipelineDefinition::class, $message);
})->with('invalid step configurations');

it('rejects an invalid per step configuration through the array API', function (string $method, string|int $value, string $message): void {
    expect(fn () => Step::make(TrackExecutionJobA::class)->{$method}($value))
        ->toThrow(InvalidPipelineDefinition::class, $message);
})->with('invalid step configurations');
