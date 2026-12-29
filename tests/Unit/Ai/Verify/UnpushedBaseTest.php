<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\UnpushedBase;

/**
 * What git prints and how it ends. The states of a checkout are asked of real repositories in
 * LintTestIntegrityCommandTest and ChangedLineTypeCheckTest.
 */
final class UnpushedBaseTest extends TestCase
{
    private const HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const BASE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const WARNING = "warning: unable to access '/root/.config/git/config': Permission denied\n";

    private string $root;

    /** @var list<list<string>> what git was asked, from its subcommand on */
    private array $asked = [];

    /** @var list<string> */
    private array $in = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/unpushed-base-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/Deep', 0777, true);
        mkdir($this->root . '/.git');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_warning_of_gits_is_not_taken_for_a_branch_or_for_no_answer(): void
    {
        $git = $this->git([
            'rev-parse' => [0, self::WARNING . self::HEAD],
            'for-each-ref' => [0, self::WARNING . "warning: ignoring dangling symref refs/remotes/origin/HEAD\nrefs/remotes/origin/main\nrefs/remotes/origin/topic"],
            'merge-base' => [0, self::WARNING . self::BASE],
        ]);

        self::assertSame(self::BASE, (new UnpushedBase($git))->of($this->root));
        self::assertSame(['merge-base', '--all', 'HEAD', 'refs/remotes/origin/main', 'refs/remotes/origin/topic'], $this->asked[2]);
    }

    #[Test]
    public function nothing_in_common_with_a_remote_is_an_answer_and_a_failure_of_git_is_none(): void
    {
        $remote = ['rev-parse' => [0, self::HEAD], 'for-each-ref' => [0, 'refs/remotes/origin/main']];
        self::assertNull((new UnpushedBase($this->git($remote + ['merge-base' => [1, 'subprocess exited with status 1']])))->of($this->root));

        $this->expectExceptionObject(new \RuntimeException("cannot tell which commits of {$this->root} wait for a push: fatal: bad object refs/remotes/origin/main"));
        (new UnpushedBase($this->git($remote + ['merge-base' => [128, "fatal: bad object refs/remotes/origin/main\n"]])))->of($this->root);
    }

    #[Test]
    public function a_branch_with_no_commit_yet_has_none_that_waits(): void
    {
        $git = $this->git([
            'rev-parse' => [1, 'subprocess exited with status 1'],
            'for-each-ref' => [0, 'refs/remotes/origin/main'],
            'merge-base' => [128, 'fatal: Not a valid object name HEAD'],
        ]);

        self::assertSame('HEAD', (new UnpushedBase($git))->of($this->root));
    }

    /** Taken for "there is none", a lost answer says that nothing waits, and the commits go unchecked. */
    #[Test]
    public function an_answer_git_did_not_give_is_an_error_whichever_it_is(): void
    {
        $answers = ['rev-parse' => [0, self::HEAD], 'for-each-ref' => [0, ''], 'symbolic-ref' => [0, 'refs/heads/topic'], 'config' => [0, 'refs/heads/topic'], 'merge-base' => [0, self::BASE]];
        self::assertNull((new UnpushedBase($this->git($answers)))->of($this->root), 'a clone of an empty repository: every command is asked but the last');
        $said = [];
        foreach (array_keys($answers) as $command) {
            // The remote branch is there for the one command that is given its name.
            $before = $command === 'merge-base' ? ['for-each-ref' => [0, 'refs/remotes/origin/main']] : [];
            foreach (['timeout' => [1, 'subprocess stopped: timeout', 'timeout'], 'refused' => [128, 'fatal: no']] as $how => $lost) {
                try {
                    $said["{$command}, {$how}"] = (new UnpushedBase($this->git([$command => $lost] + $before + $answers)))->of($this->root);
                } catch (\RuntimeException $e) {
                    $said["{$command}, {$how}"] = str_replace($this->root, '…', $e->getMessage());
                }
            }
        }

        $cannot = 'cannot tell which commits of … wait for a push: ';
        $expected = [];
        foreach (array_keys($answers) as $command) {
            $expected += ["{$command}, timeout" => $cannot . 'subprocess stopped: timeout', "{$command}, refused" => $cannot . 'fatal: no'];
        }
        self::assertSame($expected, $said);
    }

