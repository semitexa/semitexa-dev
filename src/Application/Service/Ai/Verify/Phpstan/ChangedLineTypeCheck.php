<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Phpstan;

use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\ShellProcessRunner;

/**
 * PHPStan on the changed files with the release gate's own config, reporting
 * what lands on a line the change touched: the type errors this change made.
 *
 * The config is the project's phpstan-strict.neon, which the release gate
 * counts (level max, the project's baseline). This check used to run level 5:
 * `$this->writePolicy->value` on a nullable passed ai:verify and stopped the
 * release preflight (BulkResourceDelete.php:149, 2026-11-16), because a
 * nullable is a level-8 error (tk-verify-phpstan-level-below-release-gate).
 * A project without that file is checked at level 5 with ai:verify's config.
 *
 * phpstan_di runs at level 0, which checks no argument types. A call
 * `StaticLoggerBridge::warning($message, $context)` that left out the channel
 * — a TypeError on the very path that was meant only to warn — passed it and
 * was committed (2026-10-21). Level 5 reports it, and so does it report every
 * older error in the same file; the line filter keeps the gate about this
 * change, so touching a file does not mean owning its history.
 *
 * A changed declaration breaks lines that did not change: its callers. So a
 * diagnostic anywhere in the analysed files is kept too when its message
 * names a method, property or constant declared on a changed line
 * (`::send()`, `::$queue`, `::LIMIT`). Callers in files that are not analysed
 * stay unseen.
 *
 * Changed lines come from `git diff -U0 <base>` in the file's own repository:
 * the ref ai:verify --git-ref measures the change against, or else the last
 * commit the branch shares with its upstream, so a commit that is not pushed
 * yet is still this change. Against HEAD it had no changed line: the run that
 * failed before the commit passed after it, on the same bytes, and the push
 * hook took that pass (2026-12-21). HEAD is the base of a branch with no upstream.
 * With an upstream git cannot find any more, the whole file counts.
 * A file git does not track is new: all of it changed. So is one whose
 * changes git cannot tell (outside any repository, a failed diff), and a
 * renamed one (the diff cannot pair it): a gate that cannot narrow reports
 * too much rather than nothing. Semitexa's own rules, and what level 0
 * already reports, are left to phpstan_di.
 */
final class ChangedLineTypeCheck
{
    /** The level when the project has no release-gate config. */
    public const LEVEL = 5;

    /** The config the release gate counts, at the project root. */
    public const RELEASE_GATE_CONFIG = 'phpstan-strict.neon';

    public function __construct(
        private readonly string $projectRoot,
        private readonly ProcessRunner $processRunner = new ShellProcessRunner(),
        private readonly ?PhpstanRunner $phpstan = null,
        /** What the change is measured against; null: what is not pushed yet. */
        private readonly ?string $baseRef = null,
    ) {}

