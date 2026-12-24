<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Phpstan;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\ChangedLineTypeCheck;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunResult;
use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;

/**
 * phpstan_di ran at level 0 and passed a call that left out an argument — a
 * TypeError on the path meant only to warn (2026-10-21). The level-5 pass
 * reports what lands on a changed line, and only that: the older errors of a
 * touched file are not this change's.
 */
final class ChangedLineTypeCheckTest extends TestCase
{
    private const EDITED = 'packages/semitexa-x/src/Edited.php';
    private const NEW = 'packages/semitexa-x/src/Added.php';

    #[Test]
    public function an_error_on_a_changed_line_fails_and_an_older_one_does_not(): void
    {
        $result = $this->check([
            [self::EDITED, 12, 'argument.type'],
            [self::EDITED, 40, 'booleanAnd.rightAlwaysTrue'],
        ])->run([self::EDITED]);

        self::assertSame(PhpstanRunResult::STATUS_FAIL, $result->status);
        self::assertSame([12], array_column($result->diagnostics, 'line'), 'line 40 is older than this change');
        self::assertSame('phpstan_types', $result->diagnostics[0]['check']);
        self::assertStringContainsString('Edited.php:12', $result->rawSignal);
    }

    #[Test]
    public function only_older_errors_pass(): void
    {
        $result = $this->check([[self::EDITED, 40, 'argument.type'], [self::EDITED, 9, 'argument.type']])->run([self::EDITED]);

        self::assertSame(PhpstanRunResult::STATUS_PASS, $result->status, 'hunk +10,3 is lines 10-12');
        self::assertSame([], $result->diagnostics);
    }

    #[Test]
    public function a_file_git_does_not_track_is_changed_on_every_line(): void
    {
        $result = $this->check([[self::NEW, 300, 'return.type']])->run([self::NEW]);

        self::assertSame(PhpstanRunResult::STATUS_FAIL, $result->status);
    }

    #[Test]
    public function semitexa_rules_are_left_to_phpstan_di(): void
    {
        $result = $this->check([[self::EDITED, 11, 'semitexa.injectionViaConstructor']])->run([self::EDITED]);

        self::assertSame(PhpstanRunResult::STATUS_PASS, $result->status);
    }

    /** `./a` is `a` to PHPStan: a key spelled otherwise dropped every diagnostic, a silent pass. */
    #[Test]
    public function a_path_spelled_with_dot_segments_is_still_checked(): void
    {
        $result = $this->check([[self::EDITED, 12, 'argument.type']])->run(['./packages/semitexa-x//src/../src/Edited.php']);

        self::assertSame(PhpstanRunResult::STATUS_FAIL, $result->status);
    }

    /** Line 11 changed the signature of send(); its caller on line 40 did not change, and broke. */
    #[Test]
    public function a_caller_of_a_changed_declaration_is_reported_on_its_unchanged_line(): void
    {
        $result = $this->check([
            [self::EDITED, 40, 'argument.type', 'Parameter #1 $x of method App\\Edited::send() expects int, string given.'],
            [self::EDITED, 41, 'argument.type', 'Parameter #1 $x of method App\\Other::sendAll() expects int, string given.'],
        ])->run([self::EDITED]);

        self::assertSame([40], array_column($result->diagnostics, 'line'), 'sendAll() was not declared on a changed line');
    }

    /** Line 12 declares $id: an older error on $idempotencyKey is not this change's (review). */
    #[Test]
    public function a_declared_name_matches_only_as_a_whole_name(): void
    {
        $result = $this->check([
            [self::EDITED, 40, 'property.notFound', 'Access to an undefined property App\\Edited::$idempotencyKey.'],
            [self::EDITED, 41, 'property.notFound', 'Access to an undefined property App\\Edited::$id.'],
        ])->run([self::EDITED]);

        self::assertSame([41], array_column($result->diagnostics, 'line'));
    }

