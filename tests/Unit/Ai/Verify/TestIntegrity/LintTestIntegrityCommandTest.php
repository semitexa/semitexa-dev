<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\TestIntegrity;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\LintTestIntegrityCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ProjectGuardTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationExecutor;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class LintTestIntegrityCommandTest extends TestCase
{
    private const TEST = <<<'PHP'
        <?php
        final class PriceTest extends TestCase
        {
            public function test_total(): void
            {
                self::assertSame(1999, $cart->total());
            }
        }
        PHP;

    #[Test]
    public function ai_verify_schedules_it_for_a_changed_test_with_every_path_of_the_change(): void
    {
        $guards = new ProjectGuardTargets(sys_get_temp_dir());
        self::assertNotContains('lint:test-integrity', array_column($guards->targets([new ChangedFile('src/Price.php', ChangedFile::KIND_PHP_OTHER)], 'minimal'), 'id'));

        $files = [
            new ChangedFile('packages/semitexa-x/src/Price.php', ChangedFile::KIND_PHP_OTHER),
            new ChangedFile('packages/semitexa-x/tests/PriceTest.php', ChangedFile::KIND_PHP_OTHER, ChangedFile::STATUS_DELETED),
        ];
        $lint = array_values(array_filter($guards->targets($files, 'minimal'), static fn ($t): bool => $t->id === 'lint:test-integrity'))[0] ?? null;
        self::assertNotNull($lint);
        self::assertSame(['packages/semitexa-x/tests/PriceTest.php'], $lint->triggeredBy);
        self::assertSame(['--path' => ['packages/semitexa-x/src/Price.php', 'packages/semitexa-x/tests/PriceTest.php']], $lint->commandInput);

        // A test renamed away from *Test.php is still scheduled, and the pair
        // is passed so the new file is compared with its old self (review of dev#127).
        $renamed = new ChangedFile('packages/semitexa-x/tests/PriceCheck.php', ChangedFile::KIND_PHP_OTHER, ChangedFile::STATUS_RENAMED, 'packages/semitexa-x/tests/PriceTest.php');
        $lint = array_values(array_filter($guards->targets([$renamed], 'minimal'), static fn ($t): bool => $t->id === 'lint:test-integrity'))[0] ?? null;
        self::assertNotNull($lint);
        self::assertSame(
            ['--path' => ['packages/semitexa-x/tests/PriceCheck.php'], '--renamed-from' => ['packages/semitexa-x/tests/PriceTest.php'], '--renamed-to' => ['packages/semitexa-x/tests/PriceCheck.php']],
            $lint->commandInput,
        );
    }

    #[Test]
    public function a_loosened_test_fails_ai_verify_until_the_change_says_why(): void
    {
        // The workspace root is not a repository; the package below it is.
        $root = sys_get_temp_dir() . '/semitexa-test-integrity-' . bin2hex(random_bytes(4));
        $repo = $root . '/packages/semitexa-x';
        mkdir($repo . '/tests', 0777, true);
        mkdir($root . '/src/modules', 0777, true);
        file_put_contents($root . '/composer.json', '{}');
        file_put_contents($repo . '/tests/PriceTest.php', self::TEST);
        $git = 'git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@t ';
        exec($git . 'init -q && ' . $git . 'add -A && ' . $git . 'commit -qm x 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $cwd = getcwd();
        chdir($root);
        ProjectRoot::reset();

        try {
            $loosened = str_replace('self::assertSame(1999, $cart->total());', 'self::assertNotNull($cart->total());', self::TEST);
            file_put_contents($repo . '/tests/PriceTest.php', $loosened);
            $red = $this->verify($root);
            // Run on its own, it reads the uncommitted change itself.
            $alone = new CommandTester(new LintTestIntegrityCommand());
            $aloneExit = $alone->execute([]);

            file_put_contents($repo . '/tests/PriceTest.php', str_replace(
                'self::assertNotNull',
                "// verify:accept-test-change total is pinned in CartTotalTest now\n        self::assertNotNull",
                $loosened,
            ));
            $green = $this->verify($root);
        } finally {
            if ($cwd !== false) {
                chdir($cwd);
            }
            ProjectRoot::reset();
            exec('rm -rf ' . escapeshellarg($root));
        }

        self::assertSame(1, $aloneExit);
        self::assertStringContainsString('packages/semitexa-x/tests/PriceTest.php: test_total(): 1 value check(s) replaced by weaker ones', $alone->getDisplay());
        self::assertSame(VerificationResult::STATUS_FAIL, $red->status);
        // Cut at 240 characters by the signal, after the instruction.
        self::assertSame(
            'lint:test-integrity → 1 test change(s) check less than HEAD: restore the checks, or say why on an added line // verify:accept-test-change <reason>; first packages/semitexa-x/tests/PriceTest.php: test_total(): 1 value check(s) replaced ... — '
                . LintTestIntegrityCommand::RATIONALE,
            $red->signal,
        );
        self::assertSame(['lint:test-integrity', LintTestIntegrityCommand::RATIONALE], [$red->diagnostics[0]['rule'], $red->diagnostics[0]['rationale']]);
        self::assertSame([VerificationResult::STATUS_PASS, 'lint:test-integrity → 1 weakening(s) accepted with a reason in the diff: total is pinned in CartTotalTest now'], [$green->status, $green->signal]);
    }

    /**
     * The run that failed before the commit passed after it: HEAD was compared with itself, and the push
     * hook took that pass. What is not pushed is still the change, and an edit of it is held to HEAD too.
     */
    #[Test]
    public function a_commit_that_is_not_pushed_is_still_the_change(): void
    {
        [$root, $repo] = $this->workspace();
        $test = $repo . '/tests/PriceTest.php';
        $strong = (string) file_get_contents($test);
        $loosened = str_replace('self::assertSame(1999, $cart->total());', 'self::assertNotNull($cart->total());', $strong);
        $accepted = str_replace('self::assertNotNull', "// verify:accept-test-change total is pinned in CartTotalTest now\n        self::assertNotNull", $loosened);
        $stronger = str_replace('$cart->total());', "\$cart->total());\n        self::assertSame('EUR', \$cart->currency());", $strong);
        $cwd = (string) getcwd();
        chdir($root);
        ProjectRoot::reset();
        $said = [];
        try {
            self::git($repo, 'mv tests/PriceTest.php tests/SumTest.php');
            file_put_contents($repo . '/tests/SumTest.php', $loosened);
            $said['renamed and edited'] = $this->verify($root, ['SumTest.php' => 'PriceTest.php']);
            self::git($repo, 'mv tests/SumTest.php tests/PriceTest.php');
            $said['edited'] = $this->verify($root);
            self::git($repo, 'commit -qam loosened');
            $said['committed'] = $this->verify($root);
            $said['in a branch review'] = $this->verify($root, base: 'HEAD~1');
            file_put_contents($test, $accepted);
            self::git($repo, 'commit -qam why');
            $said['committed with its reason'] = $this->verify($root);
            self::git($repo, 'push -q');
            $said['pushed'] = $this->verify($root);

            // A check added by a commit that is not pushed, and taken out again.
            file_put_contents($test, $stronger);
            self::git($repo, 'commit -qam stronger');
            file_put_contents($test, $strong);
            $said['an edit of an unpushed commit'] = $this->verify($root);
            self::git($repo, 'commit -qam back');
            $said['less than no remote ever had'] = $this->verify($root);

            self::git($repo, 'push -q');
            self::git($repo, 'mv tests/PriceTest.php tests/TotalTest.php');
            self::git($repo, 'commit -qm renamed');
            $said['renamed'] = $this->verify($root, ['TotalTest.php' => null]);
            $said['renamed, both names given'] = $this->verify($root, ['TotalTest.php' => null, 'PriceTest.php' => null]);
            file_put_contents($repo . '/tests/TotalTest.php', $loosened);
            self::git($repo, 'commit -qam loosened');
            $said['renamed and loosened'] = $this->verify($root, ['TotalTest.php' => null]);
            self::git($repo, 'mv tests/TotalTest.php tests/SumTest.php');
            $said['renamed once more by an edit'] = $this->verify($root, ['SumTest.php' => 'TotalTest.php']);
            self::git($repo, 'commit -qam again');
            self::git($repo, 'rm -q tests/SumTest.php');
            self::git($repo, 'commit -qm removed');
            $said['removed'] = $this->verify($root);

            // A branch made here has no upstream until its first push, one merged on the host loses it.
            self::git($repo, 'checkout -qb topic --no-track origin/main');
            file_put_contents($test, $loosened);
            self::git($repo, 'commit -qam loosened');
            $said['a branch with no upstream'] = $this->verify($root);
            file_put_contents($repo . '/.git/refs/remotes/origin/broken', str_repeat('a', 40) . "\n");
            $said['a remote branch git cannot read'] = $this->verify($root);
            unlink($repo . '/.git/refs/remotes/origin/broken');
            self::git($repo, 'update-ref -d refs/remotes/origin/main');
            $said['no remote branch known'] = $this->verify($root);
            self::git($repo, 'config branch.topic.merge refs/heads/topic');
            $said['no remote branch yet'] = $this->verify($root);
        } finally {
            chdir($cwd);
            ProjectRoot::reset();
            exec('rm -rf ' . escapeshellarg($root));
        }

        $lines = [];
        foreach ($said as $when => $result) {
            preg_match('/→ (?:\d+ test change\(s\) check less than [^:]+|no test checks less than .*|\d+ weakening\(s\) accepted|could not compare [^:]+)/', $result->signal, $m);
            $lines[$when] = $result->status . ' ' . ($m[0] ?? $result->signal);
        }
        $less = 'fail → 1 test change(s) check less than HEAD or the last pushed commit';
        $none = 'pass → no test checks less than HEAD';
        self::assertSame([
            'renamed and edited'              => 'fail → 1 test change(s) check less than HEAD',
            'edited'                          => 'fail → 1 test change(s) check less than HEAD',
            'committed'                       => $less,
            'in a branch review'              => 'fail → 1 test change(s) check less than HEAD~1',
            'committed with its reason'       => 'pass → 1 weakening(s) accepted',
            'pushed'                          => $none,
            'an edit of an unpushed commit'   => $less,
            'less than no remote ever had'    => $none . ' or the last pushed commit',
            'renamed'                         => $none . ' or the last pushed commit',
            'renamed, both names given'       => $none . ' or the last pushed commit',
            'renamed and loosened'            => $less,
            'renamed once more by an edit'    => $less,
            'removed'                         => $less,
            'a branch with no upstream'       => $less,
            'a remote branch git cannot read' => 'fail → could not compare a changed test with the last pushed commit',
            'no remote branch known'          => $none,
            'no remote branch yet'            => $none . ' or the last pushed commit',
        ], $lines);
    }

    #[Test]
    public function a_branch_review_passes_its_base_and_a_bad_base_is_refused(): void
    {
        $files = [new ChangedFile('packages/semitexa-x/tests/PriceTest.php', ChangedFile::KIND_PHP_OTHER)];
        $lint = array_values(array_filter((new ProjectGuardTargets(sys_get_temp_dir(), 'origin/master'))->targets($files, 'minimal'), static fn ($t): bool => $t->id === 'lint:test-integrity'))[0] ?? null;
        self::assertNotNull($lint);
        self::assertSame('origin/master', $lint->commandInput['--base'] ?? null);

        $tester = new CommandTester(new LintTestIntegrityCommand());
        self::assertSame(1, $tester->execute(['--path' => ['x/ATest.php'], '--base' => '--upload-pack=x']));
        self::assertStringContainsString('--base must be a git ref', $tester->getDisplay());
    }

    #[Test]
    public function renames_come_in_pairs_whatever_the_paths_contain(): void
    {
        // A single OLD=>NEW value broke on a path containing '=>' (review of dev#127).
        $tester = new CommandTester(new LintTestIntegrityCommand());

        self::assertSame(1, $tester->execute(['--path' => ['x/NewTest.php'], '--renamed-from' => ['a=>b/OldTest.php']]));
        self::assertStringContainsString('--renamed-from and --renamed-to must come in pairs', $tester->getDisplay());
    }

    /** @return array{string, string} a workspace with one package, its only test pushed to an origin */
    private function workspace(): array
    {
        $root = sys_get_temp_dir() . '/semitexa-test-integrity-' . bin2hex(random_bytes(4));
        $repo = $root . '/packages/semitexa-x';
        mkdir($repo . '/tests', 0777, true);
        mkdir($root . '/src/modules', 0777, true);
        file_put_contents($root . '/composer.json', '{}');
        // Long enough for git to know it again under another name, with a line changed.
        file_put_contents($repo . '/tests/PriceTest.php', self::TEST . "\n" . str_repeat("// what a total is made of\n", 20));
        self::git($repo, 'init -q');
        self::git($repo, 'init -q --bare ' . escapeshellarg($root . '/origin.git'));
        self::git($repo, 'remote add origin ' . escapeshellarg($root . '/origin.git'));
        self::git($repo, 'add -A');
        self::git($repo, 'commit -qm first');
        self::git($repo, 'push -qu origin HEAD');

        return [$root, $repo];
    }

    private static function git(string $repo, string $arguments): void
    {
        exec('git -c user.name=t -c user.email=t@example.test -c init.defaultBranch=main -C ' . escapeshellarg($repo) . ' ' . $arguments . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, $arguments . ': ' . implode("\n", $out));
    }

    /** @param array<string, ?string> $tests the files of the change, each with its old name or none */
    private function verify(string $root, array $tests = ['PriceTest.php' => null], ?string $base = null): VerificationResult
    {
        $at = 'packages/semitexa-x/tests/';
        $files = array_map(
            static fn (string $test, ?string $was): ChangedFile => new ChangedFile($at . $test, ChangedFile::KIND_PHP_OTHER, match (true) {
                !is_file("{$root}/{$at}{$test}") => ChangedFile::STATUS_DELETED,
                $was !== null => ChangedFile::STATUS_RENAMED,
                default => ChangedFile::STATUS_MODIFIED,
            }, $was === null ? null : $at . $was),
            array_keys($tests),
            $tests,
        );
        $targets = array_values(array_filter((new ProjectGuardTargets($root, $base))->targets($files, 'minimal'), static fn ($t): bool => $t->id === 'lint:test-integrity'));
        $app = new Application();
        $app->add(new LintTestIntegrityCommand());

        return (new VerificationExecutor($app, $root))->execute(new VerificationPlan('minimal', 'minimal', $files, $targets))[0];
    }
}
