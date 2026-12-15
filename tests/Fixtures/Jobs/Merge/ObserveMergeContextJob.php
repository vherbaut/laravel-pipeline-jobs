<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge;

use Vherbaut\LaravelPipelineJobs\Concerns\InteractsWithPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;

/**
 * Records a copy of the context it receives into MergeLog::$observed.
 */
final class ObserveMergeContextJob
{
    use InteractsWithPipeline;

    /**
     * Snapshot the received context.
     *
     * @return void
     */
    public function handle(): void
    {
        $context = $this->pipelineContext();

        if ($context instanceof MergeContext) {
            MergeLog::$observed[] = unserialize(serialize($context));
        }
    }
}
