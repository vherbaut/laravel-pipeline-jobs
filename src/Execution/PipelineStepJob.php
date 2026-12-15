<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Execution;

use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;
use ReflectionProperty;
use Throwable;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Context\PipelineManifest;
use Vherbaut\LaravelPipelineJobs\Enums\FailStrategy;
use Vherbaut\LaravelPipelineJobs\Exceptions\ContextSerializationFailed;
use Vherbaut\LaravelPipelineJobs\Exceptions\StepExecutionFailed;
use Vherbaut\LaravelPipelineJobs\Execution\Queued\QueuedCompensationDispatcher;
use Vherbaut\LaravelPipelineJobs\Execution\Queued\QueuedConditionalBranchHandler;
use Vherbaut\LaravelPipelineJobs\Execution\Queued\QueuedParallelBatchCoordinator;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\CompensatedRunMarker;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\PipelineConcurrencyGate;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\PipelineEventDispatcher;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\StepConditionEvaluator;
use Vherbaut\LaravelPipelineJobs\Execution\Shared\StepInvoker;
use Vherbaut\LaravelPipelineJobs\Execution\Sync\SyncCompensationRunner;
use Vherbaut\LaravelPipelineJobs\StepDefinition;

/**
 * Internal queued wrapper that executes a single pipeline step and chains the next.
 *
 * Not part of the public API. Carries the full PipelineManifest in its
 * serialized payload so the executor can resume from any step on any
 * worker. After handling the current step successfully, the job mutates
 * the manifest (markStepCompleted + advanceStep) and self-dispatches the
 * next PipelineStepJob until the pipeline is complete. Failures are logged
 * with pipeline context and rethrown so Laravel's native queue failure
 * handling (failed_jobs, retry, failed()) fires for the wrapper job.
 *
 * When the manifest's failStrategy is StopAndCompensate, the wrapper job
 * also dispatches a Bus::chain() of CompensationStepJob instances in
 * reverse order of the completed steps before rethrowing, so each
 * compensation runs on a fresh worker with standard Laravel retry.
 *
 * Each next-step dispatch consults `stepConfigs[nextIndex]` to select
 * queue, connection, and sync-vs-async mode via `dispatchNextStep()`. When
 * the upcoming step is marked sync, the helper calls `dispatch_sync` so the
 * inline wrapper runs in the current worker's process before `handle()` returns.
 *
 * The step invocation is wrapped in an in-process retry loop driven by
 * `stepConfigs[currentStepIndex]`. When `retry > 0`, a failed `handle()` is
 * re-invoked up to `retry` additional times with `sleep($backoff)` between
 * attempts; the final attempt's exception propagates into the FailStrategy
 * branching. The wrapper's native `$tries` remains locked to 1 — retry is
 * SEMANTIC, not structural. The `timeout` value is applied at dispatch time
 * on the wrapper's public `$timeout` property (see `dispatchNextStep()` and
 * QueuedExecutor::dispatchFirstStep()).
 *
 * @internal
 */
