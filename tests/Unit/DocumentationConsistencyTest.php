<?php

declare(strict_types=1);

use Vherbaut\LaravelPipelineJobs\Exceptions\PipelineThrottled;
use Vherbaut\LaravelPipelineJobs\JobPipeline;
use Vherbaut\LaravelPipelineJobs\PendingPipelineDispatch;
use Vherbaut\LaravelPipelineJobs\PipelineBuilder;
use Vherbaut\LaravelPipelineJobs\Step;
use Vherbaut\LaravelPipelineJobs\StepDefinition;
use Vherbaut\LaravelPipelineJobs\Testing\PipelineFake;

// The API the documentation shows must exist,
// and the English documentation must not carry internal planning ids or
// French typography.

/**
 * Read every documentation file, keyed by its path relative to the package root.
 *
 * @param bool $englishOnly Restrict to docs/en and README.md.
 * @return array<string, string>
 */
function documentationFiles(bool $englishOnly = false): array
{
    $root = dirname(__DIR__, 2);
    $paths = array_merge(glob($root.'/docs/en/*.md') ?: [], [$root.'/README.md']);

    if (! $englishOnly) {
        $paths = array_merge($paths, glob($root.'/docs/fr/*.md') ?: [], [$root.'/README-fr.md']);
    }

    $files = [];

    foreach ($paths as $path) {
        $files[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
    }

    return $files;
}

it('only chains StepDefinition methods on Step::make() in the docs', function (): void {
    $unknown = [];

    foreach (documentationFiles() as $file => $content) {
        preg_match_all('/Step::make\([^)]*\)((?:\s*->\s*\w+\((?:[^()]|\([^()]*\))*\))+)/', $content, $chains);

        foreach ($chains[1] as $chain) {
            preg_match_all('/->\s*(\w+)\(/', $chain, $methods);

            foreach ($methods[1] as $method) {
                if (! method_exists(StepDefinition::class, $method)) {
                    $unknown[] = "{$file}: {$method}()";
                }
            }
        }
    }

    expect(array_values(array_unique($unknown)))->toBe([]);
});

it('only reads existing PipelineThrottled properties in the docs', function (): void {
    $unknown = [];

    foreach (documentationFiles() as $file => $content) {
        preg_match_all('/\$throttled->(\w+)/', $content, $properties);

        foreach ($properties[1] as $property) {
            if (! property_exists(PipelineThrottled::class, $property)) {
                $unknown[] = "{$file}: {$property}";
            }
        }
    }

    expect($unknown)->toBe([]);
});

it('carries no internal planning ids in the docs', function (): void {
    $found = [];

    foreach (documentationFiles() as $file => $content) {
        if (preg_match_all('/\b(N?FR\d+|BUG-\d+|earlier stories|stories précédentes)\b/u', $content, $matches)) {
            $found[] = $file.': '.implode(', ', array_unique($matches[1]));
        }
    }

    expect($found)->toBe([]);
});

it('uses English punctuation before colons in the English docs', function (): void {
    $found = [];

    foreach (documentationFiles(englishOnly: true) as $file => $content) {
        foreach (explode("\n", $content) as $number => $line) {
            if (preg_match('/[a-z)`*] :( |$)/', $line)) {
                $found[] = $file.':'.($number + 1);
            }
        }
    }

    expect($found)->toBe([]);
});

it('takes a $pipelineIndex on every assertion except the four documented ones', function (): void {
    $withoutIndex = collect((new ReflectionClass(PipelineFake::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $m) => str_starts_with($m->getName(), 'assert'))
        ->reject(fn (ReflectionMethod $m) => collect($m->getParameters())->contains(fn (ReflectionParameter $p) => $p->getName() === 'pipelineIndex'))
        ->map(fn (ReflectionMethod $m) => $m->getName())
        ->sort()
        ->values()
        ->all();

    expect($withoutIndex)->toBe(['assertNoPipelinesRan', 'assertPipelineRan', 'assertPipelineRanTimes', 'assertPipelineRanWith']);

    foreach (['docs/en/testing.md', 'docs/fr/testing.md'] as $file) {
        foreach ($withoutIndex as $method) {
            expect(documentationFiles()[$file])->toContain("`{$method}()`");
        }
    }
});

it('documents every public method and symbol in the API reference', function (string $file): void {
    $doc = documentationFiles()[$file];
    $missing = [];

    foreach ([JobPipeline::class, Step::class, PipelineBuilder::class, PendingPipelineDispatch::class, PipelineFake::class] as $class) {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (str_starts_with($method->getName(), '__') || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            if (! preg_match('/`'.$method->getName().'\(/', $doc) && ! preg_match('/`'.$method->getName().'`/', $doc)) {
                $missing[] = class_basename($class).'::'.$method->getName();
            }
        }
    }

    foreach (['PipelineThrottled', 'PipelineConcurrencyLimitExceeded', 'PipelineStepCompleted', 'PipelineStepFailed', 'PipelineCompleted', 'PipelineException'] as $symbol) {
        if (! str_contains($doc, $symbol)) {
            $missing[] = $symbol;
        }
    }

    expect($missing)->toBe([]);
})->with(['docs/en/api-reference.md', 'docs/fr/api-reference.md']);
