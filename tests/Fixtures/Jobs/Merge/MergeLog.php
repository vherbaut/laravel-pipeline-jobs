<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Jobs\Merge;

use Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts\MergeContext;

/**
 * Static recorder shared by the merge fixture jobs.
 */
final class MergeLog
{
    /** @var array<int, string> */
    public static array $entries = [];

    /** @var array<int, MergeContext> */
    public static array $observed = [];

    /**
     * Clear every recorded entry.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$entries = [];
        self::$observed = [];
    }
}
