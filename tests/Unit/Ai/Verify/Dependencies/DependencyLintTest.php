<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Dependencies;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyLint;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyScan;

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

        $result = DependencyLint::check($this->root, [], $this->baseline);
        // Read, not skipped: every package scanned, and the load is seen as an edge it may have (review, dev#355).
        self::assertSame(4, $result['scanned']);
        self::assertSame(['src/Uses.php'], DependencyScan::edgesOf('semitexa/a', $this->root . '/packages/semitexa-a', DependencyScan::workspace($this->root)['namespaces'])['semitexa/b']['hard'] ?? null);
        self::assertSame([], $result['breaches']);
        self::assertSame([], $result['problems']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function calls(): iterable
    {
        yield 'a function the polyfill does not have' => ["return mb_strcut('a', 0);", 1];
        yield 'named in full, and in capitals' => ["return \\MB_StrCut('a', 0);", 1];
        yield 'with a comment in between' => ["return mb_strcut/* bytes */('a', 0);", 1];
        yield 'handed on' => ["return array_map(mb_strcut(...), []);", 1];
        yield 'one the polyfill has' => ["return mb_substr('a', 0);", 0];
        yield 'asked about first' => ["return function_exists('mb_strcut') ? mb_strcut('a', 0) : 'a';", 0];
        yield 'asked about by the full name' => ["return \\function_exists('mb_strcut') ? mb_strcut('a', 0) : 'a';", 0];
        yield 'an argument of that name' => ["return strlen(mb_strcut: 'a');", 0];
        yield 'another one asked about' => ["return \\function_exists('mb_substr') ? mb_strcut('a', 0) : 'a';", 1];
        yield 'a method, and a class, of that name' => ["return [\$this->mb_strcut('a'), \$this?->mb_strcut('a'), self::mb_strcut('a'), new mb_strcut('a')];", 0];
        yield 'asked about by the name of the argument' => ["return \\function_exists(function: 'mb_strcut') ? mb_strcut('a', 0) : 'a';", 0];
        yield 'asked about with a comma after the name' => ["return \\function_exists('mb_strcut',) ? mb_strcut('a', 0) : 'a';", 0];
        yield 'asked about a longer name' => ["return \\function_exists('mb_strcut' . '_other') ? mb_strcut('a', 0) : 'a';", 1];
        yield 'asked of an object, not of PHP' => ["return \$this->function_exists('mb_strcut') ? mb_strcut('a', 0) : 'a';", 1];
        yield 'a method that returns by reference' => ["} public function &mb_strcut() { return \$this->a;", 0];
        yield 'its answer taken by reference' => ["foreach ([1] as \$a) { \$b = \$a &mb_strcut('a', 0); }", 1];
        yield 'only spoken of' => ["return 'mb_strcut(1)'; // mb_strcut(1)", 0];
    }

    /** tk-functions-no-polyfill-has: nothing said that a PHP without mbstring dies in a few places. */
    #[Test]
    #[RequiresPhpExtension('mbstring')]
    #[DataProvider('calls')]
    public function a_function_no_polyfill_has_is_named_where_the_extension_is_not_required(string $body, int $found): void
    {
        $this->polyfill('acme/polyfill-mbstring', '{"provide": {"ext-mbstring": "*"}}', ['bootstrap80.php' => "if (!function_exists('mb_substr')) { function mb_substr(\$a) {} } // no function mb_strcut() here"]);
        $source = "namespace Semitexa\\A;\nfinal class Cuts {\npublic function f() { {$body} } }";
        $this->php('a', 'src/Cuts.php', $source);

        $problems = DependencyLint::check($this->root, [], $this->baseline)['problems'];

        self::assertCount($found, $problems, implode("\n", $problems));
        foreach ($problems as $problem) {
            self::assertStringStartsWith('semitexa/a src/Cuts.php:4 calls mb_strcut(), which the polyfill of mbstring does not have', $problem);
        }
        $this->package('a', 'A', ['semitexa/b', 'ext-mbstring']);
        $this->php('a', 'src/Cuts.php', $source);
        self::assertSame([], DependencyLint::check($this->root, [], $this->baseline)['problems'], 'the extension is required');
    }

    /** @return iterable<string, array{string, int}> */
    public static function imports(): iterable
    {
        yield 'under another name' => ['use function mb_strcut as cut;', 1];
        yield 'among others' => ['use function strlen as length, mb_strcut as cut;', 1];
        yield 'under its own, and not called' => ['use function mb_strcut;', 0];
        yield 'a method of a trait' => ['final class Cuts { use Other { mb_strcut as cut; } }', 0];
    }

    /** Review, dev#433: `use function mb_strcut as cut; cut('a', 0);` calls it, and no call names it. */
    #[Test]
    #[RequiresPhpExtension('mbstring')]
    #[DataProvider('imports')]
    public function a_function_imported_under_another_name_is_called(string $import, int $found): void
    {
        $this->polyfill('acme/polyfill-mbstring', '{"provide": {"ext-mbstring": "*"}}');
        $this->php('a', 'src/Cuts.php', "namespace Semitexa\\A;\n" . $import);

        self::assertCount($found, DependencyLint::check($this->root, [], $this->baseline)['problems']);
    }

    /** Review, dev#433: what a polyfill has is what any of them declares, wherever its manifest says. */
    #[Test]
    #[RequiresPhpExtension('mbstring')]
    public function what_the_polyfills_have_is_read_from_all_of_them(): void
    {
        $this->php('a', 'src/Cuts.php', "namespace Semitexa\\A;\nreturn [mb_strcut('a', 0), mb_substr('a', 0), mb_strlen('a')];");
        $named = fn (): array => preg_replace('/^.* calls (\w+)\(\).*$/s', '$1', DependencyLint::check($this->root, [], $this->baseline)['problems']);

        self::assertSame([], $named(), 'no polyfill, no rule');
        $this->polyfill('acme/polyfill-mbstring', '{"provide": {"ext-mbstring": "*"}}', ['bootstrap.php' => 'use function mb_strlen; use function mb_strcut as cut; function &MB_SubStr($a) {} final class Mb { public static function mb_strlen($a) {} }']);
        self::assertSame(['mb_strcut', 'mb_strlen'], $named(), 'neither a method nor an import is the function');
        $this->polyfill('other/polyfill-mbstring', '{"provide": {"ext-mbstring": "*"}, "autoload": {"files": ["src/functions.php"]}}', ['src/functions.php' => 'function mb_strcut($a) {}']);
        self::assertSame(['mb_strlen'], $named(), 'the other one has it, in a file its manifest names');
    }

    /** Review, dev#433: Symfony's polyfills of parts of intl do not say what they stand for. */
    #[Test]
    #[RequiresPhpExtension('intl')]
    public function a_polyfill_of_a_part_of_intl_is_known_by_its_name(): void
    {
        $this->php('a', 'src/Money.php', "namespace Semitexa\\A;\nreturn [normalizer_normalize('a'),\nnumfmt_create('uk', 1)];");
        $this->polyfill('symfony/polyfill-php80', '{}');
        self::assertSame([], DependencyLint::check($this->root, [], $this->baseline)['problems'], 'that one is of PHP itself');
        $this->polyfill('symfony/polyfill-intl-normalizer', '{}', ['bootstrap.php' => 'function normalizer_normalize($a) {}']);

        $problems = DependencyLint::check($this->root, [], $this->baseline)['problems'];

        self::assertCount(1, $problems);
        self::assertStringStartsWith('semitexa/a src/Money.php:4 calls numfmt_create(), which the polyfill of intl does not have', $problems[0]);
    }

    /** Review, dev#433: with nothing to compare with, the lint passed. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"provide": {"ext-nosuchthing": "*"}}', 'This PHP has no nosuchthing'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"provide": {"ext-mbstring"', 'polyfill-x/composer.json is not a JSON object'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"autoload": {"files": ["gone.php"]}}', 'polyfill-x/gone.php'])]
    public function a_polyfill_that_cannot_be_compared_fails_the_lint(string $manifest, string $why): void
    {
        $this->polyfill('acme/polyfill-x', $manifest);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($why);
        DependencyLint::check($this->root, [], $this->baseline);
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

        $result = DependencyLint::check($this->root, [], $this->baseline);
        self::assertSame(4, $result['scanned']);
        // Seen, and seen as soft: the edge is there with no hard load.
        $edges = DependencyScan::edgesOf('semitexa/a', $this->root . '/packages/semitexa-a', DependencyScan::workspace($this->root)['namespaces']);
        self::assertArrayHasKey('semitexa/c', $edges);
        self::assertSame([], $edges['semitexa/c']['hard'] ?? []);
        self::assertSame([], $result['problems']);
    }

    /** Review, dev#355: a manifest that reads but is not JSON would drop its package from the scan. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\TestWith(['{"name": "semitexa/b",'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['[]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"semitexa/b"'])]
    public function a_manifest_that_is_not_a_json_object_fails_the_lint(string $manifest): void
    {
        file_put_contents($this->root . '/packages/semitexa-b/composer.json', $manifest);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('packages/semitexa-b/composer.json is not a JSON object');
        DependencyLint::check($this->root, [], $this->baseline);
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

    /** Review, dev#355: a file it cannot read fails the lint; it added no edge and passed before. */
    #[Test]
    public function a_file_it_cannot_read_fails_the_lint(): void
    {
        $this->php('a', 'src/Hidden.php', 'namespace Semitexa\\A; final class Hidden { public function f() { return new \\Semitexa\\C\\Thing(); } }');
        // A dangling link a directory listing still returns as a file name: whoever
        // runs the test (root reads a file of any mode) cannot open it.
        symlink($this->root . '/nowhere.php', $this->root . '/packages/semitexa-a/src/Gone.php');
        $e = null;
        try {
            DependencyLint::check($this->root, [], $this->baseline);
        } catch (\RuntimeException $e) {
        }

        self::assertNotNull($e, 'an unreadable file passed the lint');
        self::assertStringContainsString('packages/semitexa-a/src/Gone.php cannot be read', $e->getMessage());
    }

    /** Review, dev#355: a manifest it cannot read is no reason to drop the package from the map. */
    #[Test]
    public function a_manifest_it_cannot_read_fails_the_lint(): void
    {
        mkdir($this->root . '/packages/gone', 0o777, true);
        symlink($this->root . '/nowhere.json', $this->root . '/packages/gone/composer.json');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('packages/gone/composer.json cannot be read');
        DependencyLint::check($this->root, [], $this->baseline);
    }

    /** Review, dev#355: a baseline that was not written is said, not counted as shrunk. */
    #[Test]
    public function a_baseline_it_cannot_write_fails_the_shrink(): void
    {
        // A directory where the file goes: the write fails, whoever runs it.
        mkdir($this->baseline);

        try {
            DependencyLint::writeBaseline($this->baseline, []);
            self::fail('a baseline that could not be written was taken as written');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be written', $e->getMessage());
        }
        self::assertSame([], glob($this->root . '/baseline.json.*.tmp') ?: [], 'no temporary file is left');
    }

    /** Review, dev#355: written beside the baseline and renamed, never half a file. */
    #[Test]
    public function a_baseline_is_replaced_whole(): void
    {
        file_put_contents($this->baseline, '{"edges": {"semitexa/a -> semitexa/c": ["src/Old.php"]}}');

        DependencyLint::writeBaseline($this->baseline, ['semitexa/a -> semitexa/c' => ['src/New.php']]);

        self::assertSame(['semitexa/a -> semitexa/c' => ['src/New.php']], DependencyLint::readBaseline($this->baseline));
        self::assertSame([], glob($this->root . '/baseline.json.*.tmp') ?: []);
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

    /** @param array<string, string> $files their PHP, by path */
    private function polyfill(string $package, string $manifest, array $files = []): void
    {
        $dir = $this->root . '/vendor/' . $package;
        foreach (['composer.json' => $manifest] + array_map(static fn (string $php): string => '<?php ' . $php, $files) as $path => $text) {
            is_dir(dirname($dir . '/' . $path)) || mkdir(dirname($dir . '/' . $path), 0o777, true);
            file_put_contents($dir . '/' . $path, $text);
        }
    }

    private function php(string $package, string $path, string $code): void
    {
        $file = $this->root . '/packages/semitexa-' . $package . '/' . $path;
        @mkdir(dirname($file), 0o777, true);
        file_put_contents($file, "<?php\n" . $code . "\n");
    }
}
