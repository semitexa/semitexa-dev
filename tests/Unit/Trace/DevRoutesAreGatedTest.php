<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsPayloadHandler;

/**
 * tk-dev-surfaces-closed-on-public-host: a trial project runs in dev mode on
 * a public VM, so every /__ surface this package serves has to refuse a
 * caller that is not this machine. Who counts as this machine is
 * ThisMachine's question (core, ThisMachineTest has the public-VM cases).
 * This holds the other half: no /__ route reaches its work without asking
 * ObservatoryPanelGate first. A new route that forgets the gate fails here,
 * by name.
 */
final class DevRoutesAreGatedTest extends TestCase
{
    private const SRC = __DIR__ . '/../../../src/Application';

    #[Test]
    public function every_dev_route_asks_the_gate_before_its_work(): void
    {
        $routes = $this->devRoutes();
        // Read first: an empty scan would leave nothing to refuse.
        self::assertGreaterThanOrEqual(20, count($routes), 'the scan found the /__ payloads: ' . implode(', ', $routes));

        $handlers = $this->handlers();
        $ungated = [];
        foreach ($routes as $payload => $path) {
            $handler = $handlers[$payload] ?? null;
            if ($handler === null) {
                $ungated[] = "{$path} ({$payload}): no handler found";
                continue;
            }
            // The body of handle() alone, by its lines: a gate call in another
            // method of the handler does not count (review, dev#352).
            $method = new \ReflectionMethod($handler, 'handle');
            $lines = file((string) $method->getFileName()) ?: [];
            self::assertNotSame([], $lines, "{$handler} is readable");
            $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            // Asked in a shape that refuses (review, dev#352): a refusal that
            // returns, or a ternary whose protected work is the yes branch.
            // A bare call whose answer is dropped does not count.
            // The negated call anywhere in one if's condition, and the block
            // under that condition opens with its return.
            $refuses = preg_match('/if \(((?!\)\s*\{).)*!\$this->gate->allows(?:DevTools)?\(\)((?!\)\s*\{).)*\)\s*\{\s*return\b/s', $body) === 1;
            $guards = preg_match('/=\s*(?:[^;=]*&&\s*)?\$this->gate->allows(?:DevTools)?\(\)\s*\?/s', $body) === 1;
            if (!$refuses && !$guards) {
                $ungated[] = "{$path} ({$payload}): {$handler}::handle() does not refuse on \$this->gate";
            }
        }

        self::assertSame([], $ungated);
    }

    /**
     * Every payload class in Payload/Request whose route attribute names a
     * /__ path, read from the attribute itself: any quoting, any attribute
     * that takes a path (review, dev#352). A file whose class does not load
     * fails the test rather than dropping out of it.
     *
     * @return array<class-string, string> payload class => path
     */
    private function devRoutes(): array
    {
        $routes = [];
        foreach ($this->classesIn('Payload/Request', 'Semitexa\\Dev\\Application\\Payload\\Request\\') as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes() as $attribute) {
                $path = $attribute->getArguments()['path'] ?? null;
                if (is_string($path) && str_starts_with($path, '/__')) {
                    $routes[$class] = $path;
                }
            }
        }
        ksort($routes);

        return $routes;
    }

    /** @return array<class-string, class-string> payload class => handler class */
    private function handlers(): array
    {
        $handlers = [];
        foreach ($this->classesIn('Handler/PayloadHandler', 'Semitexa\\Dev\\Application\\Handler\\PayloadHandler\\') as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes(AsPayloadHandler::class) as $attribute) {
                $payload = $attribute->getArguments()['payload'] ?? null;
                // Failed, not skipped: discovery registers whatever string it is
                // given, and only lint:handlers would say (review, dev#352).
                self::assertTrue(is_string($payload) && class_exists($payload), "{$class} names a payload class that loads");
                $handlers[$payload] = $class;
            }
        }

        return $handlers;
    }

    /** @return list<class-string> */
    private function classesIn(string $dir, string $namespace): array
    {
        $files = glob(self::SRC . '/' . $dir . '/*.php') ?: [];
        self::assertNotSame([], $files, "{$dir} has classes");
        $classes = [];
        foreach ($files as $file) {
            // Read here, whatever the autoloader already holds: a class loaded
            // by an earlier test would hide a file that can no longer be read
            // (review, dev#352).
            self::assertIsString(@file_get_contents($file), "{$file} is readable");
            $class = $namespace . basename($file, '.php');
            self::assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class), "{$file} declares {$class}");
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