    /** @param list<string> $relativePaths */
    public function run(array $relativePaths): PhpstanRunResult
    {
        if ($relativePaths === []) {
            return new PhpstanRunResult(PhpstanRunResult::STATUS_PASS, [], 'phpstan_types → no files');
        }

        // Keyed as PHPStan reports a path: `./a`, `a//b` and `a/../b` are
        // `a`, `a/b` and `b` there, and a key that does not match drops every
        // diagnostic of the file — a silent pass.
        $lines = [];
        $names = [];
        foreach ($relativePaths as $path) {
            $key = self::normalise($path);
            $lines[$key] = $this->changedLines($key);
            array_push($names, ...$this->declaredOn($key, $lines[$key]));
        }

        $result = ($this->phpstan ?? $this->runner())->run(array_keys($lines));

        $mine = static function (array $d) use ($lines, $names): bool {
            $path = self::normalise((string) ($d['path'] ?? ''));
            if (str_starts_with((string) ($d['identifier'] ?? ''), 'semitexa.') || !array_key_exists($path, $lines)) {
                return false;
            }
            if ($lines[$path] === null || isset($lines[$path][(int) ($d['line'] ?? 0)])) {
                return true;
            }
            $message = (string) ($d['message'] ?? '');
            foreach ($names as $name) {
                // Whole names: ::$id is in "::$idempotencyKey" too, and an
                // older error on that one is not this change's.
                if (preg_match('/' . preg_quote($name, '/') . '(?!\w)/', $message) === 1) {
                    return true;
                }
            }

            return false;
        };
        $diagnostics = array_values(array_filter($result->diagnostics, $mine));
        $accepted = array_values(array_filter($result->accepted, $mine));

        if ($result->status === PhpstanRunResult::STATUS_ERROR) {
            return new PhpstanRunResult($result->status, $diagnostics, $result->rawSignal, $result->exitCode, $accepted);
        }

        return new PhpstanRunResult(
            status: $diagnostics === [] ? PhpstanRunResult::STATUS_PASS : PhpstanRunResult::STATUS_FAIL,
            diagnostics: $diagnostics,
            rawSignal: $diagnostics === []
                ? 'phpstan_types → 0 errors on changed lines'
                : sprintf(
                    'phpstan_types → %d error(s) on changed lines; first: %s %s:%d %s',
                    count($diagnostics),
                    $diagnostics[0]['identifier'] ?? 'phpstan.error',
                    $diagnostics[0]['path'] ?? '?',
                    (int) ($diagnostics[0]['line'] ?? 0),
                    $diagnostics[0]['message'] ?? '',
                ),
            exitCode: $diagnostics === [] ? 0 : 1,
            accepted: $accepted,
        );
    }

    /** The release gate's config when the project has one; else level 5 on ai:verify's. */
    private function runner(): PhpstanRunner
    {
        $gate = rtrim($this->projectRoot, '/') . '/' . self::RELEASE_GATE_CONFIG;
        if (is_file($gate)) {
            return new PhpstanRunner($this->projectRoot, $this->processRunner, configPath: $gate, check: 'phpstan_types');
        }

        return new PhpstanRunner($this->projectRoot, $this->processRunner, level: self::LEVEL, check: 'phpstan_types');
    }

    /**
     * The DI run and this one as one result: the worse status, both signals,
     * every diagnostic once — what level 0 reports, the type run reports again.
     */
    public static function merge(PhpstanRunResult $di, PhpstanRunResult $types): PhpstanRunResult
    {
        $rank = [PhpstanRunResult::STATUS_PASS => 0, PhpstanRunResult::STATUS_SKIPPED => 0, PhpstanRunResult::STATUS_FAIL => 1, PhpstanRunResult::STATUS_ERROR => 2];

        $seen = [];
        foreach ($di->diagnostics as $d) {
            $seen[self::site($d)] = true;
        }
        $extra = array_values(array_filter($types->diagnostics, static fn (array $d): bool => !isset($seen[self::site($d)])));
        $typesStatus = $types->status === PhpstanRunResult::STATUS_FAIL && $extra === [] ? PhpstanRunResult::STATUS_PASS : $types->status;
        $status = ($rank[$typesStatus] ?? 2) > ($rank[$di->status] ?? 2) ? $typesStatus : $di->status;

        return new PhpstanRunResult(
            status: $status,
            diagnostics: [...$di->diagnostics, ...$extra],
            rawSignal: $di->rawSignal . '; ' . $types->rawSignal,
            exitCode: $status === PhpstanRunResult::STATUS_PASS ? 0 : max($di->exitCode, $types->exitCode, 1),
            accepted: [...$di->accepted, ...$types->accepted],
        );
    }

    /** @param array<string, mixed> $d */
    private static function site(array $d): string
    {
        return self::normalise((string) ($d['path'] ?? '')) . ':' . (int) ($d['line'] ?? 0) . ':' . ($d['identifier'] ?? '') . ':' . ($d['message'] ?? '');
    }

