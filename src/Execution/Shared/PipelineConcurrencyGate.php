<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Execution\Shared;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Vherbaut\LaravelPipelineJobs\ConcurrencyPolicy;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Exceptions\PipelineConcurrencyLimitExceeded;

/**
 * Internal helper that uses the Cache facade as an atomic counter to gate
 * the number of concurrent pipeline run() invocations sharing the same key.
 *
 * Three public static entrypoints: acquire() (admission + counter increment),
 * release() (terminal decrement), cacheKey() (key namespacing exposed for
 * test assertions).
 *
 * Atomicity caveat: relies on Cache::increment() / Cache::decrement() being
 * atomic, which holds on Redis, Memcached, and Database stores. The file
 * and array stores are NOT atomic across workers; production users MUST
 * configure Redis/Memcached/Database. This is documented on
 * PipelineBuilder::maxConcurrent() PHPDoc.
 */
final class PipelineConcurrencyGate
{
    /**
     * Cache-key namespace prefix applied to every resolved concurrency key.
     */
    private const KEY_PREFIX = 'pipeline:concurrent:';

    /**
     * Separator between the counter key and the admission token in a release handle.
     */
    private const HOLD_SEPARATOR = ':held:';

    /**
     * Lifetime (seconds) of the admission token that makes release() idempotent.
     *
     * Deliberately much longer than the counter's safety TTL so a run that
     * outlives the counter still releases its slot exactly once.
     */
    private const HOLD_TTL = 604800;

    /**
     * Acquire a concurrency slot for the resolved key.
     *
     * Behavior:
     *
     * - $policy === null returns null (zero-overhead fast path; no facade
     *   resolution, no key resolution, nothing to release later).
     * - Otherwise resolves the key, seeds the counter with Cache::add()
     *   (no-op when key already exists), atomically increments via
     *   Cache::increment(), and either returns a release handle on
     *   admission OR decrements + throws PipelineConcurrencyLimitExceeded
     *   when the post-increment count exceeds the policy limit.
     * - The release handle is the counter key followed by a unique
     *   admission token, stored in the cache. release() only decrements
     *   while that token exists, so one admission frees exactly one slot
     *   even when a wrapper replayed by `queue:retry` reaches a terminal
     *   exit a second time.
     *
     * The TTL on the seeded counter is max(3600, $limit * 60) seconds: a
     * safety net that reclaims the slot if a crashed worker never reaches
     * release(). Under normal operation every acquire has a matching
     * release via try/finally semantics, so the TTL is rarely exercised.
     *
     * @param ConcurrencyPolicy|null $policy The pipeline's concurrency policy, or null when not configured.
     * @param PipelineContext|null $context The resolved pipeline context at admission time, or null.
     *
     * @return string|null The release handle on success (pass to release() at terminal exit), or null when no policy.
     *
     * @throws PipelineConcurrencyLimitExceeded When the configured limit for the resolved key is reached.
     */
    public static function acquire(?ConcurrencyPolicy $policy, ?PipelineContext $context): ?string
    {
        if ($policy === null) {
            return null;
        }

        $resolvedKey = $policy->resolveKey($context);
        $cacheKey = self::cacheKey($resolvedKey);

        Cache::add($cacheKey, 0, max(3600, $policy->limit * 60));

        $current = Cache::increment($cacheKey);

        if ($current > $policy->limit) {
            Cache::decrement($cacheKey);

            throw PipelineConcurrencyLimitExceeded::forKey($resolvedKey, $policy->limit);
        }

        $handle = $cacheKey.self::HOLD_SEPARATOR.Str::uuid()->toString();

        Cache::put($handle, true, self::HOLD_TTL);

        return $handle;
    }

    /**
     * Release a previously acquired concurrency slot.
     *
     * Behavior:
     *
     * - $key === null is a no-op (covers the zero-overhead fast path where
     *   acquire() returned null because no policy was configured).
     * - A handle carrying an admission token decrements the counter only
     *   when it pulls the token from the cache, so releasing the same
     *   admission twice is a no-op.
     * - A bare counter key (manifest queued by an earlier release, before
     *   tokens existed) decrements unconditionally.
     * - The counter never goes below zero. If the underlying key has
     *   expired (TTL elapsed after a worker crash), Cache::decrement()
     *   returns false on most stores; the helper tolerates this silently
     *   because the slot has already been reclaimed by the TTL.
     *
     * @param string|null $key The release handle returned by acquire(), or null.
     *
     * @return void
     */
    public static function release(?string $key): void
    {
        if ($key === null) {
            return;
        }

        $separatorPosition = strrpos($key, self::HOLD_SEPARATOR);
        $counterKey = $key;

        if ($separatorPosition !== false) {
            if (Cache::pull($key) !== true) {
                return;
            }

            $counterKey = substr($key, 0, $separatorPosition);
        }

        $remaining = Cache::decrement($counterKey);

        if (is_int($remaining) && $remaining < 0) {
            Cache::increment($counterKey, -$remaining);
        }
    }

    /**
     * Build the namespaced cache key for a resolved concurrency key.
     *
     * Exposed for test assertions and for symmetric inspection from
     * acquire(); never call Cache::* with the bare resolved key.
     *
     * @param string $resolvedKey The post-resolution string returned by ConcurrencyPolicy::resolveKey().
     *
     * @return string The namespaced cache key (e.g., "pipeline:concurrent:tenant:42").
     */
    public static function cacheKey(string $resolvedKey): string
    {
        return self::KEY_PREFIX.$resolvedKey;
    }
}
