<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs;

use Vherbaut\LaravelPipelineJobs\Concerns\InteractsWithPipeline;
use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\SimpleContext;

/**
 * Step that leaves the context non-serializable by storing a closure in an array property.
 */
final class PutClosureInContextJob
{
    use InteractsWithPipeline;

    /**
     * Store a closure under SimpleContext::$tags['callback'].
     *
     * @return void
     */
    public function handle(): void
    {
        $context = $this->pipelineContext();

        if ($context instanceof SimpleContext) {
            $context->tags['callback'] = static fn (): int => 1;
        }
    }
}
