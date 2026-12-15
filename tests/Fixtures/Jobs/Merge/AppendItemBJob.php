<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge;

use Vherbaut\LaravelPipelineJobs\Concerns\InteractsWithPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;

/**
 * Appends one element to the items list.
 */
final class AppendItemBJob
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
            $context->items[] = 'item-b';
        }
    }
}
