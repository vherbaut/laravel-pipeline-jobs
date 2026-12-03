<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs;

use Closure;
use Illuminate\Queue\InteractsWithQueue;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Contracts\CompensableJob;

final class QueueInteractingCompensation implements CompensableJob
{
    use InteractsWithQueue;

    /** @var Closure(self): void|null */
    public static ?Closure $interaction = null;

    /**
     * Run the queue interaction configured by the test.
     *
     * @param PipelineContext $context The pipeline context.
     * @return void
     */
    public function compensate(PipelineContext $context): void
    {
        if (self::$interaction !== null) {
            (self::$interaction)($this);
        }
    }
}
