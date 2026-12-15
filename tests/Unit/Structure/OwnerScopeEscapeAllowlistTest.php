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
 * so a call that is not listed here fails, naming its file and line. The
 * reader is orm:owner-escapes' own (OwnerScopeEscapes): it lists a call it
 * cannot prove belongs to another class, so this list errs on the long side.
 */
final class OwnerScopeEscapeAllowlistTest extends TestCase
{
    /** Why this guard exists; ai:verify prints it when the guard fails (PhpunitFailureHeadline). */
    public const RATIONALE = 'Why: an acrossOwners() call reads the rows of every account of an owner-scoped model, so each one is operator code someone reviewed and listed here; no incident on record (a guard from the start of the owner scope, 2026-12-12).';

    /** path relative to the project root => why this file may see every owner. */
    private const ALLOWED = [
        'packages/semitexa-platform-user/src/Application/Service/AccountUsage.php' => 'report(): the operator\'s usage view (usage:show) sums every account\'s entries; record() and used() stay in the signed-in account\'s scope.',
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
            $path = str_replace($root . '/', '', $escape['file']);
            if (!array_key_exists($path, self::allowed())) {
                $unlisted[] = $path . ':' . $escape['line'];
            }
        }

        self::assertSame(
            [],
            $unlisted,
            "A call reads or writes every account's rows of an #[OwnerScoped] model outside the list.\n"
            . "Pass the owner instead (forOwner(\$id)), or add the file to ALLOWED with the reason it must see every owner.",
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
