<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Tests\Fixtures\Contexts;

use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;

/**
 * Context exercising every parallel merge rule: arrays, lists, objects, visibility, counters and nulls.
 */
class MergeContext extends PipelineContext
{
    /** @var array<string, mixed> */
    public array $bag = [];

    /** @var array<int, string> */
    public array $items = [];

    public MergeBox $box;

    public int $count = 0;

    public ?string $note = 'keep';

    protected string $secret = 'initial';

    private string $hidden = 'initial';

    /**
     * Create the context with a fresh box.
     *
     * @return void
     */
    public function __construct()
    {
        $this->box = new MergeBox;
    }

    /**
     * Get the protected value.
     *
     * @return string
     */
    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * Set the protected value.
     *
     * @param string $value The new value.
     * @return void
     */
    public function setSecret(string $value): void
    {
        $this->secret = $value;
    }

    /**
     * Get the private value.
     *
     * @return string
     */
    public function hidden(): string
    {
        return $this->hidden;
    }

    /**
     * Set the private value.
     *
     * @param string $value The new value.
     * @return void
     */
    public function setHidden(string $value): void
    {
        $this->hidden = $value;
    }
}
