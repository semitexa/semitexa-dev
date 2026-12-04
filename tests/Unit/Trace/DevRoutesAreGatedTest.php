<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
        self::assertGreaterThanOrEqual(20, count($routes), 'the scan found the /__ payloads: ' . implode(', ', array_keys($routes)));

        $ungated = [];
        foreach ($routes as $payload => $path) {
            $handler = $this->handlerOf($payload);
            if ($handler === null) {
                $ungated[] = "{$path} ({$payload}): no handler found";
                continue;
            }
            $source = (string) file_get_contents($handler);
            if (preg_match('/function handle\(.*?\{(.*)/s', $source, $body) !== 1
                || preg_match('/\$this->gate->allows(DevTools)?\(\)/', $body[1]) !== 1) {
                $ungated[] = "{$path} ({$payload}): " . basename($handler) . ' does not ask $this->gate';
            }
        }

        self::assertSame([], $ungated);
    }

    /** @return array<string, string> payload class => path */
    private function devRoutes(): array
    {
        $routes = [];
        foreach (glob(self::SRC . '/Payload/Request/*.php') ?: [] as $file) {
            if (preg_match("/path:\\s*'(\\/__[^']*)'/", (string) file_get_contents($file), $m) === 1) {
                $routes[basename($file, '.php')] = $m[1];
            }
        }
        ksort($routes);

        return $routes;
    }

    private function handlerOf(string $payload): ?string
    {
        foreach (glob(self::SRC . '/Handler/PayloadHandler/*.php') ?: [] as $file) {
            if (preg_match('/#\[AsPayloadHandler\(payload:\s*' . preg_quote($payload, '/') . '::class/', (string) file_get_contents($file)) === 1) {
                return $file;
            }
        }

        return null;
    }
}
