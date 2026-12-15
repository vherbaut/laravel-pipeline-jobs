# Queued Pipelines

To dispatch a pipeline to the queue, add `shouldBeQueued()`.

```php
JobPipeline::make([
    ProcessVideo::class,
    GenerateThumbnails::class,
    NotifyUser::class,
])
    ->send(new VideoContext(video: $video))
    ->shouldBeQueued()
    ->run();
```

## How It Works Under the Hood

1. The context is validated for serializability (fail fast).
2. The first step is wrapped in a `PipelineStepJob` and dispatched to the queue.
3. When the first step completes, the next `PipelineStepJob` is dispatched automatically.
4. This continues until all steps have executed.

Each queued job carries the complete pipeline manifest (context, step list, progress). Any worker can pick up any step, and there is no external state to manage.

## Retries

Queued pipeline steps use `tries = 1` by default. This prevents the re execution of already completed steps after a worker crash. If you need retries, use [`retry()` and `backoff()`](per-step-configuration.md#per-step-retry-backoff-timeout) on the step.

## Timeouts

A step that exceeds its timeout is handled as a failed step: failure hooks and callbacks run, the `FailStrategy` applies (including compensation), and the `maxConcurrent()` slot is released. Laravel then kills the worker and the wrapper lands in `failed_jobs`. This requires the `pcntl` extension. The timed out step may have done part of its work and is not compensated itself, so keep its side effects idempotent.

A worker that dies without a timeout (out of memory, `kill -9`, server crash) does **not** trigger compensation. The same goes for a `retry_after` shorter than the step: Laravel reports both as `MaxAttemptsExceededException`, and the original step may still be running. Keep `retry_after` longer than your longest timeout and monitor `failed_jobs`.

## Queue Interactions

Steps that use Laravel's `InteractsWithQueue` trait behave as follows inside a pipeline, in sync and queued mode.

| Call | Effect |
|------|--------|
| `$this->fail($exception)` | The step fails with that exception once `handle()` returns. It is not retried. |
| `$this->release($delay)` | Not supported. The step fails with `UnsupportedQueueInteraction`. |
| `$this->delete()` | No effect. The step completes normally. |

The `middleware()` method and the `$tries` property of a step class are ignored. Configure the step with `retry()`, `backoff()`, and `timeout()` instead.

## Serialization

Everything that travels with the pipeline must be serializable.

- **Context properties.** Validated before the first dispatch and again before each next step is dispatched. Every property is checked, private and inherited ones included, and values nested in arrays or objects are checked too. Closures, resources, and anonymous classes trigger a `ContextSerializationFailed` exception that names the property. When a step leaves the context non serializable, the run goes through the failure path: compensation under `StopAndCompensate`, then `onFailure`, `onComplete`, `PipelineCompleted`, release of the concurrency slot, and `ContextSerializationFailed` in `failed_jobs`. The compensation jobs would carry the same context and cannot be queued either, so they run inline in the worker that detected the problem.
- **Condition closures** (from `when()` / `unless()`). Wrapped in `SerializableClosure`. Variables captured via `use` must also be serializable.
- **Lifecycle hook and callback closures.** Same constraint. See [Lifecycle Hooks](lifecycle-hooks.md#queued-mode-notes).

When the predicate or the callback needs external state, load that state in a preceding step and read it from the context instead of capturing it through `use`.

## Return Value in Queued Mode

Queued runs always return `null` because execution is deferred to workers. Any `->return()` closure is ignored in queued mode. See [Return Values](return-values.md) for details.

## Compensation in Queued Mode

Under `FailStrategy::StopAndCompensate`, compensation jobs are dispatched as a `Bus::chain` on failure. The chain halts on the first failing compensation (documented divergence from sync best effort). See [Saga Compensation](saga-compensation.md).
