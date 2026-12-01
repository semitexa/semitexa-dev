<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The tests written for a class that is not named after it.
 *
 * The planner picks a test by file name: `GetThingHandlerTest` for
 * `GetThingHandler`. A test named after what it checks (`UiFlowFindingsOutputTest`
 * for `ReviewGraphFindingsCommand`) was never picked, and verify passed while it
 * failed (project-graph#50: a full package run caught it).
 *
 * So a test counts as the class's when its source names the class by its FULL
 * name, as a `use` import or a leading-backslash reference, and it lives in the
 * same package's tests (the project's `tests/` for a file outside packages/).
 * Left out on purpose, so the plan stays small and the limit is plain: a test
 * in another package, and a test that only mentions the short name.
 */
final class ReferencingTests
{
    /** @var array<string, array<string, string>> test root => project-relative test path => its source */
    private array $sources = [];

    public function __construct(private readonly string $projectRoot) {}

    /**
     * @return array<string, string> test class name => project-relative path
     */
    public function of(string $changedRelPath): array
    {
        $class = self::declared($this->projectRoot . '/' . $changedRelPath);
        if ($class === null) {
            return [];
        }
        [$fullName, $shortName] = $class;
        // An optional leading backslash makes it a fully qualified reference; a match inside a longer namespace or name does not count.
        $pattern = '~(?<![\w\\\\])\\\\?' . preg_quote($fullName, '~') . '(?![\w\\\\])~';
        $found = [];
        foreach ($this->sourcesIn(self::testRootOf($changedRelPath)) as $relPath => $source) {
            if (str_contains($source, $shortName) && preg_match($pattern, $source) === 1) {
                $found[basename($relPath, '.php')] = $relPath;
            }
        }

        return $found;
    }

    /** `packages/<name>/tests` for a file of a package, `tests` for any other. */
    private static function testRootOf(string $relPath): string
    {
        return preg_match('~\Apackages/([^/]+)/~', $relPath, $package) === 1 ? "packages/{$package[1]}/tests" : 'tests';
    }

    /**
     * @return array{0: string, 1: string}|null the full name and the short name of the class, interface, trait or enum the file declares
     */
    private static function declared(string $file): ?array
    {
        $source = is_file($file) ? file_get_contents($file) : false;
        if ($source === false
            || preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $source, $class) !== 1) {
            return null;
        }
        $namespace = preg_match('/^namespace\s+([^;\s]+)\s*;/m', $source, $found) === 1 ? $found[1] . '\\' : '';

        return [$namespace . $class[1], $class[1]];
    }

    /** @return array<string, string> */
    private function sourcesIn(string $testRoot): array
    {
        if (isset($this->sources[$testRoot])) {
            return $this->sources[$testRoot];
        }
        $dir = $this->projectRoot . '/' . $testRoot;
        $sources = [];
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isFile() && str_ends_with($entry->getFilename(), 'Test.php')) {
                    $source = file_get_contents($entry->getPathname());
                    if ($source !== false) {
                        $sources[ltrim(substr($entry->getPathname(), strlen($this->projectRoot)), '/')] = $source;
                    }
                }
            }
        }

        return $this->sources[$testRoot] = $sources;
    }
}
