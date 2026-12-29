<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Dependencies;

/**
 * The rules of lint:dependencies. Two over {@see DependencyScan}'s edges
 * (tk-lint-dependencies-gate):
 * - a file that loads another package's class (a hard edge) is in a package
 *   that requires that package;
 * - semitexa/core loads no other Semitexa package's class: core is the bottom
 *   layer, and requiring an upper package is no answer there.
 * And one that has no baseline: a package that calls a function its extension's
 * polyfill does not have ({@see PolyfillGaps}) requires the extension.
 * Today's breaches of the two are a baseline that only shrinks: a file named in it may
 * keep its edge, a file that is not fails. A baseline entry nothing breaches
 * any more is reported, to be removed with --shrink-baseline.
 */
final class DependencyLint
{
    public const BASELINE = __DIR__ . '/../../../../../../resources/lint/dependencies-baseline.json';

    private const CORE = 'semitexa/core';

    /**
     * @param list<string> $packages only these packages' edges (empty: every package)
     * @return array{problems: list<string>, stale: list<string>, breaches: array<string, list<string>>, scanned: int}
     *   problems: breaches outside the baseline; stale: baseline entries no longer breached;
     *   breaches: every breach now, "a -> b" => files; scanned: packages read
     */
    public static function check(string $root, array $packages, string $baselineFile = self::BASELINE): array
    {
        $workspace = DependencyScan::workspace($root);
        $baseline = self::readBaseline($baselineFile);
        $problems = [];
        $breaches = [];
        $scanned = 0;
        $gaps = PolyfillGaps::known($root);
        foreach ($workspace['packages'] as $name => $dir) {
            if ($packages !== [] && !in_array($name, $packages, true)) {
                continue;
            }
            $scanned++;
            $lacking = array_filter($gaps, static fn (string $extension): bool => !in_array('ext-' . $extension, $workspace['require'][$name] ?? [], true));
            foreach ($lacking === [] ? [] : DependencyScan::filesOf($dir) as $file => $source) {
                foreach (str_ends_with($file, '.php') ? PolyfillGaps::calledIn($source, $lacking) : [] as $call) {
                    $problems[] = sprintf('%s %s:%d calls %s(), which the polyfill of %s does not have: a PHP without that extension dies there. Do without the function, ask function_exists(), or add "ext-%s" to require.', $name, $file, $call['line'], $call['function'], $lacking[$call['function']], $lacking[$call['function']]);
                }
            }
            foreach (DependencyScan::edgesOf($name, $dir, $workspace['namespaces']) as $other => $kinds) {
                $hard = $kinds['hard'] ?? [];
                if ($hard === []) {
                    continue;
                }
                $isCore = $name === self::CORE;
                if (!$isCore && in_array($other, $workspace['require'][$name] ?? [], true)) {
                    continue;
                }
                $edge = $name . ' -> ' . $other;
                $breaches[$edge] = $hard;
                foreach ($hard as $file) {
                    if (in_array($file, $baseline[$edge] ?? [], true)) {
                        continue;
                    }
                    $problems[] = $isCore
                        ? sprintf('%s %s loads a class of %s: core is the bottom layer and loads no other Semitexa package. Put a contract in core that %s implements, or guard the load with class_exists().', $name, $file, $other, $other)
                        : sprintf('%s %s loads a class of %s, which %s does not require. Add "%s" to require, or guard the load with class_exists() and list it under suggest.', $name, $file, $other, $name, $other);
                }
            }
        }
        $stale = [];
        foreach ($baseline as $edge => $files) {
            [$from] = explode(' -> ', $edge, 2) + [1 => ''];
            if ($packages !== [] && !in_array($from, $packages, true)) {
                continue;
            }
            foreach ($files as $file) {
                if (!in_array($file, $breaches[$edge] ?? [], true)) {
                    $stale[] = $edge . ' ' . $file;
                }
            }
        }

        return ['problems' => $problems, 'stale' => $stale, 'breaches' => $breaches, 'scanned' => $scanned];
    }

    /**
     * The baseline less every entry that is no longer breached. Never adds one.
     *
     * @param array<string, list<string>> $breaches every breach now, from check() over all packages
     */
    public static function shrink(array $breaches, string $baselineFile = self::BASELINE): int
    {
        $baseline = self::readBaseline($baselineFile);
        $removed = 0;
        $kept = [];
        foreach ($baseline as $edge => $files) {
            $still = array_values(array_filter($files, static fn (string $f): bool => in_array($f, $breaches[$edge] ?? [], true)));
            $removed += count($files) - count($still);
            if ($still !== []) {
                $kept[$edge] = $still;
            }
        }
        if ($removed > 0) {
            self::writeBaseline($baselineFile, $kept);
        }

        return $removed;
    }

    /** @return array<string, list<string>> */
    public static function readBaseline(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException("{$file} cannot be read: the dependency baseline is needed to tell a known edge from a new one.");
        }
        $data = json_decode($contents, true);
        if (!is_array($data) || !is_array($data['edges'] ?? null)) {
            throw new \RuntimeException("{$file} is not a dependency baseline: it needs an \"edges\" object.");
        }
        $edges = [];
        foreach ($data['edges'] as $edge => $files) {
            if (!is_string($edge) || !is_array($files)) {
                throw new \RuntimeException("{$file}: every edge maps \"a -> b\" to a list of files.");
            }
            $edges[$edge] = array_values(array_filter($files, is_string(...)));
        }

        return $edges;
    }

    /** @param array<string, list<string>> $edges */
    public static function writeBaseline(string $file, array $edges): void
    {
        ksort($edges);
        $data = [
            '_' => 'Files that load another Semitexa package\'s class without requiring it (or, in core, at all), as they stood when lint:dependencies began. Only shrinks: bin/semitexa lint:dependencies --shrink-baseline removes what is fixed; nothing adds to it.',
            'edges' => $edges,
        ];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // Said, not counted as removed: a baseline that was not written still holds the entries (review, dev#355).
        // Written beside it and renamed over it, so a short write never leaves half a baseline.
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("{$file} could not be written: the baseline is as it was.");
        }
    }

    /**
     * The workspace packages the given paths belong to (packages/<dir>/...).
     *
     * @param list<string> $files paths relative to the project root
     * @return list<string> package names
     */
    public static function packagesOf(string $root, array $files): array
    {
        $byDir = [];
        foreach (DependencyScan::workspace($root)['packages'] as $name => $dir) {
            $byDir[basename($dir)] = $name;
        }
        $names = [];
        foreach ($files as $file) {
            if (preg_match('#^packages/([^/]+)/#', ltrim($file, './'), $m) === 1 && isset($byDir[$m[1]])) {
                $names[$byDir[$m[1]]] = true;
            }
        }

        return array_keys($names);
    }

    /** Whether ai:verify should run the lint for a changed path. */
    public static function covers(string $path): bool
    {
        return preg_match('#^packages/[^/]+/(composer\.json$|(' . implode('|', DependencyScan::DIRECTORIES) . ')/.+\.(php|twig)$)#', $path) === 1;
    }
}
