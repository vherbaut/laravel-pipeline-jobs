<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Facades\Pipeline;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PendingPipelineDispatch;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Testing\FakePipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Testing\PipelineFake;

/**
 * Reflection-based parity test ensuring PendingPipelineDispatch exposes every
 * non-terminal public method declared on PipelineBuilder.
 *
 * When a future story adds a new fluent method to PipelineBuilder, this test
 * fails until the proxy is mirrored onto PendingPipelineDispatch. The allowlist
 * below captures the methods intentionally excluded from the dispatch surface
 * per AC #6 / AC #7 of Story 7.3 and the wrapper's own lifecycle methods.
 */

/** Methods on PipelineBuilder that must NOT be proxied (spec-mandated exclusions). */
const DISPATCH_PROXY_EXCLUDED_BUILDER_METHODS = [
    'run',          // dispatch() IS the execution verb (AC #6)
    'build',        // internal definition verb (AC #7)
    'toListener',   // listen() is the registration verb (AC #7)
    'return',       // dispatch() discards the return value (AC #6)
    'getContext',   // context inspection belongs on a retained builder (AC #7)
];

/** Non-proxy methods on PendingPipelineDispatch (lifecycle + control, not mirrored from the builder). */
const DISPATCH_WRAPPER_NON_PROXY_METHODS = [
    '__construct',
    '__destruct',
    '__clone',
    '__serialize',
    'cancel',
];

it('PendingPipelineDispatch proxies every non-terminal public method on PipelineBuilder', function (): void {
    $builderMethods = collect((new ReflectionClass(PipelineBuilder::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $m) => $m->isStatic() || $m->isConstructor())
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->reject(fn (string $name) => in_array($name, DISPATCH_PROXY_EXCLUDED_BUILDER_METHODS, true))
        ->values()
        ->all();

    $wrapperMethods = collect((new ReflectionClass(PendingPipelineDispatch::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->all();

    $missing = array_values(array_diff($builderMethods, $wrapperMethods));

    expect($missing)->toBe([], sprintf(
        'PipelineBuilder exposes public method(s) [%s] that are not proxied on PendingPipelineDispatch. '
        .'Either add the proxy method or add the method to DISPATCH_PROXY_EXCLUDED_BUILDER_METHODS with an AC reference.',
        implode(', ', $missing),
    ));
});

it('PendingPipelineDispatch does NOT expose any of the excluded terminal builder methods', function (): void {
    $wrapperMethods = collect((new ReflectionClass(PendingPipelineDispatch::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->all();

    foreach (DISPATCH_PROXY_EXCLUDED_BUILDER_METHODS as $excluded) {
        expect($wrapperMethods)->not->toContain($excluded, sprintf(
            'PendingPipelineDispatch must not expose the terminal method %s() per AC #6/#7.',
            $excluded,
        ));
    }
});

it('PendingPipelineDispatch proxies reverse() and keeps returning the wrapper', function (): void {
    $wrapper = new PendingPipelineDispatch(new PipelineBuilder);
    $returned = $wrapper->reverse();
    $wrapper->cancel();

    expect($returned)->toBe($wrapper);
});

it('every PendingPipelineDispatch public method is either a proxy or a declared non-proxy', function (): void {
    $builderMethods = collect((new ReflectionClass(PipelineBuilder::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $m) => $m->isStatic() || $m->isConstructor())
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->all();

    $wrapperMethods = collect((new ReflectionClass(PendingPipelineDispatch::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->all();

    $unknown = array_values(array_diff(
        $wrapperMethods,
        $builderMethods,
        DISPATCH_WRAPPER_NON_PROXY_METHODS,
    ));

    expect($unknown)->toBe([], sprintf(
        'PendingPipelineDispatch exposes public method(s) [%s] that are neither proxies nor in DISPATCH_WRAPPER_NON_PROXY_METHODS. '
        .'Declare the intent explicitly to avoid drift.',
        implode(', ', $unknown),
    ));
});

// The fake builder and the facade must expose the same surface as
// the production classes, so a method added on one side cannot be forgotten
// on the other.

/** Public methods of FakePipelineBuilder that have no PipelineBuilder counterpart. */
const FAKE_BUILDER_ONLY_METHODS = [
    'record',   // @internal entry point used by the listener and dispatch paths under a fake
];

/** Public methods of the facade roots that are not reachable or not meant to be called through the facade. */
const FACADE_UNTAGGED_METHODS = [
    'recordPipeline', // called by FakePipelineBuilder, not by test code
];

/**
 * List the public instance method names of a class.
 *
 * @param class-string $class
 * @return array<int, string>
 */
function publicInstanceMethods(string $class): array
{
    return collect((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $m) => $m->isStatic() || str_starts_with($m->getName(), '__'))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->sort()
        ->values()
        ->all();
}

it('FakePipelineBuilder exposes exactly the public surface of PipelineBuilder', function (): void {
    $builder = publicInstanceMethods(PipelineBuilder::class);
    $fake = array_values(array_diff(publicInstanceMethods(FakePipelineBuilder::class), FAKE_BUILDER_ONLY_METHODS));

    expect(array_values(array_diff($builder, $fake)))->toBe([], 'Missing on FakePipelineBuilder.')
        ->and(array_values(array_diff($fake, $builder)))->toBe([], 'Extra on FakePipelineBuilder.');
});

it('the Pipeline facade declares an @method tag for every public method of its roots', function (): void {
    $facade = new ReflectionClass(Pipeline::class);
    preg_match_all('/@method\s+static\s+.*?\s(\w+)\(/', (string) $facade->getDocComment(), $matches);
    $tagged = $matches[1];
    $declared = collect($facade->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $m) => $m->getDeclaringClass()->getName() === Pipeline::class)
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->all();

    $rootMethods = collect((new ReflectionClass(JobPipeline::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->merge(publicInstanceMethods(PipelineFake::class))
        ->unique()
        ->reject(fn (string $name) => in_array($name, FACADE_UNTAGGED_METHODS, true) || in_array($name, $declared, true))
        ->values()
        ->all();

    expect(array_values(array_diff($rootMethods, $tagged)))->toBe([], 'Missing @method tags on the Pipeline facade.')
        ->and(array_values(array_diff($tagged, $rootMethods)))->toBe([], '@method tags without a matching method.');
});
