<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Tests\Support\GitCalls;

/**
 * tk-git-guard-test-misses-some-calls: what reads the classes for AHookOfAnotherRepositoryTest. By a pattern of the text it
 * missed a command in double quotes and one of two words, and took a comment for the call that was asked for.
 */
final class EveryCallOfGitIsSeenTest extends TestCase
{
    #[Test]
    #[TestWith(['exec("git -C {$dir} log");'])]
    #[TestWith(['exec("git -C $dir log");'])]
    #[TestWith(["exec('git status');"])]
    #[TestWith(["exec('git show ' . \$ref);"])]
    #[TestWith(["exec('git show HEAD:composer.json');"])]
    #[TestWith(['$out = shell_exec("cd {$dir} && git rev-parse HEAD");'])]
    #[TestWith(["exec('/usr/bin/git status');"])]
    #[TestWith(["proc_open(['git', '-C', \$dir], [], \$pipes);"])]
    #[TestWith(["proc_open(['/usr/bin/git', 'log'], [], \$pipes);"])]
    #[TestWith(["\\proc_open([\n    // which one\n    'git',\n    'log',\n], [], \$pipes);"])]
    #[TestWith(["proc_open(['env', 'LC_ALL=C', 'git', 'log'], [], \$pipes);"])]
    #[TestWith(["exec(<<<SH\ncd \$dir\ngit log -1\nSH);"])]
    #[TestWith(['$out = `git log -1`;'])]
    #[TestWith(['$out = `git -C $dir log`;'])]
    public function a_call_that_forgets_nothing_is_named(string $call): void
    {
        self::assertSame(['ask' => false], GitCalls::in(self::method('ask', $call)));
        self::assertSame(['ask' => true], GitCalls::in(self::method('ask', "InheritedGit::forget();\n" . $call)));
        self::assertSame(['ask' => false], GitCalls::in(self::method('ask', "// InheritedGit::forget();\n" . $call)), 'a comment forgets nothing');
        self::assertSame(['ask' => false], GitCalls::in(self::method('ask', $call . "\nInheritedGit::forget();")), 'too late');
    }

    #[Test]
    public function each_method_answers_for_itself(): void
    {
        $both = self::method('one', "InheritedGit::forget(); exec('git status');", 'public function two(): void { $all = fn () => "{$this->a}"; exec("git status"); }');

        self::assertSame(['one' => true, 'two' => false], GitCalls::in($both));
        // The command is put together in another method than the one that starts it.
        self::assertSame(['two' => false], GitCalls::in(self::method('one', "InheritedGit::forget(); return ['git', 'log'];", 'public function two(): void { exec(implode(" ", $this->one())); }')));
    }

    #[Test]
    #[TestWith(["throw new \\RuntimeException('git status failed in ' . \$dir);"])]
    #[TestWith(['throw new \RuntimeException("git diff against \'{$ref}\' failed");'])]
    #[TestWith(["// exec('git status');"])]
    #[TestWith(["return ['git' => \$git, 'php' => PHP_VERSION];"])]
    #[TestWith(["exec('command -v git 2>/dev/null');"])]
    #[TestWith(["exec('legit status');"])]
    public function what_only_names_git_is_no_call(string $line): void
    {
        self::assertNull(GitCalls::in(self::method('ask', $line)));
    }

    #[Test]
    public function handed_to_a_runner_it_starts_nothing_itself(): void
    {
        self::assertSame([], GitCalls::in(self::method('ask', "\$this->processRunner->run(['git', 'log']);")));
        self::assertSame([], GitCalls::in(self::method('ask', "exec('command -v git'); \$this->shell->exec(['git', 'log']);")));
    }

    private static function method(string $name, string $body, string $more = ''): string
    {
        return "<?php\nfinal class Asks\n{\n    public function {$name}()\n    {\n{$body}\n    }\n    {$more}\n}\n";
    }
}