    /**
     * ai:verify --git-ref=<ref> on a clean branch: against HEAD a committed
     * change has no changed line, and its errors were dropped (review).
     */
    #[Test]
    public function the_changed_lines_are_measured_against_the_requested_ref(): void
    {
        $errors = [[self::EDITED, 12, 'argument.type']];

        $againstRef = $this->check($errors, committed: true, baseRef: 'origin/develop')->run([self::EDITED]);
        $againstHead = $this->check($errors, committed: true)->run([self::EDITED]);

        self::assertSame(PhpstanRunResult::STATUS_FAIL, $againstRef->status);
        self::assertSame([12], array_column($againstRef->diagnostics, 'line'));
        self::assertSame(PhpstanRunResult::STATUS_PASS, $againstHead->status, 'the working tree is clean against HEAD');
    }

    /**
     * A real repository: the run that failed before the commit passed after it, on the same bytes,
     * and the push hook took that pass (2026-12-21). Pushed, the lines are no longer this change.
     */
    #[Test]
    public function a_commit_that_is_not_pushed_is_still_this_change(): void
    {
        $dir = sys_get_temp_dir() . '/changed-line-pushed-' . bin2hex(random_bytes(5));
        $git = static function (string $arguments) use ($dir): void {
            exec('git -c user.name=t -c user.email=t@example.test -c init.defaultBranch=main -C ' . escapeshellarg($dir . '/work') . ' ' . $arguments . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, $arguments . ': ' . implode("\n", $output));
        };
        mkdir($dir . '/work', 0777, true);
        try {
            $git('init');
            $git('init --bare ' . escapeshellarg($dir . '/origin.git'));
            $git('remote add origin ' . escapeshellarg($dir . '/origin.git'));
            file_put_contents($dir . '/work/A.php', "<?php\n\n");
            $git('add A.php');
            $git('commit -m first');
            $nothingPushed = $this->changedIn($dir . '/work');
            $git('push -u origin HEAD');

            file_put_contents($dir . '/work/A.php', "<?php\n\nstrlen(1);\n");
            $edited = $this->changedIn($dir . '/work');
            $git('commit -am second');
            $committed = $this->changedIn($dir . '/work');
            $git('push');
            $pushed = $this->changedIn($dir . '/work');
            // A commit fixes the line, an edit brings the error back: the line reads as upstream has it.
            file_put_contents($dir . '/work/A.php', "<?php\n\nstrlen('a');\n");
            $git('commit -am fixed');
            file_put_contents($dir . '/work/A.php', "<?php\n\nstrlen(1);\n");
            $restored = $this->changedIn($dir . '/work');
            // A branch made here has no upstream until its first push.
            $git('checkout -b topic');
            file_put_contents($dir . '/work/A.php', "<?php\n\nstrlen(2);\n");
            $git('commit -am third');
            $ownBranch = $this->changedIn($dir . '/work');
            file_put_contents($dir . '/work/.git/refs/remotes/origin/broken', str_repeat('a', 40) . "\n");
            $unreadable = $this->changedIn($dir . '/work');
            unlink($dir . '/work/.git/refs/remotes/origin/broken');
            $git('checkout main');
            // No remote branch is known any more, and the branch still names an upstream.
            // A tag named as the branch is must not hide that.
            $git('tag main');
            $git('for-each-ref --format="delete %(refname)" refs/remotes | git -C ' . escapeshellarg($dir . '/work') . ' update-ref --stdin');
            file_put_contents($dir . '/work/A.php', "<?php\nclass A {\n    public function send(): void {}\n}\n");
            $lostCheck = new ChangedLineTypeCheck($dir . '/work');
            $lost = (new \ReflectionMethod($lostCheck, 'changedLines'))->invoke($lostCheck, 'A.php');
            $named = (new \ReflectionMethod($lostCheck, 'declaredOn'))->invoke($lostCheck, 'A.php', $lost);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }

        self::assertSame(
            ['nothing pushed' => [], 'edited' => [3], 'committed' => [3], 'pushed' => [], 'restored' => [3], 'a branch of its own' => [3], 'git cannot say' => [0, 1, 2, 3]],
            ['nothing pushed' => $nothingPushed, 'edited' => $edited, 'committed' => $committed, 'pushed' => $pushed, 'restored' => $restored, 'a branch of its own' => $ownBranch, 'git cannot say' => $unreadable],
        );
        self::assertSame(array_fill(0, 5, true), $lost, 'what is not pushed is unknown, so the whole file counts');
        self::assertSame(['::send()'], $named, 'and a caller in another repository is held to what it declares');
    }

