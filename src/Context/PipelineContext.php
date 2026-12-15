<?php

declare(strict_types=1);

namespace Vherbaut\LaravelPipelineJobs\Context;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use Vherbaut\LaravelPipelineJobs\Exceptions\ContextSerializationFailed;

/**
 * Base class for pipeline context objects.
 *
 * Extend this class with typed properties to pass structured,
 * type-safe data between pipeline steps. Properties are serialized
 * into each job's payload via PHP's native serialization.
 * Eloquent models are handled transparently via SerializesModels.
 */
class PipelineContext
{
    use SerializesModels;

    /**
     * Validate that all properties on this context are serializable.
     *
     * Checks every non-static property declared by the context class and its
     * parents, whatever its visibility. Closures, resources and anonymous
     * classes get a dedicated message. Arrays and objects are then
     * serialized one property at a time, so a closure or resource nested
     * at any depth is reported with the name of the property holding it.
     * Eloquent models are skipped because SerializesModels stores them as
     * identifiers.
     *
     * @return void
     * @throws ContextSerializationFailed When a property holds a non-serializable value.
     */
    public function validateSerializable(): void
    {
        foreach (self::declaredProperties($this) as $property) {
            if (! $property->isInitialized($this)) {
                continue;
            }

            $value = $property->getValue($this);

            if ($value === null || is_scalar($value) || $value instanceof Model) {
                continue;
            }

            if ($value instanceof Closure) {
                throw ContextSerializationFailed::forProperty(
                    static::class,
                    $property->getName(),
                    'Closures are not serializable',
                );
            }

            if (is_resource($value)) {
                throw ContextSerializationFailed::forProperty(
                    static::class,
                    $property->getName(),
                    'Resources are not serializable',
                );
            }

            if (is_object($value) && (new ReflectionClass($value))->isAnonymous()) {
                throw ContextSerializationFailed::forProperty(
                    static::class,
                    $property->getName(),
                    'Anonymous classes are not serializable',
                );
            }

            try {
                serialize($value);
            } catch (Throwable $exception) {
                throw ContextSerializationFailed::forProperty(
                    static::class,
                    $property->getName(),
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * List the non-static properties declared by a context class and its parents, private ones included.
     *
     * @param PipelineContext $context The context to inspect.
     * @return array<int, ReflectionProperty>
     */
    private static function declaredProperties(PipelineContext $context): array
    {
        $properties = [];

        for ($class = new ReflectionClass($context); $class !== false && $class->getName() !== self::class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                $properties[] = $property;
            }
        }

        return $properties;
    }
}
