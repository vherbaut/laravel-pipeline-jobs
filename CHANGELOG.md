# Changelog

All notable changes to `vherbaut/laravel-pipeline-jobs` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