    /** @return list<int> the lines of A.php that count as changed */
    private function changedIn(string $root): array
    {
        $lines = (new \ReflectionMethod(ChangedLineTypeCheck::class, 'changedLines'))->invoke(new ChangedLineTypeCheck($root), 'A.php');
        self::assertIsArray($lines, 'null: the whole file');

        return array_map('intval', array_keys($lines));
    }

    #[Test]
    public function what_level_0_already_reported_is_not_reported_twice(): void
    {
        $same = ['path' => self::EDITED, 'line' => 12, 'identifier' => 'method.notFound', 'message' => 'Call to an undefined method.'];
        $di = new PhpstanRunResult(PhpstanRunResult::STATUS_FAIL, [$same + ['check' => 'phpstan_di']], 'phpstan_di → 1', 1);
        $types = new PhpstanRunResult(PhpstanRunResult::STATUS_FAIL, [$same + ['check' => 'phpstan_types']], 'phpstan_types → 1', 1);

        $merged = ChangedLineTypeCheck::merge($di, $types);
        self::assertCount(1, $merged->diagnostics);
        self::assertSame('phpstan_di', $merged->diagnostics[0]['check']);

        $alone = ChangedLineTypeCheck::merge(new PhpstanRunResult(PhpstanRunResult::STATUS_PASS, [], 'phpstan_di → 0'), $types);
        self::assertSame(PhpstanRunResult::STATUS_FAIL, $alone->status, 'not a duplicate when phpstan_di did not report it');
        self::assertCount(1, $alone->diagnostics);
    }

    #[Test]
    public function the_merged_result_is_the_worse_of_the_two(): void
    {
        $pass = new PhpstanRunResult(PhpstanRunResult::STATUS_PASS, [], 'phpstan_di → 0 violations');
        $fail = new PhpstanRunResult(PhpstanRunResult::STATUS_FAIL, [['line' => 1]], 'phpstan_types → 1', 1);
        $error = new PhpstanRunResult(PhpstanRunResult::STATUS_ERROR, [], 'phpstan crashed', 255);

        self::assertSame(PhpstanRunResult::STATUS_FAIL, ChangedLineTypeCheck::merge($pass, $fail)->status);
        self::assertSame(PhpstanRunResult::STATUS_FAIL, ChangedLineTypeCheck::merge($fail, $pass)->status);
        self::assertSame(PhpstanRunResult::STATUS_ERROR, ChangedLineTypeCheck::merge($fail, $error)->status, 'a check that could not run is not a pass');
        self::assertSame('phpstan_di → 0 violations; phpstan_types → 1', ChangedLineTypeCheck::merge($pass, $fail)->rawSignal);
    }

    #[Test]
    public function it_runs_with_the_release_gate_config_when_the_project_has_one(): void
    {
        // tk-verify-phpstan-level-below-release-gate: level 5 passed
        // `$this->writePolicy->value` on a nullable, and the release preflight,
        // which counts phpstan-strict.neon at level max, stopped on it.
        [$command, $root] = $this->phpstanCommand(true);

        self::assertContains($root . '/' . ChangedLineTypeCheck::RELEASE_GATE_CONFIG, $command);
        self::assertSame([], array_values(array_filter($command, static fn (string $a): bool => str_starts_with($a, '--level'))), 'the gate config sets its own level');
    }

    #[Test]
    public function a_project_without_the_release_gate_config_is_checked_at_level_5(): void
    {
        [$command, $root] = $this->phpstanCommand(false);

        self::assertNotContains($root . '/' . ChangedLineTypeCheck::RELEASE_GATE_CONFIG, $command);
        self::assertContains('--level=' . ChangedLineTypeCheck::LEVEL, $command);
    }

