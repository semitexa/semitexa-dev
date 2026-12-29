<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity;

use Semitexa\Dev\Application\Service\Ai\Verify\MarkerReason;

/**
 * Compares each changed test file with its committed version and reports the
 * changes that make a suite greener without making the code more correct:
 * a test file or test removed, assertions removed, a value check weakened to
 * a shape check, a skip added, and an added assertion that an empty value
 * passes ({@see VacuousAssertions}).
 *
 * Every one of those is sometimes right — a test for deleted code goes with
 * it. So a finding is not a verdict on the change, it is a demand that the
 * change say so: an added line carrying `verify:accept-test-change <reason>`
 * in the same file (for a deleted file: in any file of the same change, and
 * ai:verify:covers asks the push for it) turns the findings into accepted
 * ones. The reason then sits in the diff, where a reviewer reads it, instead
 * of in an agent's summary that nobody can check.
 */
final class TestChangeScan
{
    public const MARKER = 'verify:accept-test-change';

    private const MIN_REASON = 20;

    /**
     * @param \Closure(string $path): ?string $committed the committed content of a workspace path, null when it is new
     * @param \Closure(string $path): ?string $current   the working-tree content, null when it is deleted
     */
    public function __construct(
        private readonly \Closure $committed,
        private readonly \Closure $current,
    ) {}

    /**
     * @param list<string>          $paths       workspace-relative paths of the change (tests and production alike)
     * @param array<string, string> $renamedFrom new path => the path it had at HEAD: a renamed test is
     *                                           compared with its own old content, not read as new
     * @return array{findings: list<TestChangeFinding>, accepted: list<TestChangeFinding>}
     *
     * @throws \RuntimeException when the committed version of a changed test cannot be read: a gate
     *                           that could not compare must not pass the change
     */
    public function scan(array $paths, array $renamedFrom = []): array
    {
        $findings = [];
        $accepted = [];
        // Lazily: the lines a path gained are needed for the test files with
        // findings, and for every path only when a deleted test file looks for
        // its reason. Reading all of them up front is a `git show` per
        // production file on every run.
        $added = [];
        /** @var \Closure(string): list<string> $addedTo */
        $addedTo = function (string $path) use (&$added, $renamedFrom): array {
            return $added[$path] ??= self::addedLines(($this->committed)($renamedFrom[$path] ?? $path), ($this->current)($path));
        };
        // Searching every file of the change for a reason must not fail the
        // scan: a file whose history cannot be read simply offers none.
        $reasonAnywhere = function () use ($paths, $addedTo): ?string {
            $lines = [];
            foreach ($paths as $other) {
                try {
                    array_push($lines, ...$addedTo($other));
                } catch (\RuntimeException) {
                }
            }

            return self::reasonIn($lines);
        };

        foreach ($paths as $path) {
            $old = $renamedFrom[$path] ?? $path;
            // FooTest.php renamed to FooCheck.php takes FooTest's checks with it.
            if (!str_ends_with($path, 'Test.php') && !str_ends_with($old, 'Test.php')) {
                continue;
            }
            $before = ($this->committed)($old);
            // Under a name that does not end in Test.php PHPUnit runs none of it: to the suite it is gone.
            $after = str_ends_with($path, 'Test.php') ? ($this->current)($path) : null;
            // A new test file weakens nothing, but its assertions can still pass on nothing.
            $found = $before === null ? [] : self::compare($after === null ? $old : $path, AssertionInventory::of($before), $after === null ? null : AssertionInventory::of($after));
            if ($after !== null) {
                array_push($found, ...VacuousAssertions::in($path, $after, $before === null ? null : self::addedLineNumbers($before, $after)));
            }
            if ($found === []) {
                continue;
            }
            // A deleted file cannot carry its own reason: any file of the change may.
            $reason = $after === null ? $reasonAnywhere() : self::reasonIn($addedTo($path));
            foreach ($found as $finding) {
                if ($reason === null) {
                    $findings[] = $finding;
                } else {
                    $accepted[] = $finding->acceptedBecause($reason);
                }
            }
        }

        return ['findings' => $findings, 'accepted' => $accepted];
    }

