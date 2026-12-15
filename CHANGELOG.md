# Changelog

All notable changes to `vherbaut/laravel-pipeline-jobs` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.7.0] - 2026-12-15

### Fixed

- Queued parallel groups no longer lose every sub step write when the cache store refuses to unserialize objects (`cache.serializable_classes = false`, the Laravel 13 default). Sub step contexts are now cached as serialized strings, and a cached value that cannot be read back raises `ContextSerializationFailed` instead of being silently ignored. The docs now state that queued parallel groups need a cache store shared by every worker.
- A step replayed with `queue:retry` no longer releases its `maxConcurrent()` slot a second time. Each admission now carries a token and releases its slot exactly once, and the counter never goes below zero. A replayed run is not admitted again, so it does not count against the limit.
- An `onStepFailed` hook that throws in a queued pipeline now releases the `maxConcurrent()` slot instead of holding it until the safety TTL.
- When a step leaves the context non serializable, the queued run now goes through the full failure path (compensation under `StopAndCompensate`, `onFailure`, `onComplete`, `PipelineCompleted`, slot release) and `failed_jobs` records `ContextSerializationFailed`. Previously the raw serialization error bypassed all of it. Compensation jobs would carry the same non serializable context, so they run inline in the worker that detected the problem.
- `PipelineContext::validateSerializable()` now checks private and inherited properties and values nested in arrays and objects, and names the faulty property. A dispatch failure of the first step, whatever its cause, now releases the `maxConcurrent()` slot.
- A run rejected by `maxConcurrent()` no longer consumes a `rateLimit()` token. The token is consumed once the run is admitted.
- Parallel merge of arrays is now a delta against the context from before the group. String keys added by different sub steps are all kept, elements appended to a list by different sub steps are all kept, in declaration order. **Behaviour change**: conflicts are resolved by declaration order instead of batch completion order, removing a key or writing `null` is ignored, and any other change to a list replaces it with a warning.
- An object property mutated in place by a queued sub step (`$context->box->state = 'x'`) is no longer dropped at the merge. Values are now compared by value, not by identity.
- Sync and recording parallel groups now give each sub step its own copy of the context and merge the copies with the same rules as the queued fan in. Sub steps no longer see each other's writes, two increments of the same counter give the same result in both modes, and a `null` write is ignored in both. **Behaviour change**: a sync parallel group now needs a serializable context (`ContextSerializationFailed` otherwise), and a counter incremented by several sub steps no longer adds up in sync mode.
- Queued sub steps now honour their own `onQueue()` and `onConnection()` and the pipeline `defaultQueue()` / `defaultConnection()`. A group is dispatched as one batch per (connection, queue) pair, and the fan in runs once every batch has finished.
- The parallel merge now covers protected and private properties, including those declared by a parent class. Static and `readonly` properties are still skipped.
- In a queued parallel group, `PipelineStepFailed` now carries the exception the sub step threw instead of a generic "parallel group failed" exception, and is also fired under `SkipAndContinue`, as in sync mode. When the exception cannot be serialized, the event receives a `StepExecutionFailed` with the original message. `onStepFailed` hooks already received the original exception.
- Replaying with `queue:retry` a failed step (or parallel sub step) of a queued run that was compensated under `StopAndCompensate` no longer resumes the forward path. The run is recorded as compensated in the cache for 7 days when its compensation is dispatched; a replayed forward job of that run logs a warning and completes without running. **Behaviour change**: within those 7 days, a compensated run can no longer be resumed with `queue:retry`.
- In `Pipeline::fake()->recording()`, a failing step now throws `StepExecutionFailed` out of `run()` and out of a recorded listener, as in production, instead of returning `null`. The trace (executed steps, snapshots, compensation) is recorded first, so assertions still work after catching it. **Behaviour change**: tests that ran a failing pipeline in recording mode without catching the exception must now catch or expect it.
- `Pipeline::dispatch()` now proxies `reverse()`, so `Pipeline::dispatch([A, B])->reverse()` runs B then A instead of throwing an `Error` and running the pipeline forward from the destructor. A parity test now checks that `PendingPipelineDispatch`, `FakePipelineBuilder` and the `Pipeline` facade `@method` tags expose the same surface as `PipelineBuilder`, `JobPipeline` and `PipelineFake`; the missing facade tags (`parallel()`, `nest()`, `branch()`, `isRecording()`, `recordedPipelines()`, `reset()` and three assertions) were added.
- The `Step::make()` mutators of the array API (`onQueue()`, `onConnection()`, `retry()`, `backoff()`, `timeout()`) now reject invalid values with the same `InvalidPipelineDefinition` and message as the fluent builder. **Behaviour change**: a definition that used to be accepted silently (empty queue, timeout of 0) now throws when it is built.
- PHPStan no longer rejects the documented usages. Closures passed to `when()`, `unless()`, `branch()`, `onSuccess()`, `onFailure()`, `onComplete()`, the per step hooks, `rateLimit()` / `maxConcurrent()` key resolvers and `assertContext()` are now typed `Closure` in the PHPDoc, so their context parameter can be typed with your own `PipelineContext` subclass. The `$jobs` arrays of `make()`, `dispatch()` and `listen()` now accept `StepDefinition`, parallel groups, sub pipelines and branches. Types only, no runtime change.
- Calling `onQueue()`, `onConnection()`, `retry()`, `backoff()` or `timeout()` on a builder with no step now points to the matching `defaultQueue()`, `defaultConnection()`, `defaultRetry()`, `defaultBackoff()` or `defaultTimeout()` in the error message.

### Documentation

- The docs used `Step::make()->compensateWith()`, which does not exist. The array API method is `withCompensation()`.
- The rate limiting docs read `$throttled->retryAfterSeconds`. The property is `retryAfter`.
- The order between hooks and events is now documented as it runs: `afterEach` before `PipelineStepCompleted`, `PipelineStepFailed` before `onStepFailed` (except for queued parallel sub steps, where the hook runs first). Covered by a test in sync and queued modes.
- The API reference now lists every public method of `JobPipeline`, `Step`, `PipelineBuilder`, `PendingPipelineDispatch` and `PipelineFake`, the facade methods, `PipelineThrottled`, `PipelineConcurrencyLimitExceeded`, `PipelineException` and the three lifecycle events. The `CompensableJob` signature is the real one (one parameter, widenable to two). `PipelineBuilder::resolveStepConfigs()` and `PipelineFake::recordPipeline()` are now marked `@internal`.
- The docs now say that a queued run rethrows the step's original exception (recorded in `failed_jobs`) instead of `StepExecutionFailed`, that a `null` retry means a single attempt, and which assertions accept `$pipelineIndex`.
- Removed internal requirement references and "earlier stories" from the docs, and the space before colons in the English docs.
