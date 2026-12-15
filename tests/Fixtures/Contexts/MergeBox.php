<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts;

/**
 * Plain object held by MergeContext to observe object mutation merging.
 */
final class MergeBox
{
    public string $state = 'initial';
}
