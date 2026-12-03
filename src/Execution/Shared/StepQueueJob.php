<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Execution\Shared;

use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\ManuallyFailedException;
use Throwable;
use Vherbaut\LaravelPipelineJobs\Exceptions\UnsupportedQueueInteraction;

/**
 * Queue job stand-in recording what a step asks of the queue.
 *
 * A step is not a queued job itself, so without this stand-in the fail() and
 * release() methods of InteractsWithQueue are silent no-ops and the step is
 * reported as completed.
 *
 * @internal
 */
final class StepQueueJob extends Job
{
    private ?Throwable $failure = null;

    /**
     * Attach a fresh stand-in to a step that uses InteractsWithQueue.
     *
     * @param object $step The resolved step instance.
     * @return self|null The attached stand-in, or null when the step does not interact with the queue.
     */
    public static function attachTo(object $step): ?self
    {
        if (! in_array(InteractsWithQueue::class, class_uses_recursive($step), true)) {
            return null;
        }

        $queueJob = new self;
        $step->job = $queueJob;

        return $queueJob;
    }

    /**
     * Throw when the step asked to be failed or released.
     *
     * @param string $stepClass Fully qualified class name of the step.
     * @return void
     * @throws Throwable The exception given to fail(), or UnsupportedQueueInteraction after a release().
     */
    public function throwIfInterrupted(string $stepClass): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->isReleased()) {
            throw UnsupportedQueueInteraction::release($stepClass);
        }
    }

    /**
     * Record the failure requested by the step.
     *
     * @param Throwable|null $e The exception given by the step.
     * @return void
     */
    public function fail($e = null): void
    {
        $this->markAsFailed();

        $this->failure = $e ?? new ManuallyFailedException;
    }

    /**
     * Get the number of times the step has been attempted on the queue.
     *
     * @return int
     */
    public function attempts(): int
    {
        return 1;
    }

    /**
     * Get the job identifier.
     *
     * @return string
     */
    public function getJobId(): string
    {
        return '';
    }

    /**
     * Get the raw body of the job.
     *
     * @return string
     */
    public function getRawBody(): string
    {
        return '{}';
    }
}
