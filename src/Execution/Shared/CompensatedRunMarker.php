<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Execution\Shared;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cache marker recording that a queued run has been compensated.
 *
 * Set when the compensation of a queued run under StopAndCompensate is
 * dispatched (or run inline). A forward job of that run replayed later,
 * typically with `queue:retry`, finds the marker and stops instead of
 * resuming a saga that was already rolled back. The marker lives in the
 * default cache store for MARKER_TTL seconds; a replay after that delay is
 * no longer detected.
 *
 * @internal
 */
final class CompensatedRunMarker
{
    /**
     * Lifetime of the marker in seconds (7 days).
     */
    public const MARKER_TTL = 604800;

    /**
     * Record that the given run has been compensated.
     *
     * A cache failure is logged and swallowed: it must not hide the step
     * failure that triggered the compensation.
     *
     * @param string $pipelineId The identifier of the compensated run.
     * @return void
     */
    public static function mark(string $pipelineId): void
    {
        try {
            Cache::put(self::key($pipelineId), true, self::MARKER_TTL);
        } catch (Throwable $exception) {
            Log::warning('Pipeline compensated marker could not be stored', [
                'pipelineId' => $pipelineId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Tell whether a forward job of the given run must be skipped, logging a warning when it does.
     *
     * @param string $pipelineId The identifier of the run the job belongs to.
     * @param string $jobClass The class of the job about to run, for the log entry.
     * @return bool True when the run was compensated and the job must not run.
     */
    public static function skipsReplay(string $pipelineId, string $jobClass): bool
    {
        if (Cache::get(self::key($pipelineId)) !== true) {
            return false;
        }

        Log::warning('Pipeline job skipped: the run was already compensated', [
            'pipelineId' => $pipelineId,
            'jobClass' => $jobClass,
        ]);

        return true;
    }

    /**
     * Build the cache key of a run's marker.
     *
     * @param string $pipelineId The identifier of the run.
     * @return string
     */
    private static function key(string $pipelineId): string
    {
        return "pipeline:{$pipelineId}:compensated";
    }
}
