<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Keeps php/stubs/sorocharge.stub.php honest: every class and function the
 * loaded extension defines (test hooks aside) must appear in the stub with
 * the same parent, finality, methods, and parameter names, and vice versa.
 */
final class StubsTest extends TestCase
{
    private const STUB = __DIR__ . '/../../php/stubs/sorocharge.stub.php';
    private const TEST_HOOKS_STUB = __DIR__ . '/../stubs/test-hooks.stub.php';

    /**
     * The loaded extension's classes and functions. With $testHooks, only the
     * `Sorocharge\Internal\*` functions the `test-hooks` feature adds;
     * without, everything else.
     *
     * @return array{classes: array<string, array<string, mixed>>, functions: array<string, list<string>>}
     */
    private static function extensionSurface(bool $testHooks = false): array
    {
        $ext = new \ReflectionExtension('sorocharge');
        $classes = [];
        foreach ($testHooks ? [] : $ext->getClasses() as $class) {
            $methods = [];
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                $methods[$method->getName()] = array_map(static fn ($p) => $p->getName(), $method->getParameters());
            }
            ksort($methods);
            $classes[$class->getName()] = [
                'parent' => $class->getParentClass() ? $class->getParentClass()->getName() : null,
                'final' => $class->isFinal(),
                'methods' => $methods,
            ];
        }
        $functions = [];
        foreach ($ext->getFunctions() as $function) {
            if (str_starts_with($function->getName(), 'Sorocharge\\Internal\\') !== $testHooks) {
                continue; // test hooks are checked against their own stub
            }
            $functions[$function->getName()] = array_map(static fn ($p) => $p->getName(), $function->getParameters());
        }
        ksort($classes);
        ksort($functions);
        return ['classes' => $classes, 'functions' => $functions];
    }

    /**
     * Parses a stub's declarations without loading it (the names are taken).
     *
     * @return array{classes: array<string, array{parent: ?string, final: bool, methods: array<string, list<string>>}>, functions: array<string, list<string>>}
     */
    private static function stubSurface(string $path): array
    {
        $source = file_get_contents($path);
        self::assertIsString($source, "cannot read $path");
        $tokens = \PhpToken::tokenize($source);
        $namespace = '';
        $classes = [];
        $methods = [];
        $functions = [];
        $currentClass = null;
        $depth = 0;
        $classDepth = null;
        $final = false;
        $n = count($tokens);

        $nextName = static function (int $i) use ($tokens, $n): array {
            for ($j = $i + 1; $j < $n; $j++) {
                if (in_array($tokens[$j]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    return [$tokens[$j]->text, $j];
                }
            }
            throw new \LogicException('name expected');
        };
        $params = static function (int $i) use ($tokens, $n): array {
            $names = [];
            $paren = 0;
            for ($j = $i; $j < $n; $j++) {
                if ($tokens[$j]->text === '(') {
                    $paren++;
                } elseif ($tokens[$j]->text === ')') {
                    if (--$paren === 0) {
                        break;
                    }
                } elseif ($paren === 1 && $tokens[$j]->id === T_VARIABLE) {
                    $names[] = substr($tokens[$j]->text, 1);
                }
            }
            return $names;
        };
        $resolve = static function (string $name, string $namespace): string {
            return str_starts_with($name, '\\') ? substr($name, 1) : ($namespace === '' ? $name : "$namespace\\$name");
        };

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t->id === T_NAMESPACE) {
                [$namespace] = $nextName($i);
            } elseif ($t->id === T_FINAL) {
                $final = true;
            } elseif ($t->id === T_CLASS) {
                [$name, $i] = $nextName($i);
                $currentClass = $resolve($name, $namespace);
                $parent = null;
                if ($tokens[$i + 2]->id === T_EXTENDS) {
                    [$parentName, $i] = $nextName($i + 2);
                    $parent = $resolve($parentName, $namespace);
                }
                $classes[$currentClass] = ['parent' => $parent, 'final' => $final, 'methods' => []];
                $methods[$currentClass] = [];
                $final = false;
                $classDepth = $depth;
            } elseif ($t->id === T_FUNCTION) {
                [$name, $j] = $nextName($i);
                if ($currentClass !== null) {
                    $methods[$currentClass][$name] = $params($j);
                } else {
                    $functions[$resolve($name, $namespace)] = $params($j);
                }
                $i = $j;
            } elseif ($t->text === '{') {
                $depth++;
            } elseif ($t->text === '}') {
                $depth--;
                if ($currentClass !== null && $depth === $classDepth) {
                    $currentClass = null;
                }
            }
        }
        foreach ($classes as $class => $shape) {
            $classMethods = $methods[$class] ?? [];
            ksort($classMethods);
            $classes[$class] = ['parent' => $shape['parent'], 'final' => $shape['final'], 'methods' => $classMethods];
        }
        ksort($classes);
        ksort($functions);
        return ['classes' => $classes, 'functions' => $functions];
    }

    public function testStubMatchesTheLoadedExtension(): void
    {
        self::assertEquals(self::extensionSurface(), self::stubSurface(self::STUB));
    }

    /** tests/stubs/test-hooks.stub.php, which PHPStan analyses the suite against, matches the test build. */
    #[Group('needs-test-hooks')]
    public function testTestHooksStubMatchesTheTestBuild(): void
    {
        $hooks = self::extensionSurface(testHooks: true);
        self::assertNotSame([], $hooks['functions'], 'this build exposes no test hooks');
        self::assertEquals($hooks, self::stubSurface(self::TEST_HOOKS_STUB));
    }
}
