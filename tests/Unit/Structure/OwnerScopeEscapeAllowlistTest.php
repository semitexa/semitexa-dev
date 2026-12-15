<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Structure;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\OwnerScopeEscapes;

/**
 * Every escape from the owner scope in the repository's code is on this list
 * (tk-osbase-owner-scope).
 *
 * `acrossOwners()` and `OwnerScope::across()` read and write every account's
 * rows of an #[OwnerScoped] model. Each call is operator code someone reviewed,
 * so a call that is not listed here fails, naming its file, method and line. The
 * reader is orm:owner-escapes' own (OwnerScopeEscapes): it lists a call it
 * cannot prove belongs to another class, so this list errs on the long side.
 */
final class OwnerScopeEscapeAllowlistTest extends TestCase
{
    /** Why this guard exists; ai:verify prints it when the guard fails (PhpunitFailureHeadline). */
    public const RATIONALE = 'Why: an acrossOwners() call reads the rows of every account of an owner-scoped model, so each one is operator code someone reviewed and listed here; no incident on record (a guard from the start of the owner scope, 2026-12-12).';

    /**
     * `<path relative to the project root>::<method>` => why that method may
     * see every owner. The method, not the file: another method of the same
     * class that starts reading across owners fails (CodeRabbit, dev#385).
     */
    private const ALLOWED = [
        'packages/semitexa-os/src/Application/Service/ConversationStore.php::nextTurnsOfOneOwner' => 'nextTurnsOfOneOwner(): the weaver, a background timer with no account, keeps one cursor over every conversation of the site and weaves each batch, one person\'s turns, for that person; every other read and write of the transcript stays in the signed-in person\'s scope.',
        'packages/semitexa-platform-user/src/Application/Service/AccountUsage.php::report' => 'report(): the operator\'s usage view (usage:show) sums every account\'s entries; record() and used() stay in the signed-in account\'s scope.',
    ];

    #[Test]
    public function every_escape_from_the_owner_scope_is_on_the_list(): void
    {
        $root = self::projectRoot();
        $trees = self::sourceTrees($root);
        // A workspace whose packages/ is empty (or gone) would read as clean.
        self::assertGreaterThan(20, count($trees), 'the scan sees almost no package');
        $unlisted = [];
        foreach ((new OwnerScopeEscapes())->find($trees) as $escape) {
            $where = str_replace($root . '/', '', $escape['file']) . '::' . self::enclosingFunction($escape['file'], $escape['line']);
            if (!array_key_exists($where, self::allowed())) {
                $unlisted[] = $where . ' (line ' . $escape['line'] . ')';
            }
        }

        self::assertSame(
            [],
            $unlisted,
            "A call reads or writes every account's rows of an #[OwnerScoped] model outside the list.\n"
            . "Pass the owner instead (forOwner(\$id)), or add `path::method` to ALLOWED with the reason that method must see every owner.",
        );
    }

