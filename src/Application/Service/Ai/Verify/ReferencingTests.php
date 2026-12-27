<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The tests written for a class that are not named after it, and the tests that read a file with no class in it
 * ({@see planned()}).
 *
 * The planner picks a test by file name: `GetThingHandlerTest` for
 * `GetThingHandler`. A test named after what it checks (`UiFlowFindingsOutputTest`
 * for `ReviewGraphFindingsCommand`) was never picked, and verify passed while it
 * failed (project-graph#50: a full package run caught it).
 *
 * So a test counts as the class's when its source names the class by its FULL
 * name, as a `use` import or a leading-backslash reference, and it lives in the
 * same package's tests (the project's `tests/` for a file outside packages/).
 * A grouped import (`use Ns\{A, B};`) counts, and a changed file may declare its
 * namespace with a semicolon or with braces. Left out on purpose, so the plan
 * stays small and the limit is plain: a test in another package, and a test that
 * only mentions the short name.
 *
 * A file that exists and cannot be read is an error naming it: skipping it would
 * plan fewer tests and pass.
 */
final class ReferencingTests
{
    private const string TESTS = '~Test\.php\z~';

    /** What stands beside the tests for their use: a trait, a class, the harness that runs a script in node. */
    private const string SUPPORT = '~(?:(?<!Test)\.php|\.[cm]?js)\z~';

    /** @var array<string, array<string, string>> which files of which test root => project-relative path => source */
    private array $sources = [];

    /** @var \Closure(string): (string|false) */
    private readonly \Closure $read;

    /** @param (\Closure(string): (string|false))|null $read how a file is read; a seam for tests */
    public function __construct(private readonly string $projectRoot, ?\Closure $read = null)
    {
        $this->read = $read ?? static fn (string $path): string|false => @file_get_contents($path);
    }

    /**
     * Keyed by path: two test files may share a class name (one per
     * package, or twice in one package's tests), and each is a test to run.
     *
     * @return array<string, string> project-relative path => test class name
     */
    public function of(string $changedRelPath): array
    {
        $class = $this->declared($this->projectRoot . '/' . $changedRelPath);
        if ($class === null) {
            return [];
        }
        [$fullName, $shortName] = $class;
        // An optional leading backslash makes it a fully qualified reference; a match inside a longer namespace or name does not count.
        $pattern = '~(?<![\w\\\\])\\\\?' . preg_quote($fullName, '~') . '(?![\w\\\\])~';
        $found = [];
        foreach ($this->sourcesIn(self::testRootOf($changedRelPath)) as $relPath => $source) {
            if (str_contains($source, $shortName) && (preg_match($pattern, $source) === 1 || self::inGroupedImport($source, $fullName))) {
                $found[$relPath] = basename($relPath, '.php');
            }
        }
        // In path order: which of two same-named files keeps the class-name
        // target must not depend on the directory walk.
        ksort($found);

        return $found;
    }

    /**
     * The tests that name a script, a stylesheet, a template, a shell script or a locale pack. Such a change brought no test
     * at all, and a signed check passed over a renamed function that four tests beside it knew by its old name
     * (platform-ui#123).
     *
     * A test names the file by its whole file name, or it names a trait or a harness of its package's tests that does. A
     * locale pack it names by its folder, for it reads all the languages there. A renamed file is looked for by its old name
     * too, as what it was and where it was, and one that is gone by the name it had. Left out: a file without an extension
     * (`bin/semitexa` stands in the text of every command), a name put together from parts, and a test in another package.
     *
     * A name may stand in a comment, so the file does not count as read by such a test ({@see VerificationTarget::$namedOnly}).
     *
     * @param array<string, VerificationTarget> $phpunitTargets
     *
     * @return array<string, VerificationTarget>
     */
    public function planned(ChangedFile $file, array $phpunitTargets): array
    {
        foreach (array_filter([$file->path, $file->originalPath]) as $path) {
            $name = self::calledIn($path);
            if ($name === null) {
                continue;
            }
            $names = [$name];
            foreach ($this->naming([$name], self::testRootOf($path), self::SUPPORT) as $support) {
                array_push($names, basename($support), basename($support, '.php')); // its file, and the class or trait in it
            }
            foreach ($this->naming($names, self::testRootOf($path), self::TESTS) as $test) {
                $phpunitTargets = ChangedTestTargets::named($test, $file->path, basename($path), $phpunitTargets);
            }
        }

        return $phpunitTargets;
    }