    /** Git ends well and lists nothing where it may not read a branch, and says no word of a closed directory. */
    #[Test]
    public function no_branch_listed_is_none_only_where_none_is_there(): void
    {
        $git = $this->git(['rev-parse' => [0, self::HEAD], 'rev-parse --git-common-dir' => [0, self::WARNING . '.git'], 'for-each-ref' => [0, ''], 'symbolic-ref' => [1, '']]);
        mkdir($this->root . '/.git/refs/remotes/origin/feature', 0777, true);
        self::assertSame('HEAD', (new UnpushedBase($git))->of($this->root), 'the directories a removed branch leaves');
        file_put_contents($this->root . '/.git/refs/remotes/origin/HEAD', "ref: refs/remotes/origin/gone\n");
        self::assertSame('HEAD', (new UnpushedBase($git))->of($this->root), 'a symbolic one points at nothing');

        $branch = $this->root . '/.git/refs/remotes/origin/feature/x';
        file_put_contents($branch, "garbage\n");
        $worktree = $this->git(['rev-parse' => [0, self::HEAD], 'rev-parse --git-common-dir' => [0, $this->root . '/.git'], 'for-each-ref' => [0, ''], 'symbolic-ref' => [1, '']]);
        foreach ([$git, $worktree] as $asked) {
            try {
                $said = (new UnpushedBase($asked))->of($this->root);
            } catch (\RuntimeException $e) {
                $said = $e->getMessage();
            }
            self::assertSame("cannot tell which commits of {$this->root} wait for a push: git does not read {$branch}", $said);
        }

        unlink($branch);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return; // Root reads any directory.
        }
        chmod(dirname($branch), 0);
        try {
            $said = (new UnpushedBase($git))->of($this->root);
        } catch (\RuntimeException $e) {
            $said = $e->getMessage();
        } finally {
            chmod(dirname($branch), 0755);
        }
        self::assertStringStartsWith("cannot tell which commits of {$this->root} wait for a push: ", (string) $said);
        self::assertStringContainsString('Permission denied', (string) $said);
    }

    #[Test]
    public function a_repository_is_asked_once_whichever_of_its_directories_asks(): void
    {
        $git = $this->git(['rev-parse' => [0, self::HEAD], 'for-each-ref' => [0, 'refs/remotes/origin/main'], 'merge-base' => [0, self::HEAD]]);
        $base = new UnpushedBase($git);

        self::assertSame(['HEAD', 'HEAD', 'HEAD'], [$base->of($this->root . '/src/Deep'), $base->of($this->root . '/src'), $base->of($this->root)]);
        self::assertCount(3, $this->asked);
        self::assertSame([$this->root], array_values(array_unique($this->in)));
    }

    /** @param array<string, array{0: int, 1: string, 2?: string}> $answers exit, output and failure by git subcommand, or by it and its first argument */
    private function git(array $answers): ProcessRunner
    {
        $answer = function (array $command, string $cwd) use ($answers): array {
            /** @var list<string> $arguments */
            $arguments = array_slice($command, 5); // git -c safe.directory=* -C <repository>
            $this->asked[] = $arguments;
            $this->in[] = $cwd;
            $answer = $answers[implode(' ', array_slice($arguments, 0, 2))] ?? $answers[$arguments[0]];

            return ['exit' => $answer[0], 'output' => $answer[1]] + (isset($answer[2]) ? ['failure' => $answer[2]] : []);
        };

        return new class ($answer) implements ProcessRunner {
            /** @param \Closure(list<string>, string): array{exit: int, output: string, failure?: string} $answer */
            public function __construct(private readonly \Closure $answer) {}

            public function run(array $command, string $cwd): array
            {
                return ($this->answer)($command, $cwd);
            }
        };
    }
}
