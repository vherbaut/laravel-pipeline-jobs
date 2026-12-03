<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs;

final class SleepingJob
{
    /**
     * Outlive the one second timeout configured by the timeout tests.
     *
     * @return void
     */
    public function handle(): void
    {
        sleep(10);
    }
}
