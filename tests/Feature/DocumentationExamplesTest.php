<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Finder\Finder;
use Vherbaut\LaravelPipelineJobs\Context\PipelineContext;
use Vherbaut\LaravelPipelineJobs\Exceptions\PipelineException;
use Vherbaut\LaravelPipelineJobs\Exceptions\StepExecutionFailed;

/**
 * Collect the PHP blocks of the READMEs and docs that build a pipeline.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function documentationExamples(): array
{
    $root = dirname(__DIR__, 2);
    $paths = ["{$root}/README.md", "{$root}/README-fr.md"];

    foreach (Finder::create()->files()->in(["{$root}/docs/en", "{$root}/docs/fr"])->name('*.md')->sortByName() as $file) {
        $paths[] = $file->getPathname();
    }

    $examples = [];

    foreach ($paths as $path) {
        $markdown = (string) file_get_contents($path);
        preg_match_all('/^```php\n(.*?)^```/ms', $markdown, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as [$code, $offset]) {
            if (! preg_match('/\b(JobPipeline|Pipeline|Step)::/', $code)) {
                continue;
            }

            $line = substr_count($markdown, "\n", 0, $offset) + 1;
            $label = substr($path, strlen($root) + 1).":{$line}";
            $examples[$label] = [$label, $code];
        }
    }

    return $examples;
}

/**
 * Resolve a short class name used without import in an example.
 *
 * @param string $shortName The unqualified class name.
 * @return string|null The matching class name, or null for a class that belongs to the reader.
 */
function documentedClass(string $shortName): ?string
{
    $package = 'Vherbaut\\LaravelPipelineJobs\\';
    $namespaces = ['', $package, "{$package}Facades\\", "{$package}Context\\", "{$package}Concerns\\", "{$package}Contracts\\", "{$package}Enums\\", "{$package}Events\\", "{$package}Exceptions\\", 'Illuminate\\Support\\Facades\\'];

    foreach ($namespaces as $namespace) {
        $class = $namespace.$shortName;

        if (class_exists($class) || interface_exists($class) || trait_exists($class)) {
            return $class;
        }
    }

    return null;
}

/**
 * Build a stand-in for every variable an example leaves to the reader.
 *
 * @param string $namespace The namespace the example is evaluated in.
 * @param string $code The PHP code of the example.
 * @return array<string, object>
 */
function documentedVariables(string $namespace, string $code): array
{
    preg_match_all('/\$(?!this\b)([a-z]\w*)/i', $code, $matches);

    $variables = [];

    foreach (array_unique($matches[1]) as $name) {
        $shortName = ucfirst($name);

        if (str_ends_with($name, 'Callback')) {
            $variables[$name] = static function (): void {};

            continue;
        }

        if (in_array($name, ['context', 'ctx'], true)) {
            $variables[$name] = new PipelineContext;

            continue;
        }

        if (preg_match("/\bclass {$shortName}\b/", $code) || documentedClass($shortName) !== null) {
            continue;
        }

        $class = "{$namespace}\\{$shortName}";
        $variables[$name] = new $class;
    }

    return $variables;
}

/**
 * Tell a wrong use of the package apart from a limit of the stand-ins.
 *
 * @param Throwable $exception The exception raised by an example.
 * @return bool
 */
function isPackageMisuse(Throwable $exception): bool
{
    if ($exception instanceof PipelineException) {
        return true;
    }

    return str_contains($exception->getMessage(), 'Vherbaut\\LaravelPipelineJobs\\')
        && ! str_contains($exception->getMessage(), 'DocumentationExample\\');
}

/**
 * Evaluate an example and return the exception that proves it misuses the package.
 *
 * @param string $label A unique label for the example.
 * @param string $code The PHP code of the example.
 * @return Throwable|null
 */
function documentationMisuse(string $label, string $code): ?Throwable
{
    $namespace = 'DocumentationExample\\Example'.md5($label);

    Bus::fake();

    try {
        (static function () use ($namespace, $code): void {
            extract(documentedVariables($namespace, $code));

            eval("namespace {$namespace}; function it(mixed ...\$arguments): void {} function doOtherWork(): void {} {$code}");
        })();
    } catch (ParseError $error) {
        return str_contains($code, '...') ? null : $error;
    } catch (AssertionFailedError|StepExecutionFailed) {
        return null;
    } catch (Throwable $exception) {
        return isPackageMisuse($exception) ? $exception : null;
    }

    return null;
}

beforeAll(function (): void {
    spl_autoload_register(static function (string $class): void {
        if (! str_starts_with($class, 'DocumentationExample\\')) {
            return;
        }

        $separator = (int) strrpos($class, '\\');
        $namespace = substr($class, 0, $separator);
        $shortName = substr($class, $separator + 1);
        $documentedClass = documentedClass($shortName);

        if ($documentedClass !== null) {
            class_alias($documentedClass, $class);

            return;
        }

        $parent = str_ends_with($shortName, 'Context')
            ? 'extends \\'.PipelineContext::class
            : '';

        eval(<<<PHP
            namespace {$namespace};

            class {$shortName} {$parent}
            {
                public int \$id = 1;

                public function __construct(mixed ...\$arguments) {}

                public function handle(): void {}

                public function __get(string \$name): mixed { return \$this; }

                public function __call(string \$name, array \$arguments): mixed { return \$this; }

                public static function __callStatic(string \$name, array \$arguments): mixed { return null; }

                public function __toString(): string { return 'value'; }
            }
            PHP);
    });
});

it('uses the package as documented', function (string $label, string $code): void {
    expect(documentationMisuse($label, $code)?->getMessage())->toBeNull();
})->with(documentationExamples());

it('detects an example that misuses the package', function (string $code): void {
    expect(documentationMisuse($code, $code))->not->toBeNull();
})->with([
    'wrong argument type' => ['JobPipeline::make([StepA::class])->compensateWith([Undo::class]);'],
    'missing argument' => ['JobPipeline::make([StepA::class])->when(fn () => true);'],
    'invalid composition' => ['JobPipeline::parallel([JobPipeline::nest(JobPipeline::make([StepA::class]))]);'],
    'syntax error' => ['JobPipeline::make([StepA::class]'],
]);
