<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Dependencies;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyLint;

/**
 * tk-lint-dependencies-gate: the two rules over a workspace of three
 * packages, a (requires b), b, and core, with a baseline of the test's own.
 */
final class DependencyLintTest extends TestCase
{
    private string $root = '';

    private string $baseline = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-dependency-lint-' . bin2hex(random_bytes(4));
        $this->package('a', 'A', ['semitexa/b']);
        $this->package('b', 'B', []);
        $this->package('c', 'C', []);
        $this->package('core', 'Core', []);
        $this->baseline = $this->root . '/baseline.json';
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_load_of_a_required_package_passes(): void
    {
        $this->php('a', 'src/Uses.php', 'namespace Semitexa\\A; final class Uses { public function f() { return new \\Semitexa\\B\\Thing(); } }');

        self::assertSame([], DependencyLint::check($this->root, [], $this->baseline)['problems']);
    }

    #[Test]
    public function a_load_of_a_package_not_required_fails_by_file_and_package(): void
    {
        $this->php('a', 'src/Uses.php', 'namespace Semitexa\\A; final class Uses { public function f() { return new \\Semitexa\\C\\Thing(); } }');

        $problems = DependencyLint::check($this->root, [], $this->baseline)['problems'];

        self::assertCount(1, $problems);
        self::assertStringStartsWith('semitexa/a src/Uses.php loads a class of semitexa/c, which semitexa/a does not require.', $problems[0]);
    }

    #[Test]
    public function a_guarded_load_or_a_type_does_not(): void
    {
        $this->php('a', 'src/Guarded.php', 'namespace Semitexa\\A; final class Guarded { public function f(?\\Semitexa\\C\\Typed $t) { if (class_exists(\\Semitexa\\C\\Thing::class)) { return new \\Semitexa\\C\\Thing(); } } }');

        self::assertSame([], DependencyLint::check($this->root, [], $this->baseline)['problems']);
    }

    #[Test]
    public function core_may_not_load_another_package_even_one_it_requires(): void
    {
        $this->package('core', 'Core', ['semitexa/b']);
        $this->php('core', 'src/Boot.php', 'namespace Semitexa\\Core; final class Boot { public function f() { \\Semitexa\\B\\Thing::make(); } }');

        $problems = DependencyLint::check($this->root, [], $this->baseline)['problems'];

        self::assertCount(1, $problems);
        self::assertStringStartsWith('semitexa/core src/Boot.php loads a class of semitexa/b: core is the bottom layer', $problems[0]);
    }

    #[Test]
    public function the_baseline_keeps_a_file_it_names_and_no_other(): void
    {
        $this->php('a', 'src/Old.php', 'namespace Semitexa\\A; final class Old { public function f() { return new \\Semitexa\\C\\Thing(); } }');
        DependencyLint::writeBaseline($this->baseline, ['semitexa/a -> semitexa/c' => ['src/Old.php']]);
        self::assertSame([], DependencyLint::check($this->root, [], $this->baseline)['problems'], 'the baselined file passes');

        $this->php('a', 'config/New.php', 'namespace Semitexa\\A; \\Semitexa\\C\\Thing::make();');
        $problems = DependencyLint::check($this->root, [], $this->baseline)['problems'];

        self::assertCount(1, $problems, 'a second file with the same edge is new');
        self::assertStringStartsWith('semitexa/a config/New.php loads', $problems[0]);
    }

    #[Test]
    public function a_fixed_entry_is_reported_and_shrink_removes_it_and_adds_nothing(): void
    {
        $this->php('a', 'src/Old.php', 'namespace Semitexa\\A; final class Old {}');
        $this->php('a', 'src/Still.php', 'namespace Semitexa\\A; final class Still { public function f() { return new \\Semitexa\\C\\Thing(); } }');
        DependencyLint::writeBaseline($this->baseline, ['semitexa/a -> semitexa/c' => ['src/Old.php', 'src/Still.php']]);

        $result = DependencyLint::check($this->root, [], $this->baseline);
        self::assertSame(['semitexa/a -> semitexa/c src/Old.php'], $result['stale']);

        self::assertSame(1, DependencyLint::shrink($result['breaches'], $this->baseline));
        self::assertSame(['semitexa/a -> semitexa/c' => ['src/Still.php']], DependencyLint::readBaseline($this->baseline));
    }

    #[Test]
    public function only_the_packages_of_the_given_files_are_read(): void
    {
        $this->php('b', 'src/Bad.php', 'namespace Semitexa\\B; final class Bad { public function f() { return new \\Semitexa\\C\\Thing(); } }');

        self::assertSame(['semitexa/a'], DependencyLint::packagesOf($this->root, ['packages/semitexa-a/src/X.php', 'src/modules/Y.php']));
        self::assertSame([], DependencyLint::check($this->root, ['semitexa/a'], $this->baseline)['problems']);
        self::assertCount(1, DependencyLint::check($this->root, ['semitexa/b'], $this->baseline)['problems']);
    }

    #[Test]
    public function verify_runs_it_for_package_code_and_manifests_only(): void
    {
        self::assertTrue(DependencyLint::covers('packages/semitexa-api/composer.json'));
        self::assertTrue(DependencyLint::covers('packages/semitexa-api/src/Pipeline/X.php'));
        self::assertTrue(DependencyLint::covers('packages/semitexa-ssr/resources/views/page.twig'));
        self::assertFalse(DependencyLint::covers('packages/semitexa-api/tests/Unit/XTest.php'));
        self::assertFalse(DependencyLint::covers('src/modules/Shop/Application/X.php'));
    }

    /** @param list<string> $require */
    private function package(string $dir, string $namespace, array $require): void
    {
        @mkdir($this->root . '/packages/semitexa-' . $dir, 0o777, true);
        file_put_contents($this->root . '/packages/semitexa-' . $dir . '/composer.json', (string) json_encode([
            'name' => 'semitexa/' . $dir,
            'require' => array_fill_keys($require, '*'),
            'autoload' => ['psr-4' => ['Semitexa\\' . $namespace . '\\' => 'src/']],
        ]));
    }

    private function php(string $package, string $path, string $code): void
    {
        $file = $this->root . '/packages/semitexa-' . $package . '/' . $path;
        @mkdir(dirname($file), 0o777, true);
        file_put_contents($file, "<?php\n" . $code . "\n");
    }
}
