<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Execution;

use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionProperty;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Exceptions\ContextSerializationFailed;

/**
 * Pure helper producing a merged PipelineContext from a pre-group baseline plus per-sub-step final contexts.
 *
 * Shared by the queued fan-in ({@see Queued\QueuedParallelBatchCoordinator})
 * and the sync runners, so both modes apply one set of rules. Every
 * non-static, non-readonly property declared by the context class and its
 * parents is merged, whatever its visibility. Sub-step contexts are walked
 * in declaration order:
 *
 *  - A sub-step "writes" a property when its final value differs from the
 *    baseline, compared by value (objects and arrays are compared through
 *    their serialized form, so an untouched object rebuilt from the queue
 *    payload is not a write).
 *  - Null final values never count as a write (a Log::debug line records
 *    an ignored null over a non-null baseline).
 *  - Scalars and objects: the last writer in declaration order wins. Two
 *    writers with different values emit
 *    `Log::warning('Pipeline parallel context merge conflict', [...])`.
 *  - Arrays: each sub-step's delta against the baseline is merged. Elements
 *    appended to a list are concatenated in declaration order. Added or
 *    changed keys are written (recursively for nested arrays), the last
 *    writer winning per key. Removed keys are ignored, like nulls. Any
 *    other change to a non-empty list (reordering, removal) replaces the
 *    whole array with a conflict warning.
 *
 * Limitations worth pinning in user-facing docs:
 *  - Do NOT substitute the CLASS of the context inside a parallel sub-step.
 *    The merger reflects on the baseline class only, so subclass-specific
 *    properties are silently dropped at fan-in.
 *  - Readonly properties cannot be reassigned after initialization and are
 *    skipped.
 */
final class ParallelContextMerger
{
    /**
     * Give a parallel sub-step its own deep copy of the context.
     *
     * @param PipelineContext|null $context The context at fan-out time, or null for context-less pipelines.
     * @return PipelineContext|null An independent copy, or null when $context is null.
     *
     * @throws ContextSerializationFailed When the context cannot be serialized, so it cannot be copied.
     */
    public static function isolate(?PipelineContext $context): ?PipelineContext
    {
        if ($context === null) {
            return null;
        }

        $context->validateSerializable();

        /** @var PipelineContext $copy */
        $copy = unserialize(serialize($context));

        return $copy;
    }

    /**
     * Merge a list of per-sub-step final contexts into a fresh copy of the pre-group baseline.
     *
     * The baseline is deep-cloned via serialize/unserialize so the returned
     * instance is structurally independent from the argument. When
     * $finalContexts is empty, the clone is returned unchanged.
     *
     * Null baselines (from context-less pipelines) short-circuit to null.
     *
     * @param PipelineContext|null $baseline The context captured BEFORE the group ran; may be null for context-less pipelines.
     * @param array<int, PipelineContext|null> $finalContexts Per-sub-step final contexts in declaration order. Null slots represent sub-steps that skipped or failed (treated as "no contribution").
     * @param string|null $pipelineId Optional pipeline identifier for conflict-log observability.
     * @param int|null $groupIndex Optional outer group position for conflict-log observability.
     *
     * @return PipelineContext|null A new PipelineContext instance carrying the merged values, or null when $baseline was null.
     */
    public static function merge(
        ?PipelineContext $baseline,
        array $finalContexts,
        ?string $pipelineId = null,
        ?int $groupIndex = null,
    ): ?PipelineContext {
        if ($baseline === null) {
            return null;
        }

        /** @var PipelineContext $merged */
        $merged = unserialize(serialize($baseline));

        foreach (self::mergedValues($baseline, $finalContexts, $pipelineId, $groupIndex) as [$property, $value]) {
            $property->setValue($merged, $value);
        }

        return $merged;
    }

    /**
     * Merge per-sub-step final contexts into the baseline instance itself.
     *
     * Used by the sync runners so the context instance handed to send()
     * keeps receiving the writes of a parallel group, exactly like it
     * receives the writes of a plain step.
     *
     * @param PipelineContext|null $baseline The context the sub-steps were copied from; updated in place. Null is a no-op.
     * @param array<int, PipelineContext|null> $finalContexts Per-sub-step final contexts in declaration order.
     * @param string|null $pipelineId Optional pipeline identifier for conflict-log observability.
     * @param int|null $groupIndex Optional outer group position for conflict-log observability.
     * @return PipelineContext|null The baseline instance, or null when it was null.
     */
    public static function mergeInto(
        ?PipelineContext $baseline,
        array $finalContexts,
        ?string $pipelineId = null,
        ?int $groupIndex = null,
    ): ?PipelineContext {
        if ($baseline === null) {
            return null;
        }

        foreach (self::mergedValues($baseline, $finalContexts, $pipelineId, $groupIndex) as [$property, $value]) {
            $property->setValue($baseline, $value);
        }

        return $baseline;
    }