    /** What a test calls a file with no class in it; null for a file nothing is looked for. */
    private static function calledIn(string $path): ?string
    {
        return match ((new ChangedFileClassifier())->classify($path)->kind) {
            ChangedFile::KIND_LOCALE_PACK => 'View/locales',
            ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::KIND_STYLESHEET, ChangedFile::KIND_TEMPLATE, ChangedFile::KIND_SHELL_SCRIPT => str_contains(basename($path), '.') ? basename($path) : null,
            default => null,
        };
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> the paths of the files that name one of them, in order
     */
    private function naming(array $names, string $testRoot, string $files): array
    {
        // Whole names: neither `ui-core.js` nor `core.json` names `core.js`.
        $pattern = '~(?<![\w.-])(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $names)) . ')(?![\w-]|\.\w)~';
        $found = array_keys(array_filter($this->sourcesIn($testRoot, $files), static fn (string $source): bool => preg_match($pattern, $source) === 1));
        sort($found);

        return $found;
    }

    /**
     * `use Ns\{A, Sub\B as C};`: the prefix before the braces joined to a member is the full name. The prefix need not be the
     * whole namespace of the class, so `use Acme\Foo\{Console\FindingsCommand}` names `Acme\Foo\Console\FindingsCommand`.
     */
    private static function inGroupedImport(string $source, string $fullName): bool
    {
        if (preg_match_all('/\buse\s+\\\\?([\w\\\\]+)\\\\\{([^}]*)\}/', $source, $groups, PREG_SET_ORDER) < 1) {
            return false;
        }
        foreach ($groups as $group) {
            foreach (explode(',', $group[2]) as $member) {
                $name = trim((string) preg_replace('/\s+as\s+\w+\s*\z/i', '', trim($member)));
                if ($name !== '' && $group[1] . '\\' . $name === $fullName) {
                    return true;
                }
            }
        }

        return false;
    }

    /** `packages/<name>/tests` for a file of a package, `tests` for any other. */
    private static function testRootOf(string $relPath): string
    {
        return preg_match('~\Apackages/([^/]+)/~', $relPath, $package) === 1 ? "packages/{$package[1]}/tests" : 'tests';
    }

    /**
     * @return array{0: string, 1: string}|null the full name and the short name of the class, interface, trait or enum the file declares
     */
    private function declared(string $file): ?array
    {
        if (!is_file($file)) {
            return null; // a file that is gone has no class to look for
        }
        $source = $this->contents($file);
        if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $source, $class) !== 1) {
            return null;
        }
        $namespace = preg_match('/^namespace\s+([^;{\s]+)\s*[;{]/m', $source, $found) === 1 ? $found[1] . '\\' : '';

        return [$namespace . $class[1], $class[1]];
    }

    /** @return array<string, string> */
    private function sourcesIn(string $testRoot, string $files = self::TESTS): array
    {
        $key = $testRoot . ' ' . $files;
        if (isset($this->sources[$key])) {
            return $this->sources[$key];
        }
        $dir = $this->projectRoot . '/' . $testRoot;
        $sources = [];
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isFile() && preg_match($files, $entry->getFilename()) === 1) {
                    $sources[ltrim(substr($entry->getPathname(), strlen($this->projectRoot)), '/')] = $this->contents($entry->getPathname());
                }
            }
        }

        return $this->sources[$key] = $sources;
    }

    /** @throws \RuntimeException a file that exists and cannot be read: skipping it would plan fewer tests and pass */
    private function contents(string $file): string
    {
        $source = ($this->read)($file);
        if ($source === false) {
            throw new \RuntimeException("cannot read {$file}: ai:verify cannot tell which tests name the changed class or file");
        }

        return $source;
    }
}
