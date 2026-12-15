# API Reference

Complete catalog of public symbols exposed by the package.

## Table of Contents

- [JobPipeline](#jobpipeline)
- [Step](#step)
- [PipelineBuilder](#pipelinebuilder)
- [PendingPipelineDispatch](#pendingpipelinedispatch)
- [InteractsWithPipeline trait](#interactswithpipeline-trait)
- [CompensableJob contract](#compensablejob-contract)
- [FailureContext](#failurecontext)
- [FailStrategy enum](#failstrategy-enum)
- [PipelineContext](#pipelinecontext)
- [PipelineManifest](#pipelinemanifest)
- [Pipeline Facade](#pipeline-facade)
- [PipelineFake](#pipelinefake)
- [Exceptions](#exceptions)
- [Events](#events)

## `JobPipeline`

| Method | Returns | Description |
|--------|---------|-------------|
| `make(array $jobs = [])` | `PipelineBuilder` | Create a new pipeline builder, optionally with an array of job classes. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Same as `make()`, but the pipeline runs automatically when the returned wrapper goes out of scope. See [dispatch-verb.md](dispatch-verb.md). |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Register a pipeline as an event listener in a single call. |
| `parallel(array $jobs)` | `ParallelStepGroup` | Build a parallel group (class strings or `StepDefinition`) to place in a `make([...])` array. See [parallel-steps.md](parallel-steps.md). |
| `nest(PipelineBuilder\|PipelineDefinition $pipeline, ?string $name = null)` | `NestedPipeline` | Wrap a sub pipeline to place in a `make([...])` array. See [pipeline-nesting.md](pipeline-nesting.md). |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `ConditionalBranch` | Build a conditional branch to place in a `make([...])` array. See [conditional-branching.md](conditional-branching.md). |

## `Step`

Factories for the array API. Each returns a value object to place in a `JobPipeline::make([...])` array.

| Method | Returns | Description |
|--------|---------|-------------|
| `make(string $jobClass)` | `StepDefinition` | A step with no condition. Chain `withCompensation()`, `onQueue()`, `onConnection()`, `sync()`, `retry()`, `backoff()`, `timeout()` on the result. |
| `when(Closure $condition, string $jobClass)` | `StepDefinition` | A step that runs only when the condition returns truthy. |
| `unless(Closure $condition, string $jobClass)` | `StepDefinition` | A step that runs only when the condition returns falsy. |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `ConditionalBranch` | Same as `JobPipeline::branch()`. |

## `PipelineBuilder`

| Method | Returns | Description |
|--------|---------|-------------|
| `step(string $jobClass)` | `static` | Add a step to the pipeline. |
| `when(Closure $condition, string $jobClass)` | `static` | Append a step that runs only when the condition (evaluated against the live context) returns truthy. Condition must be serializable in queued mode. |
| `unless(Closure $condition, string $jobClass)` | `static` | Append a step that runs only when the condition (evaluated against the live context) returns falsy. Condition must be serializable in queued mode. |
| `compensateWith(string $jobClass)` | `static` | Assign a compensation job to the last added step. |
| `onFailure(FailStrategy\|Closure $strategyOrCallback)` | `static` | Union overload. Pass a `FailStrategy` enum to set the saga strategy (`StopImmediately` default, `StopAndCompensate`, `SkipAndContinue`). Pass a `Closure(?PipelineContext, \Throwable): void` to register a pipeline-level failure callback. Storage slots are orthogonal. Calling both registers both. |
| `beforeEach(Closure $hook)` | `static` | Register an append-semantic per-step hook invoked before each non-skipped step. Signature: `Closure(StepDefinition, ?PipelineContext): void`. See [lifecycle-hooks.md](lifecycle-hooks.md). |
| `afterEach(Closure $hook)` | `static` | Register an append-semantic per-step hook invoked after each successful step. Signature: `Closure(StepDefinition, ?PipelineContext): void`. |
| `onStepFailed(Closure $hook)` | `static` | Register an append-semantic per-step hook invoked when a step or hook throws. Signature: `Closure(StepDefinition, ?PipelineContext, \Throwable): void`. Fires before `FailStrategy` branching applies. |
| `onSuccess(Closure $callback)` | `static` | Register a last-write-wins pipeline-level callback fired once on terminal success. Signature: `Closure(?PipelineContext): void`. Fires under `SkipAndContinue` even when intermediate steps failed. |
| `onComplete(Closure $callback)` | `static` | Register a last-write-wins pipeline-level callback fired after `onSuccess` or `onFailure` on both terminal branches. Signature: `Closure(?PipelineContext): void`. |
| `addStep(StepDefinition $step)` | `static` | Append a pre built `StepDefinition` (from `Step::make()`, `Step::when()` or `Step::unless()`). |
| `parallel(array $jobs)` | `static` | Append a parallel group. See [parallel-steps.md](parallel-steps.md). |
| `addParallelGroup(ParallelStepGroup $group)` | `static` | Append a group built with `JobPipeline::parallel()`. |
| `nest(PipelineBuilder\|PipelineDefinition $pipeline, ?string $name = null)` | `static` | Append a sub pipeline. See [pipeline-nesting.md](pipeline-nesting.md). |
| `addNestedPipeline(NestedPipeline $nested)` | `static` | Append a sub pipeline built with `JobPipeline::nest()`. |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `static` | Append a conditional branch. See [conditional-branching.md](conditional-branching.md). |
| `addConditionalBranch(ConditionalBranch $branch)` | `static` | Append a branch built with `JobPipeline::branch()` or `Step::branch()`. |
| `onQueue(string $queue)` | `static` | Queue of the last added step. See [per-step-configuration.md](per-step-configuration.md). |
| `onConnection(string $connection)` | `static` | Queue connection of the last added step. |
| `sync()` | `static` | Run the last added step inline in the worker that reaches it, inside a queued pipeline. |
| `retry(int $retry)` | `static` | Number of retries of the last added step (0 or more). |
| `backoff(int $backoff)` | `static` | Seconds between retries of the last added step (0 or more). |
| `timeout(int $timeout)` | `static` | Timeout in seconds of the last added step (1 or more). |
| `defaultQueue(string $queue)` | `static` | Queue of every step that does not set its own. |
| `defaultConnection(string $connection)` | `static` | Connection of every step that does not set its own. |
| `defaultRetry(int $retry)` | `static` | Retries of every step that does not set its own. |
| `defaultBackoff(int $backoff)` | `static` | Backoff of every step that does not set its own. |
| `defaultTimeout(int $timeout)` | `static` | Timeout of every step that does not set its own. |
| `rateLimit(string\|Closure $keyOrResolver, int $max, int $perSeconds)` | `static` | Allow at most `$max` runs per `$perSeconds` for the key, checked at admission. Throws `PipelineThrottled` when exhausted. See [rate-limiting-concurrency.md](rate-limiting-concurrency.md). |
| `maxConcurrent(string\|Closure $keyOrResolver, int $limit)` | `static` | Allow at most `$limit` runs in flight for the key. Throws `PipelineConcurrencyLimitExceeded` when full. |
| `dispatchEvents()` | `static` | Dispatch `PipelineStepCompleted`, `PipelineStepFailed` and `PipelineCompleted`. See [pipeline-events.md](pipeline-events.md). |
| `reverse()` | `static` | Return a new builder with the outer step order reversed. See [reverse-pipelines.md](reverse-pipelines.md). |
| `send(PipelineContext\|Closure $context)` | `static` | Set the context (instance or closure for deferred resolution). |
| `shouldBeQueued()` | `static` | Mark the pipeline for asynchronous queue execution. |
| `return(Closure $callback)` | `static` | Register a closure that transforms the final context into the value returned by `run()`. Synchronous only. Ignored in queued mode. |
| `build()` | `PipelineDefinition` | Build an immutable pipeline definition from the current builder state. |
| `run()` | `mixed` | Build and execute the pipeline. Returns the `->return()` closure result when registered, otherwise the final `PipelineContext` (or `null`). Always `null` in queued mode. |
| `toListener()` | `Closure` | Convert the pipeline to an event listener closure. |
| `getContext()` | `PipelineContext\|Closure\|null` | Retrieve the currently configured context. |

`PipelineBuilder::resolveStepConfigs()` is public for the package's own use and marked `@internal`. It is not part of the public API.

## `PendingPipelineDispatch`

Returned by `JobPipeline::dispatch()` and `Pipeline::dispatch()`. It proxies every configuration method of `PipelineBuilder` (`step`, `addStep`, `parallel`, `addParallelGroup`, `nest`, `addNestedPipeline`, `branch`, `addConditionalBranch`, `when`, `unless`, `compensateWith`, the per step and `default*()` mutators, `rateLimit`, `maxConcurrent`, `send`, `shouldBeQueued`, `reverse`, `dispatchEvents`, `onFailure`, `onSuccess`, `onComplete`, `beforeEach`, `afterEach`, `onStepFailed`) and runs the pipeline in its destructor.

| Method | Returns | Description |
|--------|---------|-------------|
| `cancel()` | `void` | Abandon the dispatch: the destructor then does nothing. |

## `InteractsWithPipeline` trait

| Method | Returns | Description |
|--------|---------|-------------|
| `pipelineContext()` | `?PipelineContext` | The live `PipelineContext` when the job runs inside a pipeline with a context, `null` otherwise. |
| `hasPipelineContext()` | `bool` | `true` when a non null context is currently available, `false` for standalone dispatch or pipelines without `->send(...)`. |
| `failureContext()` | `?FailureContext` | Snapshot of the latest failure recorded on the manifest, or `null` when no failure was recorded or the job runs outside a pipeline. Parallel accessor to `pipelineContext()`. |

## `CompensableJob` contract

Optional interface that compensation jobs may implement instead of using the `InteractsWithPipeline` trait pattern.

| Method | Returns | Description |
|--------|---------|-------------|
| `compensate(PipelineContext $context)` | `void` | Rollback hook invoked by the executor. An implementation may widen the signature to `compensate(PipelineContext $context, ?FailureContext $failure = null)`: the executor detects the second parameter by reflection and then passes the failure snapshot. |

## `FailureContext`

Readonly value object built from the manifest at invocation time.

| Property | Type | Description |
|----------|------|-------------|
| `failedStepClass` | `string` | Fully qualified class name of the failing step. |
| `failedStepIndex` | `int` | Zero based index of the failing step. |
| `exception` | `?\Throwable` | Original throwable (non null in sync, always null in queued mode because a live `Throwable` is not serialized across the queue boundary). |

| Method | Returns | Description |
|--------|---------|-------------|
| `FailureContext::fromManifest(PipelineManifest $manifest)` | `?self` | Build a snapshot from the manifest, or `null` when no failure was recorded (`failedStepClass === null`). |

## `FailStrategy` enum

| Case | Meaning |
|------|---------|
| `StopImmediately` | Default. Rethrow as `StepExecutionFailed` (sync) or the original exception (queued, recorded in `failed_jobs`), no compensation. |
| `StopAndCompensate` | Run compensation chain in reverse order, then rethrow as `StepExecutionFailed` (sync) or the original exception (queued, recorded in `failed_jobs`). |
| `SkipAndContinue` | Log warning, skip the failing step, continue. No compensation. No throw. |

## `PipelineContext`

| Method | Returns | Description |
|--------|---------|-------------|
| `validateSerializable()` | `void` | Validate that all properties can be serialized for queue dispatch. |

## `PipelineManifest`

| Property | Type | Description |
|----------|------|-------------|
| `pipelineId` | `string` | Unique identifier (UUID) for this pipeline execution. |
| `stepClasses` | `array<int, string>` | Ordered list of step class names. |
| `compensationMapping` | `array<string, string>` | Map of step class to compensation class. |
| `currentStepIndex` | `int` | Index of the currently executing step. |
| `completedSteps` | `array<int, string>` | Steps that have completed successfully. |
| `context` | `?PipelineContext` | The shared context object. |
| `failStrategy` | `FailStrategy` | Pipeline level failure strategy set via `onFailure()`. |
| `failedStepClass` | `?string` | Class name of the most recent failing step, or `null` when no failure has been recorded. |
| `failedStepIndex` | `?int` | Zero based index of the most recent failing step, or `null`. |
| `failureException` | `?\Throwable` | The live throwable from the most recent failure (null in queued mode because a live `Throwable` is not serialized across the queue boundary). |

## `Pipeline` Facade

The `Pipeline` facade proxies to `JobPipeline` and adds the `fake()` method for testing.

| Method | Returns | Description |
|--------|---------|-------------|
| `make(array $jobs = [])` | `PipelineBuilder` | Same as `JobPipeline::make()`. Returns a `FakePipelineBuilder` once faked. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Same as `JobPipeline::dispatch()`. |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Same as `JobPipeline::listen()`. |
| `parallel(array $jobs)`, `nest(...)`, `branch(...)` | value objects | Same as the `JobPipeline` factories. |
| `fake()` | `PipelineFake` | Replace the pipeline system with a test double. Every `PipelineFake` method below is then callable on the facade. |

## `PipelineFake`

Returned by `Pipeline::fake()`. See [testing.md](testing.md).

| Method | Returns | Description |
|--------|---------|-------------|
| `recording()` | `static` | Switch to recording mode: steps really run and their effects are recorded. |
| `isRecording()` | `bool` | Whether recording mode is on. |
| `make(array $jobs = [])` | `FakePipelineBuilder` | Builder that records the pipeline instead of dispatching it. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Same, with the dispatch verb. |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Record the pipeline at registration time, without registering any event listener. |
| `recordedPipelines()` | `array<int, RecordedPipeline>` | Every recorded pipeline, in order. |
| `getRecordedContext(?int $pipelineIndex = null)` | `?PipelineContext` | Final context of a recorded pipeline. |
| `getContextAfterStep(string $jobClass, ?int $pipelineIndex = null)` | `PipelineContext` | Context snapshot taken after the step (recording mode). |
| `reset()` | `void` | Forget every recorded pipeline. |
| `assertPipelineRan(?Closure $callback = null)` | `void` | At least one pipeline ran. With a callback, at least one recorded `PipelineDefinition` makes it return true. |
| `assertPipelineRanWith(array $expectedJobs)` | `void` | A pipeline ran with exactly these steps. |
| `assertNoPipelinesRan()` | `void` | No pipeline ran. |
| `assertPipelineRanTimes(int $count)` | `void` | Exactly `$count` pipelines ran. |
| `assertStepExecuted(string $jobClass, ?int $pipelineIndex = null)` | `void` | The step ran (recording mode). |
| `assertStepNotExecuted(string $jobClass, ?int $pipelineIndex = null)` | `void` | The step did not run. |
| `assertStepsExecutedInOrder(array $expectedJobs, ?int $pipelineIndex = null)` | `void` | These steps ran in this order. |
| `assertParallelGroupExecuted(array $expectedStepClasses, ?int $pipelineIndex = null)` | `void` | A parallel group with these sub steps is part of the pipeline. |
| `assertNestedPipelineExecuted(array $expectedStepClasses, ?string $name = null, ?int $pipelineIndex = null)` | `void` | A sub pipeline with these steps (and this name, when given) is part of the pipeline. |
| `assertConditionalBranchExecuted(array $expectedKeys, ?string $name = null, ?int $pipelineIndex = null)` | `void` | A branch with these keys (and this name, when given) is part of the pipeline. |
| `assertContextHas(string $property, mixed $expected, ?int $pipelineIndex = null)` | `void` | The final context property equals `$expected`. |
| `assertContext(Closure $callback, ?int $pipelineIndex = null)` | `void` | The callback returns true for the final context. |
| `assertCompensationWasTriggered(?int $pipelineIndex = null)` | `void` | Compensation ran. |
| `assertCompensationNotTriggered(?int $pipelineIndex = null)` | `void` | Compensation did not run. |
| `assertCompensationRan(string $jobClass, ?int $pipelineIndex = null)` | `void` | This compensation job ran. |
| `assertCompensationNotRan(string $jobClass, ?int $pipelineIndex = null)` | `void` | This compensation job did not run. |
| `assertCompensationExecutedInOrder(array $expectedJobs, ?int $pipelineIndex = null)` | `void` | These compensation jobs ran in this order. |

`PipelineFake::recordPipeline()` is called by `FakePipelineBuilder` and marked `@internal`. It is not part of the public API.

## Exceptions

| Exception | When |
|-----------|------|
| `PipelineException` | Base class of every exception below. Catch it to handle any package failure. |
| `InvalidPipelineDefinition` | The pipeline definition is invalid: no steps, a per step mutator or `compensateWith()` called before any step or on a group, an invalid per step value, an empty parallel group or branch, a forbidden composition (parallel inside parallel or branch, for example), an unknown or blank branch key, a selector or key resolver returning a wrong value, or a step class without `handle()` / `__invoke()`. |
| `StepExecutionFailed` | A step threw an exception during synchronous execution. Wraps the original exception. When a pipeline-level callback (`onFailure(Closure)` or `onComplete`) throws on the failure path, `StepExecutionFailed::forCallbackFailure()` produces a variant that preserves the original step exception on `$originalStepException`. |
| `ContextSerializationFailed` | Context contains non serializable properties (closures, resources, anonymous classes). |
| `UnsupportedQueueInteraction` | A step or a compensation calls `release()`. |
| `CompensationFailed` | Base exception class for rollback failures. Available for user code that wants to throw a typed exception from a compensation job. |
| `PipelineThrottled` | `rateLimit()` quota exhausted at admission. Carries `key`, `retryAfter` (seconds), `max` and `perSeconds`. |
| `PipelineConcurrencyLimitExceeded` | `maxConcurrent()` limit reached at admission. Carries `key` and `limit`. |

## Events

| Event | When |
|-------|------|
| `Vherbaut\LaravelPipelineJobs\Events\CompensationFailed` | Dispatched unconditionally when a compensation job throws (sync best effort catch, queued `failed()` hook). Carries `pipelineId`, `compensationClass`, `failedStepClass`, `originalException` (null in queued), `compensationException`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineStepCompleted` | After each successful step, when `dispatchEvents()` is on. Carries `pipelineId`, `context`, `stepIndex`, `stepClass`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineStepFailed` | When a step fails, when `dispatchEvents()` is on. Carries `pipelineId`, `context`, `stepIndex`, `stepClass`, `exception`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineCompleted` | Once at the end of the run (success or failure), when `dispatchEvents()` is on. Carries `pipelineId`, `context`. |

See [pipeline-events.md](pipeline-events.md) for the order between events and hooks.