    /**
     * Compute the value of every property written by at least one sub-step.
     *
     * @param PipelineContext $baseline The context before the group ran (left untouched).
     * @param array<int, PipelineContext|null> $finalContexts Per-sub-step final contexts in declaration order.
     * @param string|null $pipelineId Optional pipeline identifier for conflict-log observability.
     * @param int|null $groupIndex Optional outer group position for conflict-log observability.
     * @return array<int, array{0: ReflectionProperty, 1: mixed}> Pairs of property and merged value.
     */
    private static function mergedValues(PipelineContext $baseline, array $finalContexts, ?string $pipelineId, ?int $groupIndex): array
    {
        $changes = [];

        foreach (self::mergeableProperties($baseline) as $property) {
            $propertyName = $property->getName();
            $baselineValue = $property->isInitialized($baseline) ? $property->getValue($baseline) : null;
            $log = ['pipelineId' => $pipelineId, 'groupIndex' => $groupIndex, 'propertyName' => $propertyName];
            $appliedBySubIndex = null;
            $appliedValue = $baselineValue;

            foreach ($finalContexts as $subIndex => $finalContext) {
                if (! $finalContext instanceof PipelineContext || ! $property->isInitialized($finalContext)) {
                    continue;
                }

                $finalValue = $property->getValue($finalContext);

                if ($finalValue === null) {
                    if ($baselineValue !== null) {
                        Log::debug('Pipeline parallel null-write ignored', $log + ['subIndex' => $subIndex]);
                    }

                    continue;
                }

                if (self::same($finalValue, $baselineValue)) {
                    continue;
                }

                if (is_array($baselineValue) && is_array($finalValue) && is_array($appliedValue)) {
                    $appliedValue = self::mergeArray($baselineValue, $appliedValue, $finalValue, $log + ['subIndex' => $subIndex]);
                } else {
                    if ($appliedBySubIndex !== null && ! self::same($appliedValue, $finalValue)) {
                        Log::warning('Pipeline parallel context merge conflict', $log + [
                            'previousSubIndex' => $appliedBySubIndex,
                            'overridingSubIndex' => $subIndex,
                        ]);
                    }

                    $appliedValue = $finalValue;
                }

                $appliedBySubIndex = $subIndex;
            }

            if ($appliedBySubIndex !== null) {
                $changes[] = [$property, $appliedValue];
            }
        }

        return $changes;
    }

    /**
     * Merge one sub-step's array delta against the baseline into the value accumulated so far.
     *
     * @param array<array-key, mixed> $baseline The array before the group ran.
     * @param array<array-key, mixed> $accumulated The array merged from the previous sub-steps.
     * @param array<array-key, mixed> $final The array as left by the current sub-step.
     * @param array<string, mixed> $log Observability context for conflict warnings.
     * @return array<array-key, mixed> The new accumulated array.
     */
    private static function mergeArray(array $baseline, array $accumulated, array $final, array $log): array
    {
        if ($baseline !== [] && array_is_list($baseline)) {
            $baselineCount = count($baseline);
            $extendsBaseline = array_is_list($final)
                && count($final) >= $baselineCount
                && self::same(array_slice($final, 0, $baselineCount), $baseline);

            if ($extendsBaseline && array_is_list($accumulated)) {
                return array_merge($accumulated, array_slice($final, $baselineCount));
            }

            // Any other change to a list cannot be expressed as a delta:
            // the whole array of the current sub-step wins.
            Log::warning('Pipeline parallel context merge conflict', $log);

            return $final;
        }

        // Associative or empty baseline: keys added with an integer index
        // are appended, string keys are written, nested arrays recurse.

        foreach ($final as $key => $value) {
            if (! array_key_exists($key, $baseline)) {
                if (is_int($key)) {
                    $accumulated[] = $value;

                    continue;
                }

                if (array_key_exists($key, $accumulated) && ! self::same($accumulated[$key], $value)) {
                    Log::warning('Pipeline parallel context merge conflict', $log + ['key' => $key]);
                }

                $accumulated[$key] = $value;

                continue;
            }

            if (self::same($value, $baseline[$key])) {
                continue;
            }

            $current = $accumulated[$key] ?? null;

            if (is_array($value) && is_array($baseline[$key]) && is_array($current)) {
                $accumulated[$key] = self::mergeArray($baseline[$key], $current, $value, $log + ['key' => $key]);

                continue;
            }

            if (! self::same($current, $baseline[$key]) && ! self::same($current, $value)) {
                Log::warning('Pipeline parallel context merge conflict', $log + ['key' => $key]);
            }

            $accumulated[$key] = $value;
        }

        return $accumulated;
    }

    /**
     * Compare two values by value, objects and arrays included.
     *
     * @param mixed $left The first value.
     * @param mixed $right The second value.
     * @return bool True when both values are equal.
     */
    private static function same(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ((is_array($left) || is_object($left)) && (is_array($right) || is_object($right))) {
            return serialize($left) === serialize($right);
        }

        return false;
    }

    /**
     * List the mergeable properties declared by a context class and its parents.
     *
     * @param PipelineContext $context The baseline context.
     * @return array<int, ReflectionProperty> Non-static, non-readonly properties of every visibility.
     */
    private static function mergeableProperties(PipelineContext $context): array
    {
        $properties = [];

        for ($class = new ReflectionClass($context); $class !== false && $class->getName() !== PipelineContext::class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->isReadOnly() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                $properties[] = $property;
            }
        }

        return $properties;
    }
}
