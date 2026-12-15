<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Exceptions;

/**
 * Thrown when a pipeline context cannot be serialized or deserialized.
 */
class ContextSerializationFailed extends PipelineException
{
    /**
     * Create an exception for a non-serializable property on a context class.
     *
     * @param string $className The fully qualified class name of the context.
     * @param string $propertyName The name of the property that failed validation.
     * @param string $reason A human-readable explanation of why the property is not serializable.
     */
    public static function forProperty(string $className, string $propertyName, string $reason): self
    {
        return new self(
            "Property \"{$propertyName}\" on context \"{$className}\" is not serializable: {$reason}",
        );
    }

    /**
     * Create an exception for a parallel sub-step context that cannot be read back from the cache at fan-in.
     *
     * @param string $pipelineId The enclosing pipeline run identifier.
     * @param int $groupIndex The outer position of the parallel group.
     * @param int $subStepIndex The zero-based declaration-order index of the sub-step.
     * @return self
     */
    public static function forUnreadableParallelContext(string $pipelineId, int $groupIndex, int $subStepIndex): self
    {
        return new self(
            "Pipeline [{$pipelineId}] parallel group at position {$groupIndex}: the context persisted by sub-step {$subStepIndex} could not be read back from the cache. Parallel groups need a cache store shared by every worker.",
        );
    }
}