    /** An empty answer is what a clean repository looks like, so the reader has to prove it still finds a call. */
    #[Test]
    public function the_reader_still_finds_an_escape(): void
    {
        $dir = sys_get_temp_dir() . '/owner-escape-allowlist-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents($dir . '/Export.php', "<?php\n\$rows = \$repository->acrossOwners(\$token)->findBy([]);\n");

            self::assertSame([['file' => realpath($dir) . '/Export.php', 'line' => 2]], (new OwnerScopeEscapes())->find([$dir]));
        } finally {
            @unlink($dir . '/Export.php');
            @rmdir($dir);
        }
    }

    /** An entry names a method: a call is matched to the function it sits in, and a call in another method of the same file is not. */
    #[Test]
    public function an_escape_is_matched_to_the_method_it_sits_in(): void
    {
        $dir = sys_get_temp_dir() . '/owner-escape-method-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents($dir . '/Usage.php', implode("\n", [
                '<?php',
                'abstract class Usage',
                '{',
                '    abstract protected function shape(): array;',
                '    public function report(): array',
                '    {',
                '        return array_map(function ($row) { return $this->all->acrossOwners($t)->findById($row); }, $ids);',
                '    }',
                '',
                '    public function used(): int',
                '    {',
                '        $total = fn () => $this->all->acrossOwners($t)->count();',
                '        function helper() { return $x->acrossOwners($t)->count(); }',
                '        return $this->all->acrossOwners($t)->count() + $total();',
                '    }',
                '}',
                '$late = $repository->acrossOwners($t)->findBy([]);',
                '',
            ]));
            $file = (string) realpath($dir . '/Usage.php');

            self::assertSame(
                // A closure and an arrow function keep their method; a nested named
                // function is its own; a call after every body is nobody's.
                ['report', 'used', 'helper', 'used', ''],
                array_map(static fn (array $e): string => self::enclosingFunction($e['file'], $e['line']), (new OwnerScopeEscapes())->find([$dir])),
            );
            self::assertSame('', self::enclosingFunction($file, 1), 'a line above every function belongs to none');
        } finally {
            @unlink($dir . '/Usage.php');
            @rmdir($dir);
        }
    }

    /**
     * The named function whose body holds the escape on $line: the method a
     * call in a class sits in. A closure or an arrow function inside it has
     * no name and keeps it; a named function nested in it is its own. ''
     * outside every named function (file level, a property's default).
     * Braces are counted, so a call after a method's body is not that method's.
     */
    private static function enclosingFunction(string $file, int $line): string
    {
        $source = file_get_contents($file);
        self::assertIsString($source, $file . ' cannot be read');
        $tokens = \PhpToken::tokenize($source);
        /** @var list<array{0: string, 1: int}> $open named functions whose body is open, with its brace depth */
        $open = [];
        $depth = 0;
        $pending = null;
        foreach ($tokens as $i => $token) {
            if ($token->is(T_FUNCTION)) {
                // `function &name(`: skip whitespace, comments and a by-reference mark.
                for ($j = $i + 1; isset($tokens[$j]) && ($tokens[$j]->isIgnorable() || $tokens[$j]->text === '&'); $j++);
                $pending = isset($tokens[$j]) && $tokens[$j]->is(T_STRING) ? $tokens[$j]->text : null;
            } elseif ($token->text === ';' && $pending !== null) {
                // An abstract or interface method: no body.
                $pending = null;
            } elseif ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
                if ($pending !== null) {
                    $open[] = [$pending, $depth];
                    $pending = null;
                }
            } elseif ($token->text === '}') {
                if ($open !== [] && $open[count($open) - 1][1] === $depth) {
                    array_pop($open);
                }
                $depth--;
            } elseif ($token->line === $line && $token->is(T_STRING) && in_array($token->text, ['acrossOwners', 'across'], true)) {
                return $open === [] ? '' : $open[count($open) - 1][0];
            }
        }

        return '';
    }

    /** @return array<string, string> */
    private static function allowed(): array
    {
        return self::ALLOWED;
    }

    /** @return list<string> the app and every package's sources */
    private static function sourceTrees(string $root): array
    {
        // Listed entry by entry, not globbed: glob() drops a directory it
        // cannot enter, and a package it drops would read as clean.
        $packages = scandir($root . '/packages');
        self::assertIsArray($packages, 'packages/ cannot be listed');
        $trees = [$root . '/src'];
        foreach ($packages as $name) {
            $package = $root . '/packages/' . $name;
            if ($name === '.' || $name === '..' || !is_dir($package)) {
                continue;
            }
            $entries = @scandir($package);
            self::assertIsArray($entries, "packages/{$name} cannot be listed");
            // From the listing, not is_dir(): a package directory that can be
            // listed but not entered hides its src/ from is_dir().
            if (in_array('src', $entries, true)) {
                self::assertIsArray(@scandir($package . '/src'), "packages/{$name}/src cannot be listed");
                $trees[] = $package . '/src';
            }
        }

        return $trees;
    }

    private static function projectRoot(): string
    {
        // __DIR__ is packages/semitexa-dev/tests/Unit/Structure: five levels up is the project root.
        return dirname(__DIR__, 5);
    }
}