    /**
     * @param array<string, array{strong: int, total: int, skips: int}>      $before
     * @param array<string, array{strong: int, total: int, skips: int}>|null $after  null: the file is gone
     * @return list<TestChangeFinding>
     */
    public static function compare(string $path, array $before, ?array $after): array
    {
        if ($after === null) {
            $total = array_sum(array_column($before, 'total'));

            return $total === 0 ? [] : [new TestChangeFinding(
                TestChangeFinding::FILE_REMOVED,
                $path,
                null,
                sprintf('test file removed with %d assertion(s) in %d method(s)', $total, count(array_filter($before, static fn (array $c): bool => $c['total'] > 0))),
            )];
        }

        // The file is the unit of loss. Checks moved between methods, three
        // loose ones folded into one exact assertSame, a test renamed: none of
        // those lowers what the file checks. MEASURED 2026-10-03 over two
        // months of this workspace (955 modified test files): judged per method
        // this fired on 55, nearly all such reshuffles from review rounds;
        // judged per file, on 23 — every one a real net loss.
        $sum = static fn (array $inventory, string $key): int => array_sum(array_column($inventory, $key));
        // A skip counts where it takes something away: an existing test that now
        // skips, or a new test that skips and checks nothing. A new test guarded
        // by "the Swoole extension is required" and full of assertions adds
        // checks (found on a branch review of platform-settings, 2026-10-04).
        $skipAdded = false;
        foreach ($after as $method => $now) {
            $was = $before[$method] ?? null;
            if ($was !== null ? $now['skips'] > $was['skips'] : ($now['skips'] > 0 && $now['total'] === 0)) {
                $skipAdded = true;
            }
        }
        // A new method that can skip may never run its assertions (no Swoole on
        // this worker): it adds no checks that could cover one removed elsewhere
        // (review of dev#130).
        $counted = array_filter($after, static fn (array $now, string $method): bool => isset($before[$method]) || $now['skips'] === 0, ARRAY_FILTER_USE_BOTH);
        $lessChecked = $sum($counted, 'total') < $sum($before, 'total') || $sum($counted, 'strong') < $sum($before, 'strong');
        if (!$lessChecked && !$skipAdded) {
            return [];
        }

        $findings = [];
        // A method that vanished while a new one with exactly its checks
        // appeared was renamed, not removed.
        $newcomers = array_diff_key($after, $before);
        foreach ($before as $method => $was) {
            if (!array_key_exists($method, $after)) {
                if ($was['total'] === 0) {
                    continue;
                }
                $twin = array_search($was, $newcomers, true);
                if ($twin !== false) {
                    unset($newcomers[$twin]);
                    continue;
                }
                $findings[] = new TestChangeFinding(TestChangeFinding::TEST_REMOVED, $path, $method, sprintf('%s() removed with %d assertion(s)', $method, $was['total']));
                continue;
            }
            $now = $after[$method];
            if ($now['total'] < $was['total']) {
                $findings[] = new TestChangeFinding(TestChangeFinding::ASSERTIONS_REMOVED, $path, $method, sprintf('%s(): %d of %d assertion(s) removed', $method, $was['total'] - $now['total'], $was['total']));
            } elseif ($now['strong'] < $was['strong']) {
                $findings[] = new TestChangeFinding(TestChangeFinding::ASSERTION_WEAKENED, $path, $method, sprintf('%s(): %d value check(s) replaced by weaker ones (value checks %d → %d, assertions still %d)', $method, $was['strong'] - $now['strong'], $was['strong'], $now['strong'], $now['total']));
            }
            if ($now['skips'] > $was['skips']) {
                $findings[] = new TestChangeFinding(TestChangeFinding::SKIP_ADDED, $path, $method, sprintf('%s(): now skips (markTestSkipped/markTestIncomplete added)', $method));
            }
        }
        foreach ($newcomers as $method => $now) {
            if ($now['skips'] > 0 && $now['total'] === 0) {
                $findings[] = new TestChangeFinding(TestChangeFinding::SKIP_ADDED, $path, (string) $method, sprintf('%s(): added already skipped, checking nothing', $method));
            }
        }
        // The file lost checks no single method accounts for: say so at file level.
        if ($findings === [] && $lessChecked) {
            $findings[] = new TestChangeFinding(TestChangeFinding::ASSERTIONS_REMOVED, $path, null, sprintf(
                'the file checks less: assertions %d → %d, value checks %d → %d',
                $sum($before, 'total'),
                $sum($after, 'total'),
                $sum($before, 'strong'),
                $sum($after, 'strong'),
            ));
        }

        return $findings;
    }

    /**
     * Lines of $after that $before does not have, as a multiset: cheap, and
     * exactly the question "did this change write the marker".
     *
     * @return list<string>
     */
    public static function addedLines(?string $before, ?string $after): array
    {
        $lines = preg_split('/\r\n|\n|\r/', (string) $after) ?: [];

        return array_map(static fn (int $n): string => $lines[$n - 1], self::addedLineNumbers($before, $after));
    }

    /**
     * The same lines, by number (1-based) in $after. The lines both versions start and end with
     * are left out first, so a new line identical to a later unchanged one is the new one
     * (review, dev#247); what lies between is matched as a multiset.
     *
     * @return list<int>
     */
    public static function addedLineNumbers(?string $before, ?string $after): array
    {
        if ($after === null) {
            return [];
        }
        $old = $before === null ? [] : (preg_split('/\r\n|\n|\r/', $before) ?: []);
        $new = preg_split('/\r\n|\n|\r/', $after) ?: [];
        $start = 0;
        while ($start < count($old) && $start < count($new) && $old[$start] === $new[$start]) {
            $start++;
        }
        $oldEnd = count($old);
        $newEnd = count($new);
        while ($oldEnd > $start && $newEnd > $start && $old[$oldEnd - 1] === $new[$newEnd - 1]) {
            $oldEnd--;
            $newEnd--;
        }
        $remaining = [];
        foreach (array_slice($old, $start, $oldEnd - $start) as $line) {
            $remaining[$line] = ($remaining[$line] ?? 0) + 1;
        }
        $added = [];
        for ($n = $start; $n < $newEnd; $n++) {
            if (($remaining[$new[$n]] ?? 0) > 0) {
                $remaining[$new[$n]]--;
                continue;
            }
            $added[] = $n + 1;
        }

        return $added;
    }

    /**
     * The first reason written on these lines, the marker and all in a comment.
     *
     * @param list<string> $lines
     */
    public static function reasonIn(array $lines): ?string
    {
        foreach ($lines as $line) {
            // Only in a comment: the marker inside a string literal of the test
            // is data, and must not accept the test's own weakening.
            if (preg_match('~^\s*(?://|#|/\*+|\*)\s*' . preg_quote(self::MARKER, '~') . '(.*)$~u', $line, $match) !== 1) {
                continue;
            }
            $reason = MarkerReason::of(str_replace('*/', '', $match[1]));
            if (mb_strlen($reason) >= self::MIN_REASON) {
                return $reason;
            }
        }

        return null;
    }
}
