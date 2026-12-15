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
