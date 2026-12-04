<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Dependencies;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyScan;

/**
 * tk-lint-dependencies-gate: how a name of another package's class is read.
 * A load (hard) is what breaks an install that leaves the package out.
 */
final class DependencyScanTest extends TestCase
{
    private const HEAD = "<?php\nnamespace Semitexa\\A;\nuse Semitexa\\B\\Thing;\nuse Semitexa\\B\\Other as Alias;\n";

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function sources(): iterable
    {
        yield 'new' => ['function f() { return new Thing(); }', ['Semitexa\\B\\Thing' => 'hard']];
        yield 'a static call' => ['function f() { Thing::make(); }', ['Semitexa\\B\\Thing' => 'hard']];
        yield '::class' => ['function f($c) { return $c->get(Thing::class); }', ['Semitexa\\B\\Thing' => 'hard']];
        yield 'an alias' => ['function f() { return new Alias(); }', ['Semitexa\\B\\Other' => 'hard']];
        yield 'extends and implements' => ['final class X extends Thing implements Alias {}', ['Semitexa\\B\\Other' => 'hard', 'Semitexa\\B\\Thing' => 'hard']];
        yield 'a trait' => ['final class X { use Thing; }', ['Semitexa\\B\\Thing' => 'hard']];
        yield 'a fully qualified new' => ['function f() { return new \\Semitexa\\C\\Far(); }', ['Semitexa\\C\\Far' => 'hard']];
        yield 'a type' => ['function f(?Thing $t): Alias { return $t; }', ['Semitexa\\B\\Other' => 'soft', 'Semitexa\\B\\Thing' => 'soft']];
        yield 'instanceof and catch' => ['function f($t) { try { return $t instanceof Thing; } catch (Alias $e) {} }', ['Semitexa\\B\\Other' => 'soft', 'Semitexa\\B\\Thing' => 'soft']];
        yield 'an attribute, enum arguments too' => ['#[Thing(mode: Alias::Read)] final class X {}', ['Semitexa\\B\\Other' => 'soft', 'Semitexa\\B\\Thing' => 'soft']];
        yield 'guarded by class_exists' => ['function f() { if (class_exists(Thing::class)) { Thing::make(); } }', ['Semitexa\\B\\Thing' => 'guarded']];
        yield "guarded by a container's has()" => ['function f($c) { if ($c->has(Thing::class)) { return $c->get(Thing::class); } }', ['Semitexa\\B\\Thing' => 'guarded']];
        yield 'guarded by a string' => ["function f() { if (\\class_exists('Semitexa\\\\B\\\\Thing')) { Thing::make(); } }", ['Semitexa\\B\\Thing' => 'guarded']];
        yield 'a guard for another class guards nothing else' => ['function f() { if (class_exists(Alias::class)) { Thing::make(); } }', ['Semitexa\\B\\Other' => 'guarded', 'Semitexa\\B\\Thing' => 'hard']];
        yield 'a string' => ["const X = 'Semitexa\\\\C\\\\Named';", ['Semitexa\\C\\Named' => 'string']];
        yield 'a method or argument named like the alias' => ['function f($o) { $o->Thing(); return $o->x(Thing: 1); }', []];
        yield 'a comment' => ['/** @var \\Semitexa\\C\\Doc */ // new \\Semitexa\\C\\Doc()', []];
        // Review, dev#355.
        yield 'a closure capture is no import' => ['$f = function () use ($c) { return new \\Semitexa\\C\\Far($c); };', ['Semitexa\\C\\Far' => 'hard']];
        yield 'a trait adaptation, then another trait' => ['final class X { use Thing { f as g; } use Alias; }', ['Semitexa\\B\\Other' => 'hard', 'Semitexa\\B\\Thing' => 'hard']];
        yield 'a namespace-relative name' => ['function f() { return new namespace\\Sub\\Near(); }', ['Semitexa\\A\\Sub\\Near' => 'hard']];
        yield 'an alias in another case' => ['function f() { thing::make(); return new alias(); }', ['Semitexa\\B\\Other' => 'hard', 'Semitexa\\B\\Thing' => 'hard']];
    }

    /** @param array<string, string> $expected */
    #[Test]
    #[DataProvider('sources')]
    public function a_name_is_read_as_a_load_only_where_it_loads_the_class(string $body, array $expected): void
    {
        self::assertSame($expected, DependencyScan::referencesInPhp(self::HEAD . $body));
    }

    /** Review, dev#355: `namespace X { use ...; }` reads its imports, and so does the global `namespace { }`. */
    #[Test]
    public function the_imports_of_a_bracketed_namespace_are_read(): void
    {
        $found = DependencyScan::referencesInPhp("<?php\nnamespace Semitexa\\A {\nuse Semitexa\\B\\Thing;\nfunction f() { return new Thing(); }\n}\nnamespace {\nuse Semitexa\\C\\Far;\nFar::x();\n}\n");

        self::assertSame(['Semitexa\\B\\Thing' => 'hard', 'Semitexa\\C\\Far' => 'hard'], $found);
    }

    #[Test]
    public function a_grouped_import_is_read(): void
    {
        $found = DependencyScan::referencesInPhp("<?php\nnamespace Semitexa\\A;\nuse Semitexa\\B\\{Thing, Sub\\Deep as D};\nnew Thing(); D::x();\n");

        self::assertSame(['Semitexa\\B\\Sub\\Deep' => 'hard', 'Semitexa\\B\\Thing' => 'hard'], $found);
    }

    #[Test]
    public function the_longest_namespace_owns_a_class(): void
    {
        $namespaces = ['Semitexa\\Platform\\Ui' => 'semitexa/platform-ui', 'Semitexa\\Platform' => 'semitexa/platform'];

        self::assertSame('semitexa/platform-ui', DependencyScan::owner('\\Semitexa\\Platform\\Ui\\Form', $namespaces));
        self::assertSame('semitexa/platform', DependencyScan::owner('Semitexa\\Platform\\Other', $namespaces));
        self::assertNull(DependencyScan::owner('Semitexa\\PlatformX\\Y', $namespaces));
    }
}
