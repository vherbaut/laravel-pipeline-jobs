<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs;

use Closure;
use Illuminate\Queue\InteractsWithQueue;

final class QueueInteractingJob
{
    use InteractsWithQueue;

    /** @var Closure(self): void|null */
    public static ?Closure $interaction = null;

    public static int $attempts = 0;

    /**
     * Run the queue interaction configured by the test.
     *
     * @return void
     */
    public function handle(): void
    {
        self::$attempts++;

        if (self::$interaction !== null) {
            (self::$interaction)($this);
        }
    }
}