    /** @return array{list<string>, string} the phpstan command the check ran, and the project root */
    private function phpstanCommand(bool $withGateConfig): array
    {
        $root = sys_get_temp_dir() . '/changed-line-gate-config-' . bin2hex(random_bytes(4));
        @mkdir($root . '/vendor/bin', 0777, true);
        @mkdir($root . '/packages/semitexa-x/src', 0777, true);
        file_put_contents($root . '/vendor/bin/phpstan', "#!/bin/sh\n");
        chmod($root . '/vendor/bin/phpstan', 0755);
        file_put_contents($root . '/' . self::EDITED, "<?php\n");
        if ($withGateConfig) {
            file_put_contents($root . '/' . ChangedLineTypeCheck::RELEASE_GATE_CONFIG, "parameters:\n    level: max\n");
        }

        $process = new class () implements ProcessRunner {
            /** @var list<string> */
            public array $phpstan = [];

            public function run(array $command, string $cwd): array
            {
                if ($command[0] === 'git') {
                    return ['exit' => 0, 'output' => ''];
                }
                $this->phpstan = array_values(array_map('strval', $command));

                return ['exit' => 0, 'output' => (string) json_encode(['totals' => ['errors' => 0, 'file_errors' => 0], 'files' => [], 'errors' => []])];
            }
        };
        try {
            (new ChangedLineTypeCheck($root, $process))->run([self::EDITED]);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
        self::assertNotSame([], $process->phpstan, 'phpstan was not run');

        return [$process->phpstan, $root];
    }

    /**
     * Edited.php is tracked, its change one hunk at lines 10-12 against HEAD
     * or, $committed, against origin/develop only; Added.php is not tracked.
     * PHPStan reports $errors.
     *
     * @param list<array{0: string, 1: int, 2: string, 3?: string}> $errors
     */
    private function check(array $errors, bool $committed = false, string $baseRef = 'HEAD'): ChangedLineTypeCheck
    {
        $root = sys_get_temp_dir() . '/changed-line-type-check';
        @mkdir($root . '/packages/semitexa-x/src', 0777, true);
        // Lines 11 and 12 declare send() and $id: changed lines.
        file_put_contents($root . '/' . self::EDITED, str_repeat("\n", 10) . "    public function send(int \$x): void {}\n    private int \$id;\n" . str_repeat("\n", 40));
        $files = [];
        foreach ($errors as $error) {
            [$path, $line, $identifier] = $error;
            $files[$root . '/' . $path]['messages'][] = ['message' => $error[3] ?? 'x', 'line' => $line, 'identifier' => $identifier];
            $files[$root . '/' . $path]['errors'] = count($files[$root . '/' . $path]['messages']);
        }
        $phpstanOutput = (string) json_encode(['totals' => ['errors' => 0, 'file_errors' => count($errors)], 'files' => $files, 'errors' => []]);

        $process = new class ($phpstanOutput, $errors === [] ? 0 : 1, $committed) implements ProcessRunner {
            public function __construct(private readonly string $phpstanOutput, private readonly int $phpstanExit, private readonly bool $committed) {}

            public function run(array $command, string $cwd): array
            {
                if ($command[0] !== 'git') {
                    return ['exit' => $this->phpstanExit, 'output' => $this->phpstanOutput];
                }
                $file = end($command);
                if (in_array('ls-files', $command, true)) {
                    return ['exit' => $file === 'Edited.php' ? 0 : 1, 'output' => ''];
                }

                // Committed: nothing differs from HEAD, the hunk is against origin/develop.
                if ($this->committed && !in_array('origin/develop', $command, true)) {
                    return ['exit' => 0, 'output' => ''];
                }

                return ['exit' => 0, 'output' => "diff --git a/src/Edited.php b/src/Edited.php\n@@ -10,1 +10,3 @@ class Edited\n-old\n+a\n+b\n+c\n"];
            }
        };

        return new ChangedLineTypeCheck($root, $process, new PhpstanRunner(
            projectRoot: $root,
            processRunner: $process,
            phpstanBinary: __FILE__,
            configPath: __FILE__,
            level: ChangedLineTypeCheck::LEVEL,
            check: 'phpstan_types',
        ), $baseRef);
    }
}