    private static function normalise(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * How PHPStan names what a changed line declares: `::name()`, `::$name`,
     * `::NAME`. A whole new file declares nothing anyone else's line is
     * reported against yet.
     *
     * @param array<int, true>|null $changed
     * @return list<string>
     */
    private function declaredOn(string $relativePath, ?array $changed): array
    {
        if ($changed === null || $changed === []) {
            return [];
        }
        $source = @file($this->projectRoot . '/' . $relativePath, FILE_IGNORE_NEW_LINES);
        if ($source === false) {
            return [];
        }
        $names = [];
        foreach (array_keys($changed) as $line) {
            $text = $source[$line - 1] ?? '';
            if (preg_match('/\bfunction\s+&?\s*(\w+)\s*\(/', $text, $m) === 1 && !str_starts_with($m[1], '__')) {
                $names[] = '::' . $m[1] . '()';
            } elseif (preg_match('/^\s*(?:(?:public|protected|private|readonly|static|var)\s+)+[^;=(]*?\$(\w+)/', $text, $m) === 1) {
                $names[] = '::$' . $m[1];
            } elseif (preg_match('/\bconst\s+(?:\w+\s+)?(\w+)\s*=/', $text, $m) === 1) {
                $names[] = '::' . $m[1];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<int, true>|null the changed line numbers; null = the whole file, a new one
     */
    private function changedLines(string $relativePath): ?array
    {
        $abs = $this->projectRoot . '/' . $relativePath;
        $dir = dirname($abs);
        // safe.directory: ai:verify runs as whichever user the container
        // gives it, and a repository owned by another one made every git call
        // fail — the file then counted whole, every old error with it.
        $git = ['git', '-c', 'safe.directory=*', '--literal-pathspecs', '-C', $dir];

        // Not a repository, or a file git does not track: every line is new.
        // A ref that reads as an option is no base either (GitRefChanges refuses it too).
        if (str_starts_with((string) $this->baseRef, '-') || $this->processRunner->run([...$git, 'ls-files', '--error-unmatch', '--', basename($abs)], $dir)['exit'] !== 0) {
            return null;
        }
        $base = $this->baseRef ?? $this->pushedBase($git, $dir);
        if ($base === null) {
            // Every line, not null: this file is not new, so its callers are held to what it declares.
            // Line 0 is what PHPStan says of the file as a whole.
            $source = @file($abs, FILE_IGNORE_NEW_LINES);

            return $source === false ? null : array_fill(0, count($source) + 1, true);
        }
        $lines = [];
        // HEAD too: an edit that brings back what upstream still has, after a commit fixed it, is an edit.
        foreach ($this->baseRef === null ? array_unique([$base, 'HEAD']) : [$base] as $from) {
            $diff = $this->processRunner->run([...$git, 'diff', '-U0', '--no-color', '--no-ext-diff', '--text', $from, '--', basename($abs)], $dir);
            if ($diff['exit'] !== 0) {
                return null;
            }
            preg_match_all('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/m', $diff['output'], $hunks, PREG_SET_ORDER);
            foreach ($hunks as $hunk) {
                $start = (int) $hunk[1];
                // No count is one line; +N,0 is a deletion, no line of this file.
                $count = isset($hunk[2]) ? (int) $hunk[2] : 1;
                for ($line = $start; $line < $start + $count; $line++) {
                    $lines[$line] = true;
                }
            }
        }

        return $lines;
    }

    /**
     * The last commit this branch shares with its upstream: everything after it is not pushed yet.
     * HEAD for a branch that has no upstream. Null when it has one git cannot compare with (its
     * remote branch was deleted and pruned): what is not pushed is unknown then, not nothing.
     *
     * @param list<string> $git
     */
    private function pushedBase(array $git, string $dir): ?string
    {
        $base = $this->processRunner->run([...$git, 'merge-base', 'HEAD', '@{upstream}'], $dir);
        if ($base['exit'] === 0 && preg_match('/^[0-9a-f]{40,64}$/', trim($base['output'])) === 1) {
            return trim($base['output']);
        }
        $branch = $this->processRunner->run([...$git, 'symbolic-ref', '-q', 'HEAD'], $dir);
        if ($branch['exit'] !== 0) {
            return 'HEAD';
        }

        // Not --short: with a tag of the same name it says heads/<branch>.
        $name = preg_replace('~^refs/heads/~', '', trim($branch['output']));

        return $this->processRunner->run([...$git, 'config', '--get', "branch.{$name}.merge"], $dir)['exit'] === 0 ? null : 'HEAD';
    }
}
