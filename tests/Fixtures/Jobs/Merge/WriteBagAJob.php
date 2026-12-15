<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge;

use Vherbaut\LaravelPipelineJobs\Concerns\InteractsWithPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;

/**
 * Writes the string key bag['a'].
 */
final class WriteBagAJob
{
    use InteractsWithPipeline;

    /**
     * Run the step against the MergeContext.
     *
     * @return void
     */
    public function handle(): void
    {
        $context = $this->pipelineContext();

        if ($context instanceof MergeContext) {
            $context->bag['a'] = 'A';
        }
    }
}
