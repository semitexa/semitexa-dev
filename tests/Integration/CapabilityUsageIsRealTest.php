<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Api\ApiCatalog;
use Semitexa\Dev\Application\Service\Capability\FrameworkCapabilityCatalog;

/**
 * A capability's usage is copied by agents, so a name in it that no longer exists
 * teaches something false with authority. Example classes are the reader's own and
 * are not checked; the framework's attributes, parents and static calls are.
 */
final class CapabilityUsageIsRealTest extends TestCase
{
    #[Test]
    public function the_names_in_every_usage_exist(): void
    {
        $discovery = new ClassDiscovery();
        $discovery->initialize();
        $api = ApiCatalog::forFramework($discovery->getClassMap(), ProjectRoot::get());

        $wrong = [];
        $checked = 0;
        foreach ((new FrameworkCapabilityCatalog($discovery))->all() as $capability) {
            $usage = $capability['usage'];
            if ($usage === '') {
                continue;
            }
            $checked++;
            $imports = self::imports($usage);
            foreach ($imports as $class) {
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                    $wrong[] = "{$capability['id']}: no class {$class}";
                }
            }
            // What the usage imports is meant, and no other class of that short name.
            $resolve = static fn (string $name): array => isset($imports[$name]) ? [$imports[$name]] : $api->resolve($name);

            preg_match_all('/#\[([A-Z]\w+)/', $usage, $attributes);
            preg_match_all('/\b(?:implements|extends)\s+([A-Z]\w+)/', $usage, $parents);
            foreach ([...$attributes[1], ...$parents[1]] as $name) {
                if ($resolve($name) === []) {
                    $wrong[] = "{$capability['id']}: no class {$name}";
                }
            }

            preg_match_all('/\b([A-Z]\w+)::([a-z]\w*)\(/', $usage, $calls, PREG_SET_ORDER);
            foreach ($calls as [, $class, $method]) {
                $resolved = $resolve($class);
                if ($resolved === []) {
                    $wrong[] = "{$capability['id']}: no class {$class}";
                }
                foreach ($resolved as $candidate) {
                    /** @var class-string $candidate */
                    if (!(new ReflectionClass($candidate))->hasMethod($method)) {
                        $wrong[] = "{$capability['id']}: no method {$class}::{$method}";
                    }
                }
            }
        }

        $this->assertGreaterThan(5, $checked, 'the usages this test exists for are not being found');
        $this->assertSame([], $wrong);
    }

    /** `RetryPolicy` and `HttpResponse` are two classes of the framework each; the example of http.client says which. */
    #[Test]
    public function the_imports_of_a_usage_are_read(): void
    {
        $this->assertSame([
            'Test' => 'PHPUnit\\Framework\\Attributes\\Test',
            'HttpResponse' => 'Semitexa\\Core\\Http\\Client\\HttpResponse',
            'RetryPolicy' => 'Semitexa\\Core\\Http\\Client\\RetryPolicy',
        ], self::imports(<<<'USAGE'
            use PHPUnit\Framework\Attributes\Test;
            use Semitexa\Core\Http\Client\{HttpResponse, RetryPolicy};

            final class Example
            {
                use SomeTrait;
            }
            USAGE));
    }

    /** @return array<string, string> the short names a usage imports => the classes, those of a group too */
    private static function imports(string $usage): array
    {
        $imports = [];
        preg_match_all('/^use ([A-Z]\w*(?:\\\\\w+)+)(?:\\\\\{([^}]+)\})?;$/m', $usage, $uses, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($uses as [, $name, $group]) {
            foreach ($group === null ? [$name] : array_map(static fn (string $one): string => $name . '\\' . trim($one), explode(',', $group)) as $class) {
                $imports[substr($class, (int) strrpos($class, '\\') + 1)] = $class;
            }
        }

        return $imports;
    }
}
