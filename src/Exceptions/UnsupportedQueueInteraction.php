<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Exceptions;

/**
 * Thrown when a step uses a queue interaction that pipelines do not support.
 */
class UnsupportedQueueInteraction extends PipelineException
{
    /**
     * Create an exception for a step that called release().
     *
     * @param string $stepClass Fully qualified class name of the step.
     * @return self
     */
    public static function release(string $stepClass): self
    {
        return new self("Step [{$stepClass}] called release(), which is not supported inside a pipeline. Throw an exception and configure retry() and backoff() on the step instead.");
    }
}
