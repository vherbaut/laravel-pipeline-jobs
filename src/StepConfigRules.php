<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs;

use Vherbaut\LaravelPipelineJobs\Exceptions\InvalidPipelineDefinition;

/**
 * Validation rules shared by every way of configuring a step.
 *
 * Called by the StepDefinition mutators (array API, Step::make()) and by
 * the PipelineBuilder per step and default methods (fluent API), so both
 * APIs reject the same values with the same message.
 *
 * @internal
 */
final class StepConfigRules
{
    /**
     * Reject an empty queue name.
     *
     * @param string $queue The queue name to validate.
     * @param string $method The public method the value was passed to, named in the message.
     * @return void
     *
     * @throws InvalidPipelineDefinition When the queue name is empty.
     */
    public static function queue(string $queue, string $method = 'onQueue'): void
    {
        if ($queue === '') {
            throw new InvalidPipelineDefinition("Queue name passed to {$method}() cannot be empty.");
        }
    }

    /**
     * Reject an empty connection name.
     *
     * @param string $connection The connection name to validate.
     * @param string $method The public method the value was passed to, named in the message.
     * @return void
     *
     * @throws InvalidPipelineDefinition When the connection name is empty.
     */
    public static function connection(string $connection, string $method = 'onConnection'): void
    {
        if ($connection === '') {
            throw new InvalidPipelineDefinition("Connection name passed to {$method}() cannot be empty.");
        }
    }

    /**
     * Reject a negative retry count.
     *
     * @param int $retry The retry count to validate.
     * @return void
     *
     * @throws InvalidPipelineDefinition When the retry count is negative.
     */
    public static function retry(int $retry): void
    {
        if ($retry < 0) {
            throw new InvalidPipelineDefinition('retry must be a non-negative integer, got '.$retry.'.');
        }
    }

    /**
     * Reject a negative backoff delay.
     *
     * @param int $backoff The backoff delay in seconds to validate.
     * @return void
     *
     * @throws InvalidPipelineDefinition When the backoff delay is negative.
     */
    public static function backoff(int $backoff): void
    {
        if ($backoff < 0) {
            throw new InvalidPipelineDefinition('backoff must be a non-negative integer, got '.$backoff.'.');
        }
    }

    /**
     * Reject a timeout lower than one second.
     *
     * @param int $timeout The timeout in seconds to validate.
     * @return void
     *
     * @throws InvalidPipelineDefinition When the timeout is lower than 1.
     */
    public static function timeout(int $timeout): void
    {
        if ($timeout < 1) {
            throw new InvalidPipelineDefinition('timeout must be a positive integer (>= 1), got '.$timeout.'.');
        }
    }
}