final class PipelineStepJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Maximum number of attempts for this wrapper job.
     *
     * Locked to 1 so a worker crash between a successful step and the recursive
     * dispatch cannot cause the already-succeeded step to re-execute under
     * Laravel's default retry policy.
     *
     * @var int
     */
    public int $tries = 1;

    /**
     * Per-step wrapper timeout in seconds, read by Laravel's queue worker.
     *
     * Assigned at dispatch time by QueuedExecutor::dispatchFirstStep() and
     * PipelineStepJob::dispatchNextStep() when the resolved step config
     * carries a non-null timeout. Laravel's worker reads this property at
     * job pickup and calls `pcntl_alarm($timeout)` before invoking
     * `handle()`. Null means "use Laravel's default worker timeout".
     *
     * @var int|null
     */
    public ?int $timeout = null;

    /**
     * Wrappers currently invoking their step in this process, keyed by pipeline id.
     *
     * failed() runs on a wrapper rebuilt from the original payload, so it needs
     * this registry to reach the live manifest and to tell a step that was
     * interrupted apart from a step whose outcome was already handled.
     *
     * @var array<string, array{job: self, stepClass: string, outerIndex: int}>
     */
    private static array $running = [];

    /**
     * Number of wrappers whose handle() started in this process.
     *
     * Lets a wrapper tell a failed dispatch of the next step apart from a
     * failure raised by that next step when it runs inline (sync queue
     * driver or `->sync()`), which has already gone through its own
     * failure path.
     *
     * @var int
     */
    private static int $startedWrappers = 0;

    /**
     * Create a new pipeline step job.
     *
     * @param PipelineManifest $manifest Mutable manifest tracking steps, index, completed list, and context.
     * @return void
     */
    public function __construct(public PipelineManifest $manifest) {}

    /**
     * Execute the current step and dispatch the next wrapper job if any.
     *
     * Resolves the step class referenced by the manifest's currentStepIndex,
     * injects the manifest into the step via ReflectionProperty when the
     * target job exposes a pipelineManifest property, and invokes handle()
     * through the container. On success, advances the manifest and dispatches
     * the next PipelineStepJob. On failure, records failure context on the
     * manifest and branches on failStrategy:
     *
     * - StopImmediately: logs an error and rethrows so Laravel marks the
     *   wrapper failed and halts the chain.
     * - StopAndCompensate: dispatches the reversed compensation chain, logs
     *   an error, then rethrows to halt the chain.
     * - SkipAndContinue: logs a warning, advances past the failed step,
     *   clears the in-process Throwable reference before forward dispatch
     *   (NFR19 belt-and-suspenders), dispatches the next PipelineStepJob
     *   when more steps remain, and returns successfully. The wrapper is
     *   not marked failed. A later successful step clears the recorded
     *   failure fields; a later failure overwrites them.
     *
     * Per-step lifecycle hooks fire synchronously in the current
     * worker process:
     *
     * - beforeEach: fires after the skip check and manifest injection,
     *   immediately before app()->call([$job, 'handle']).
     * - afterEach: fires INSIDE the try block, after handle() returns
     *   successfully, so a throwing afterEach is caught and routed
     *   through the standard failure path (AC #6 symmetry with SyncExecutor).
     * - onStepFailed: fires inside the catch block after failure-field
     *   recording on the manifest and BEFORE FailStrategy branching.
     *
     * Pipeline-level lifecycle callbacks fire on the terminal wrapper only:
     *
     * - On the last wrapper's successful completion (currentStepIndex has
     *   advanced past the last step), onSuccess fires first, then onComplete.
     *   Under SkipAndContinue the pipeline reaches this tail regardless of
     *   intermediate skipped steps (AC #10).
     * - On a failing wrapper under StopImmediately / StopAndCompensate,
     *   onFailure fires AFTER onStepFailed, AFTER the compensation chain is
     *   DISPATCHED (queued compensation jobs execute on their own workers
     *   LATER), and BEFORE the terminal rethrow. Callback throws mark the
     *   wrapper failed in Laravel's queue with the callback exception.
     *
     * Hook and callback closures survive queue transport via
     * SerializableClosure (mirrors the stepConditions pattern).
     *
     * @return void
     * @throws Throwable When the underlying step throws under StopImmediately or StopAndCompensate.
     */
    public function handle(): void
    {
        if (CompensatedRunMarker::skipsReplay($this->manifest->pipelineId, self::class)) {
            return;
        }

        self::$startedWrappers++;

        // Cursor-aware position resolution. When the manifest's
        // nestedCursor is non-empty, the previous wrapper left us inside a
        // nested pipeline at that cursor path; navigate stepClassAt(cursor)
        // to resolve the current entry. Otherwise the cursor-empty path
        // resolves stepClasses[currentStepIndex] as a flat top-level step.
        [$stepClass, $outerIndex] = $this->resolveCurrentStepClass();

        if ($stepClass === null) {
            return;
        }

        if (is_array($stepClass)) {
            $type = $stepClass['type'] ?? null;

            if ($type === 'nested') {
                /** @var array<int, string|array<string, mixed>> $innerSteps */
                $innerSteps = $stepClass['steps'] ?? [];
                $this->handleNestedPipeline($outerIndex, $innerSteps);

                return;
            }

            if ($type === 'branch') {
                QueuedConditionalBranchHandler::handle($this->manifest, $outerIndex, $stepClass);

                return;
            }

            // Parallel shape: the manifest's declared type
            // (`array{type: 'parallel', classes: array<int, string>}`)
            // guarantees the structure. For parallel-inside-nested the
            // passed $groupIndex is cursor[0] (the outermost enclosing
            // outer position) so Horizon batch names stay stable.
            /** @var array<int, string> $parallelClasses */
            $parallelClasses = $stepClass['classes'] ?? [];
            QueuedParallelBatchCoordinator::dispatch($this->manifest, $outerIndex, $parallelClasses);

            return;
        }

        try {
            if (StepConditionEvaluator::shouldSkipAtCursor($this->manifest)) {
                $this->advanceAndContinueOrTerminate(null);

                return;
            }

            self::$running[$this->manifest->pipelineId] = [
                'job' => $this,
                'stepClass' => $stepClass,
                'outerIndex' => $outerIndex,
            ];

            $job = app()->make($stepClass);

            if (property_exists($job, 'pipelineManifest')) {
                $property = new ReflectionProperty($job, 'pipelineManifest');
                $property->setValue($job, $this->manifest);
            }

            StepInvoker::fireHooks(
                $this->manifest->beforeEachHooks,
                StepDefinition::fromJobClass($stepClass),
                $this->manifest->context,
            );

            StepInvoker::invokeWithRetry($job, $this->resolveCurrentConfig(), $this->manifest->context);

            // afterEach fires INSIDE the try block so a throwing afterEach
            // is caught by the standard failure path (symmetric with
            // SyncExecutor).
            StepInvoker::fireHooks(
                $this->manifest->afterEachHooks,
                StepDefinition::fromJobClass($stepClass),
                $this->manifest->context,
            );
        } catch (Throwable $exception) {
            unset(self::$running[$this->manifest->pipelineId]);

            $this->handleStepFailure($stepClass, $outerIndex, $exception);

            return;
        }

        unset(self::$running[$this->manifest->pipelineId]);

        // PipelineStepCompleted fires after afterEach hooks return
        // and BEFORE advanceAndContinueOrTerminate hops to the next
        // wrapper. $outerIndex matches the cursor-aware user-visible outer
        // position for nested/parallel/branch shapes.
        PipelineEventDispatcher::fireStepCompleted($this->manifest, $outerIndex, $stepClass);

        $this->advanceAndContinueOrTerminate($stepClass, $outerIndex);
    }

    /**
     * Handle a step interrupted by the worker timeout.
     *
     * Laravel kills the worker right after this hook, so the catch block of
     * handle() never runs for a timeout. Every other exception is ignored:
     * a thrown exception was already handled by handle(), and a
     * MaxAttemptsExceededException cannot be told apart from a step that is
     * still running on another worker.
     *
     * @param Throwable|null $exception The throwable that marked the wrapper as failed.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        if (! $exception instanceof TimeoutExceededException) {
            return;
        }

        $running = self::$running[$this->manifest->pipelineId] ?? null;

        if ($running === null) {
            return;
        }

        unset(self::$running[$this->manifest->pipelineId]);

        try {
            $running['job']->handleStepFailure($running['stepClass'], $running['outerIndex'], $exception);
        } catch (Throwable $failure) {
            if ($failure !== $exception) {
                report($failure);
            }
        }
    }

    /**
     * Record a step failure and apply the pipeline's FailStrategy.
     *
     * @param string $stepClass Fully qualified class name of the failing step.
     * @param int $outerIndex Zero-based outer position of the failing step.
     * @param Throwable $exception The throwable raised by the step, its hooks, or the worker timeout.
     * @return void
     * @throws Throwable The failure cause under StopImmediately and StopAndCompensate, or the exception raised by a callback.
     */
    private function handleStepFailure(string $stepClass, int $outerIndex, Throwable $exception): void
    {
        // Collapse double-wrapping (deferred-work.md:25): when an inner
        // step is itself a pipeline that threw StepExecutionFailed, unwrap
        // to its underlying cause so the outer frame wraps ONCE.
        $cause = $exception instanceof StepExecutionFailed
            ? ($exception->getPrevious() ?? $exception)
            : $exception;

        // Last-failure-wins: subsequent failures overwrite the recorded fields.
        // For cursor-resolved failures, failedStepIndex records the
        // outermost nested-group position so downstream diagnostics
        // (including CompensationStepJob's manifest inspection) point at
        // the failing group rather than at the inner index.
        $this->manifest->failureException = $cause;
        $this->manifest->failedStepClass = $stepClass;
        $this->manifest->failedStepIndex = $outerIndex;

        // PipelineStepFailed fires BEFORE onStepFailed per-step hooks
        // (queued-mode symmetry with SyncExecutor).
        // $stepClass is always a flat class-string here: the array-shape
        // branches return earlier in handle(), so this catch only runs
        // for a flat step. For nested inner steps the outer index uses
        // cursor[0] stored in $outerIndex per resolveCurrentStepClass().
        PipelineEventDispatcher::fireStepFailed($this->manifest, $outerIndex, $stepClass, $cause);

        // onStepFailed fires BEFORE FailStrategy branching.
        // A throwing onStepFailed propagates and bypasses the
        // FailStrategy branching for THIS failure (no compensation dispatch,
        // no SkipAndContinue advance; Laravel marks the wrapper failed with
        // the hook exception instead of the original step exception).
        // The run stops there, so the concurrency slot is released first.
        try {
            StepInvoker::fireHooks(
                $this->manifest->onStepFailedHooks,
                StepDefinition::fromJobClass($stepClass),
                $this->manifest->context,
                $cause,
            );
        } catch (Throwable $hookException) {
            PipelineConcurrencyGate::release($this->manifest->concurrencyKey);
            $this->manifest->concurrencyKey = null;

            throw $hookException;
        }

        if ($this->manifest->failStrategy === FailStrategy::SkipAndContinue) {
            Log::warning('Pipeline step skipped under SkipAndContinue', [
                'pipelineId' => $this->manifest->pipelineId,
                'stepClass' => $stepClass,
                'stepIndex' => $outerIndex,
                'nestedCursor' => $this->manifest->nestedCursor,
                'exception' => $cause->getMessage(),
            ]);

            // NFR19: clear the non-serializable Throwable before dispatching
            // the next wrapper job so the downstream queue payload stays
            // serializable even outside the structural __serialize guard.
            $this->manifest->failureException = null;

            try {
                $this->advanceAndContinueOrTerminate(null);
            } catch (Throwable $dispatchException) {
                Log::error('Pipeline next-step dispatch failed under SkipAndContinue', [
                    'pipelineId' => $this->manifest->pipelineId,
                    'nextOuterIndex' => $this->manifest->currentStepIndex,
                    'nestedCursor' => $this->manifest->nestedCursor,
                    'skippedStepClass' => $stepClass,
                    'exception' => $dispatchException->getMessage(),
                ]);

                // Release the concurrency slot when the
                // SkipAndContinue advance-dispatch fails (no next wrapper
                // ran to release it, and the success tail was never
                // reached). Reads from the manifest so a concurrent
                // success-tail release via advanceAndContinueOrTerminate
                // (which nulls the field after releasing) is a no-op.
                PipelineConcurrencyGate::release($this->manifest->concurrencyKey);
                $this->manifest->concurrencyKey = null;

                throw $dispatchException;
            }

            return;
        }

        if ($this->manifest->failStrategy === FailStrategy::StopAndCompensate) {
            // Belt-and-suspenders: clear the nested cursor before
            // compensation dispatch so the chained CompensationStepJob
            // payloads do not carry stale cursor
            // state into failed_jobs records.
            $this->manifest->nestedCursor = [];
            QueuedCompensationDispatcher::dispatchChain($this->manifest);
        }

        Log::error('Pipeline step failed', [
            'pipelineId' => $this->manifest->pipelineId,
            'currentStepIndex' => $outerIndex,
            'stepClass' => $stepClass,
            'exception' => $cause->getMessage(),
        ]);

        $this->terminateWithFailure($stepClass, $outerIndex, $cause);
    }

    /**
     * Fail the pipeline when the step succeeded but the next wrapper could not be dispatched.
     *
     * The run cannot go on whatever the FailStrategy, so this always takes
     * the terminal failure path: compensation under StopAndCompensate (the
     * step that just completed is included), then onFailure, onComplete,
     * PipelineCompleted, slot release and rethrow. No PipelineStepFailed
     * event or onStepFailed hook fires because no step threw.
     *
     * When the context itself is no longer serializable, compensation jobs
     * carrying it cannot be queued either, so the chain runs inline in this
     * worker, which holds the live context.
     *
     * @param string $stepClass Fully qualified class name of the step that just completed.
     * @param int $outerIndex Zero-based outer position of that step.
     * @param Throwable $exception The exception raised while dispatching the next wrapper.
     * @return never
     * @throws Throwable The dispatch exception, or the exception raised by a callback.
     */
    private function failAfterDispatchError(string $stepClass, int $outerIndex, Throwable $exception): never
    {
        $this->manifest->failureException = $exception;
        $this->manifest->failedStepClass = $stepClass;
        $this->manifest->failedStepIndex = $outerIndex;

        if ($this->manifest->failStrategy === FailStrategy::StopAndCompensate) {
            $this->manifest->nestedCursor = [];

            if ($exception instanceof ContextSerializationFailed) {
                SyncCompensationRunner::run($this->manifest);
                CompensatedRunMarker::mark($this->manifest->pipelineId);
            } else {
                QueuedCompensationDispatcher::dispatchChain($this->manifest);
            }
        }

        Log::error('Pipeline next-step dispatch failed', [
            'pipelineId' => $this->manifest->pipelineId,
            'currentStepIndex' => $outerIndex,
            'stepClass' => $stepClass,
            'exception' => $exception->getMessage(),
        ]);

        $this->terminateWithFailure($stepClass, $outerIndex, $exception);
    }

    /**
     * Fire the terminal failure callbacks and event, release the slot, and rethrow the cause.
     *
     * @param string $stepClass Fully qualified class name of the step the failure is attributed to.
     * @param int $outerIndex Zero-based outer position of that step.
     * @param Throwable $cause The exception that ends the run.
     * @return never
     * @throws Throwable The cause, or the exception raised by a callback (wrapped as StepExecutionFailed).
     */
    private function terminateWithFailure(string $stepClass, int $outerIndex, Throwable $cause): never
    {
        // Pipeline-level onFailure/onComplete callbacks and
        // PipelineCompleted event fire AFTER per-step onStepFailed,
        // AFTER compensation dispatch, AFTER
        // the Log::error emission, and BEFORE the wrapper rethrow. The
        // concurrency-slot release sits in a finally so a throwing
        // callback (wrapped as StepExecutionFailed::forCallbackFailure)
        // still releases the slot before the rethrow propagates.
        try {
            try {
                StepInvoker::firePipelineCallback(
                    $this->manifest->onFailureCallback,
                    $this->manifest->context,
                    $cause,
                );
            } catch (Throwable $callbackException) {
                throw StepExecutionFailed::forCallbackFailure(
                    $this->manifest->pipelineId,
                    $outerIndex,
                    $stepClass,
                    $callbackException,
                    $cause,
                );
            }

            try {
                StepInvoker::firePipelineCallback($this->manifest->onCompleteCallback, $this->manifest->context);
            } catch (Throwable $callbackException) {
                throw StepExecutionFailed::forCallbackFailure(
                    $this->manifest->pipelineId,
                    $outerIndex,
                    $stepClass,
                    $callbackException,
                    $cause,
                );
            }

            // PipelineCompleted fires at the terminal failure exit
            // of a queued wrapper under StopImmediately /
            // StopAndCompensate, AFTER onFailure + onComplete callbacks
            // and BEFORE the rethrow that marks the wrapper failed.
            PipelineEventDispatcher::fireCompleted($this->manifest);
        } finally {
            // Release the concurrency slot at the terminal failure tail.
            // The finally guarantees release even when a lifecycle
            // callback throws (wrapped as
            // StepExecutionFailed::forCallbackFailure above) or when
            // fireCompleted itself throws. No-op when maxConcurrent()
            // was not configured on the pipeline.
            PipelineConcurrencyGate::release($this->manifest->concurrencyKey);
            $this->manifest->concurrencyKey = null;
        }

        throw $cause;
    }

    /**
     * Resolve the current step class and the outer group index for observability.
     *
     * When the manifest's nestedCursor is non-empty, navigates via
     * PipelineManifest::stepClassAt() and returns [$resolvedClass, cursor[0]].
     * When the cursor is empty, falls back to stepClasses[currentStepIndex]
     * and returns [$classAtIndex, currentStepIndex]. Returns [null, 0] when
     * the manifest is exhausted (currentStepIndex past the last outer
     * position AND cursor is empty); callers treat that as a no-op.
     *
     * Cursor navigation failures (LogicException from stepClassAt) clear
     * the cursor and fall through to outer-navigation: a defensive
     * recovery for malformed or legacy cursor payloads.
     *
     * @return array{0: string|array<string, mixed>|null, 1: int} Tuple of resolved entry (class-string, discriminator-tagged shape, or null) and the outermost index used for failure observability.
     */
    private function resolveCurrentStepClass(): array
    {
        if ($this->manifest->nestedCursor !== []) {
            try {
                $resolved = $this->manifest->stepClassAt($this->manifest->nestedCursor);

                return [$resolved, $this->manifest->nestedCursor[0]];
            } catch (LogicException) {
                // Corrupt or legacy cursor: clear and fall through to outer navigation.
                $this->manifest->nestedCursor = [];
            }
        }

        $stepIndex = $this->manifest->currentStepIndex;

        if (! array_key_exists($stepIndex, $this->manifest->stepClasses)) {
            return [null, $stepIndex];
        }

        return [$this->manifest->stepClasses[$stepIndex], $stepIndex];
    }

    /**
     * Initialize (or descend into) the nested cursor and dispatch the first inner step.
     *
     * Called from handle() when the current position resolves to a nested
     * shape. When the manifest's cursor is empty, initializes it to
     * [$groupIndex, 0]; when non-empty (mid-execution descent into a
     * nested-inside-nested shape), appends a fresh 0 for the new inner
     * level. Dispatches a new PipelineStepJob wrapper; the fresh worker's
     * handle() resolves the cursor position and executes the first inner step.
     *
     * An empty $innerSteps array short-circuits to an immediate advance
     * (defensive fallback: NestedPipeline::fromBuilder() builds the inner
     * definition eagerly, which rejects empty steps, so this path is only
     * reached when a hand-crafted manifest is malformed).
     *
     * @param int $groupIndex The outer position of the nested group in the pipeline.
     * @param array<int, string|array<string, mixed>> $innerSteps Inner-step entries of the nested group.
     *
     * @return void
     */
    private function handleNestedPipeline(int $groupIndex, array $innerSteps): void
    {
        if ($innerSteps === []) {
            $this->advanceAndContinueOrTerminate(null);

            return;
        }

        if ($this->manifest->nestedCursor === []) {
            $this->manifest->nestedCursor = [$groupIndex, 0];
        } else {
            $this->manifest->nestedCursor[] = 0;
        }

        $this->dispatchAtCurrentPosition();
    }

    /**
     * Resolve the flat per-step config at the current cursor-or-outer position.
     *
     * Uses PipelineManifest::stepConfigAt() when the cursor is non-empty,
     * else falls back to stepConfigs[currentStepIndex]. Group-shape entries
     * (parallel/nested at the resolved level) or missing entries degrade to
     * the default all-null config shape so the retry loop has a predictable
     * fast-path for legacy or hand-built manifests.
     *
     * @return array{queue: ?string, connection: ?string, sync: bool, retry: ?int, backoff: ?int, timeout: ?int} The resolved flat config.
     */
    private function resolveCurrentConfig(): array
    {
        $default = ['queue' => null, 'connection' => null, 'sync' => false, 'retry' => null, 'backoff' => null, 'timeout' => null];

        if ($this->manifest->nestedCursor !== []) {
            $entry = $this->manifest->stepConfigAt($this->manifest->nestedCursor);
        } else {
            $entry = $this->manifest->stepConfigs[$this->manifest->currentStepIndex] ?? $default;
        }

        if (isset($entry['type']) || $entry === []) {
            return $default;
        }

        /** @var array{queue: ?string, connection: ?string, sync: bool, retry: ?int, backoff: ?int, timeout: ?int} $entry */
        return $entry;
    }

    /**
     * Mark the completed step (if any), advance to the next position, and dispatch or terminate.
     *
     * Single exit point for both the success path and the skip path. When a
     * step completed successfully $completedStepClass is its class-string;
     * when the step was skipped (condition, SkipAndContinue recovery), pass
     * null. Clears the three last-failure fields on successful progress so
     * a SkipAndContinue-recovered failure does not linger. Delegates to
     * advanceCursorOrOuter() for cursor/outer navigation, then either
     * dispatches the next wrapper via dispatchAtCurrentPosition() OR fires
     * the terminal onSuccess/onComplete callbacks when the pipeline has
     * exhausted all positions.
     *
     * When the step completed and dispatching the next wrapper fails before
     * that wrapper starts, the run goes through the terminal failure path
     * (see failAfterDispatchError()).
     *
     * @param string|null $completedStepClass Class-string of the just-completed step, or null for a skipped step.
     * @param int $outerIndex Zero-based outer position of the just-completed step, used to attribute a dispatch failure.
     *
     * @return void
     */
    private function advanceAndContinueOrTerminate(?string $completedStepClass, int $outerIndex = 0): void
    {
        if ($completedStepClass !== null) {
            $this->manifest->markStepCompleted($completedStepClass, $this->resolveCurrentConfig());

            $this->manifest->failureException = null;
            $this->manifest->failedStepClass = null;
            $this->manifest->failedStepIndex = null;
        }

        self::advanceCursorOrOuter($this->manifest);

        if (self::hasMorePositions($this->manifest)) {
            $startedWrappers = self::$startedWrappers;

            try {
                $this->dispatchAtCurrentPosition();
            } catch (Throwable $dispatchException) {
                if ($completedStepClass === null || self::$startedWrappers !== $startedWrappers) {
                    throw $dispatchException;
                }

                $this->failAfterDispatchError($completedStepClass, $outerIndex, $dispatchException);
            }

            return;
        }

        try {
            StepInvoker::firePipelineCallback($this->manifest->onSuccessCallback, $this->manifest->context);
            StepInvoker::firePipelineCallback($this->manifest->onCompleteCallback, $this->manifest->context);

            // PipelineCompleted fires once at the terminal queued exit
            // AFTER onSuccess + onComplete callbacks on the success tail
            // (and on the SkipAndContinue success tail, which
            // reaches here through the skip-recovered continuation path).
            PipelineEventDispatcher::fireCompleted($this->manifest);
        } finally {
            // Release the concurrency slot at the terminal success tail.
            // The finally guarantees release even when a lifecycle
            // callback or PipelineCompleted listener throws. The
            // manifest field is nulled after release so an outer catch
            // (e.g., SkipAndContinue advance recovery) does not double-release
            // when the throw propagates back up. No-op when maxConcurrent()
            // was not configured on the pipeline.
            PipelineConcurrencyGate::release($this->manifest->concurrencyKey);
            $this->manifest->concurrencyKey = null;
        }
    }

    /**
     * Advance the manifest to the next position (cursor or outer).
     *
     * When the cursor has a single element, the nested group has just
     * completed: clear the cursor and advance currentStepIndex so the outer
     * pipeline progresses. When the cursor has multiple elements, increment
     * the last element and test in-bounds via stepClassAt(); pop a level on
     * out-of-bounds and repeat until an in-bounds position is found or the
     * cursor reduces to a single element. When the cursor starts empty,
     * simply advance currentStepIndex.
     *
     * Made static so the parallel batch's fan-in closure
     * (finalizeParallelBatch) can reuse the same advancement logic without
     * a PipelineStepJob instance.
     *
     * @param PipelineManifest $manifest The manifest whose cursor / currentStepIndex is advanced in place.
     *
     * @return void
     */
    public static function advanceCursorOrOuter(PipelineManifest $manifest): void
    {
        while ($manifest->nestedCursor !== []) {
            $last = count($manifest->nestedCursor) - 1;

            if ($last === 0) {
                // Exiting the outermost nested group: clear the cursor and
                // bump the outer position past the enclosing group.
                $manifest->nestedCursor = [];
                $manifest->advanceStep();

                return;
            }

            $manifest->nestedCursor[$last]++;

            try {
                $manifest->stepClassAt($manifest->nestedCursor);

                return;
            } catch (LogicException) {
                array_pop($manifest->nestedCursor);
                // Continue the while loop to try the parent level's next position.
            }
        }

        $manifest->advanceStep();
    }

    /**
     * Decide whether the manifest has more positions to execute.
     *
     * Returns true when the nested cursor is non-empty (inside a nested
     * group: the cursor position resolves a valid inner step) OR when the
     * outer currentStepIndex is strictly less than the outer step count.
     *
     * @param PipelineManifest $manifest The manifest to inspect.
     *
     * @return bool True when the pipeline has at least one more position to dispatch.
     */
    public static function hasMorePositions(PipelineManifest $manifest): bool
    {
        return $manifest->nestedCursor !== []
            || $manifest->currentStepIndex < count($manifest->stepClasses);
    }

    /**
     * Dispatch a fresh PipelineStepJob wrapper at the current cursor-or-outer position.
     *
     * Resolves the flat config via PipelineManifest::stepConfigAt() when the
     * cursor is non-empty or stepConfigs[currentStepIndex] otherwise. When
     * the resolved entry is a group-shape (parallel/nested at the resolved
     * level), no per-wrapper queue/connection/timeout overrides apply
     * because the fresh handle() will detect the shape and branch
     * accordingly. For flat-config positions, applies queue / connection /
     * timeout / sync overrides before dispatching. Used by both the
     * instance-level success/skip path and the static parallel fan-in.
     *
     * @return void
     */
    private function dispatchAtCurrentPosition(): void
    {
        self::dispatchWrapperFor($this->manifest);
    }

    /**
     * Dispatch a fresh wrapper for a manifest (static so the batch fan-in can reuse).
     *
     * Same branching logic as dispatchAtCurrentPosition() but operates on an
     * arbitrary manifest. The cursor-or-outer position is derived from the
     * manifest's own state.
     *
     * @param PipelineManifest $manifest The manifest carrying the cursor / outer index / configs for the upcoming step.
     *
     * @return void
     *
     * @throws ContextSerializationFailed When the context can no longer be serialized.
     */
    public static function dispatchWrapperFor(PipelineManifest $manifest): void
    {
        // A step may have left the context non-serializable: report it as
        // ContextSerializationFailed rather than a raw serialization error.
        $manifest->context?->validateSerializable();

        if ($manifest->nestedCursor !== []) {
            $config = $manifest->stepConfigAt($manifest->nestedCursor);
        } else {
            $config = $manifest->stepConfigs[$manifest->currentStepIndex] ?? [];
        }

        $job = new self($manifest);

        if (! isset($config['type']) && $config !== []) {
            if (($config['queue'] ?? null) !== null) {
                $job->onQueue($config['queue']);
            }

            if (($config['connection'] ?? null) !== null) {
                $job->onConnection($config['connection']);
            }

            if (($config['timeout'] ?? null) !== null) {
                $job->timeout = $config['timeout'];
            }

            if ((bool) ($config['sync'] ?? false)) {
                dispatch_sync($job);

                return;
            }
        }

        dispatch($job);
    }

    /**
     * Forward a parallel-batch finalization to {@see QueuedParallelBatchCoordinator::finalize()}.
     *
     * Kept as a public static thin proxy because Bus::batch `->finally()`
     * callbacks captured by existing in-flight SerializableClosures reference
     * `PipelineStepJob::finalizeParallelBatch` by FQN. Removing the forward
     * would break any batch already enqueued before the coordinator
     * extraction landed.
     *
     * @param Batch $batch The completed batch instance.
     * @param PipelineManifest $outerManifestSnapshot A pre-batch clone of the outer manifest captured at dispatch time.
     * @param PipelineContext|null $baselineContext The pre-batch context clone used as the merger's baseline.
     * @param string $pipelineId The enclosing pipeline run identifier.
     * @param int $groupIndex The outer position of the parallel group.
     * @param array<int, string> $subStepClasses Sub-step class-strings in declaration order.
     * @param int $subCount Number of sub-steps dispatched in the batch.
     * @return void
     */
    public static function finalizeParallelBatch(
        Batch $batch,
        PipelineManifest $outerManifestSnapshot,
        ?PipelineContext $baselineContext,
        string $pipelineId,
        int $groupIndex,
        array $subStepClasses,
        int $subCount,
    ): void {
        QueuedParallelBatchCoordinator::finalize(
            $batch,
            $outerManifestSnapshot,
            $baselineContext,
            $pipelineId,
            $groupIndex,
            $subStepClasses,
            $subCount,
        );
    }
}
