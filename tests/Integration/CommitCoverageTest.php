<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\CommitCoverage;

/**
 * A commit is the change a receipt vouches for only when every file it adds
 * or changes is one the run checked, with the bytes the run checked. Against
 * real repositories: `--files=A` passed, then A and B were committed.
 */
final class CommitCoverageTest extends TestCase
{
    private string $root;

    private string $repo;

    protected function setUp(): void
    {
        // git ships in the image this runs in: no skip for a runtime we never ship.
        $this->root = sys_get_temp_dir() . '/semitexa-commit-coverage-' . uniqid('', true);
        $this->repo = $this->root . '/packages/semitexa-one';
        mkdir($this->repo . '/src', 0777, true);
        $this->write('src/Kept.php', "<?php\n");
        $this->write('src/Gone.php', "<?php\n");
        $this->git('init', '-q');
        $this->commit('base');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(string $relative, string $contents): void
    {
        file_put_contents($this->repo . '/' . $relative, $contents);
    }

    private function git(string ...$args): string
    {
        $q = escapeshellarg($this->repo);

        return (string) shell_exec("git -C {$q} -c safe.directory={$q} -c user.email=probe@example.com -c user.name=Probe -c commit.gpgsign=false " . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', $message);
    }

    /** @return array<string, ?string> what a run checked: path => sha256 */
    private static function checked(string ...$files): array
    {
        $tree = [];
        foreach ($files as $path => $contents) {
            $tree['packages/semitexa-one/' . $path] = hash('sha256', $contents);
        }

        return $tree;
    }

    #[Test]
    public function a_commit_of_exactly_what_was_checked_is_covered(): void
    {
        $this->write('src/Selected.php', "<?php // A\n");
        $this->commit('A');

        $coverage = (new CommitCoverage($this->root))->of(self::checked(...['src/Selected.php' => "<?php // A\n"]), 'HEAD');

        self::assertSame(['packages/semitexa-one'], array_keys($coverage['commits']));
        self::assertSame([[], [], []], [$coverage['unresolved'], $coverage['unchecked'], $coverage['differs']]);
    }

    #[Test]
    public function a_file_committed_beside_the_checked_one_is_named(): void
    {
        $this->write('src/Selected.php', "<?php // A\n");
        $this->write('src/Beside.php', "<?php return \$undefined;\n");
        unlink($this->repo . '/src/Gone.php');
        $this->commit('A and B');

        $coverage = (new CommitCoverage($this->root))->of(self::checked(...['src/Selected.php' => "<?php // A\n"]), 'HEAD');

        self::assertSame(['packages/semitexa-one/src/Beside.php'], $coverage['unchecked'], 'a deletion of code has no bytes to check and is not asked about');
        self::assertSame([], $coverage['differs']);
    }

    /** lint:test-integrity asks why a test went, so a run has to have been told: once committed, nothing else names it. */
    #[Test]
    public function a_test_the_commit_takes_away_is_asked_about_by_the_name_it_had(): void
    {
        mkdir($this->repo . '/tests');
        $this->write('tests/GoneTest.php', "<?php // what a total is made of\n");
        $this->write('tests/OldTest.php', "<?php // what a price is made of\n");
        $this->commit('tests');
        $this->write('src/Selected.php', "<?php // A\n");
        unlink($this->repo . '/tests/GoneTest.php');
        $this->git('mv', 'tests/OldTest.php', 'tests/NewTest.php');
        $this->commit('A, one test deleted and one renamed');
        $gone = ['packages/semitexa-one/tests/GoneTest.php', 'packages/semitexa-one/tests/OldTest.php'];
        $checked = self::checked(...['src/Selected.php' => "<?php // A\n", 'tests/NewTest.php' => "<?php // what a price is made of\n"]);
        $coverage = new CommitCoverage($this->root);

        self::assertSame($gone, $coverage->of($checked, 'HEAD')['unchecked']);
        self::assertSame([[], []], [($told = $coverage->of($checked + array_fill_keys($gone, null), 'HEAD'))['unchecked'], $told['differs']]);
        self::assertSame($gone, $coverage->of($checked + array_fill_keys($gone, hash('sha256', 'x')), 'HEAD')['differs'], 'the run saw them still there');
        self::assertSame($gone, $coverage->testsTakenAway('packages/semitexa-one', 'HEAD'));
    }

    /** What the merged side took away is asked of its own commit; any other test the merge leaves out, of the merge. */
    #[Test]
    public function a_merge_is_asked_only_about_the_tests_it_takes_away_itself(): void
    {
        $named = static fn (string ...$tests): array => array_map(static fn (string $test): string => "packages/semitexa-one/tests/{$test}Test.php", array_values($tests));
        $write = fn (string $state, string ...$tests) => array_map(fn (string $test) => $this->write("tests/{$test}Test.php", "<?php // {$test} {$state}\n"), $tests);
        $delete = fn (string ...$tests) => array_map(fn (string $test) => unlink($this->repo . "/tests/{$test}Test.php"), $tests);
        mkdir($this->repo . '/tests');
        $write('as it was', 'Side', 'Again', 'Changed', 'Merge');
        $this->commit('tests');
        $this->git('checkout', '-q', '-b', 'side');
        $write('of the side', 'Other');
        $this->commit('the side has a test of its own');
        $delete('Side', 'Again', 'Changed', 'Other');
        $this->commit('the side takes four away');
        $write('as it was', 'Again');
        $this->commit('and brings one back');
        $this->git('checkout', '-q', '-');
        $this->write('src/Selected.php', "<?php // A\n");
        $write('written since', 'Late', 'Other', 'Changed');
        $this->commit('A');
        $this->git('merge', '-q', '--no-ff', '--no-commit', '-s', 'ours', 'side');
        $delete('Side', 'Again', 'Changed', 'Merge', 'Late', 'Other');
        $this->commit('merge');

        $coverage = new CommitCoverage($this->root);
        self::assertSame($named('Again', 'Changed', 'Other', 'Side'), $coverage->testsTakenAway('packages/semitexa-one', 'side~1'));
        self::assertSame($named('Again', 'Changed', 'Late', 'Merge', 'Other'), $coverage->of(self::checked(...['src/Selected.php' => "<?php // A\n"]), 'HEAD')['unchecked']);
    }

    /** A signature git is set to print (log.showSignature) stood in front of the list, and its first deletion was read as a file that is there. */
    #[Test]
    public function a_signature_git_prints_is_not_read_as_part_of_the_list(): void
    {
        mkdir($this->repo . '/tests');
        $this->write('tests/GoneTest.php', "<?php\n");
        $this->commit('tests');
        unlink($this->repo . '/tests/GoneTest.php');
        $this->commit('gone');
        [$head, $message] = explode("\n\n", $this->git('cat-file', 'commit', 'HEAD'), 2);
        file_put_contents($this->root . '/signed', "{$head}\ngpgsig -----BEGIN SSH SIGNATURE-----\n AAAA\n -----END SSH SIGNATURE-----\n\n{$message}");
        $this->git('reset', '-q', '--hard', trim($this->git('hash-object', '-w', '-t', 'commit', $this->root . '/signed')));
        $this->git('config', 'log.showSignature', 'true');
        self::assertStringContainsString('gpgsig', $this->git('cat-file', 'commit', 'HEAD'));

        $gone = 'packages/semitexa-one/tests/GoneTest.php';
        $coverage = new CommitCoverage($this->root);
        self::assertSame([$gone], $coverage->testsTakenAway('packages/semitexa-one', 'HEAD'));
        self::assertSame([[], []], [($told = $coverage->of([$gone => null], 'HEAD'))['unchecked'], $told['differs']]);
    }

    #[Test]
    public function a_file_committed_with_other_bytes_than_the_run_checked_is_named(): void
    {
        $this->write('src/Selected.php', "<?php // edited after the run\n");
        $this->commit('A, edited');

        $coverage = (new CommitCoverage($this->root))->of(self::checked(...['src/Selected.php' => "<?php // A\n"]), 'HEAD');

        self::assertSame(['packages/semitexa-one/src/Selected.php'], $coverage['differs']);
        self::assertSame([], $coverage['unchecked']);
    }

    /** A merge's plain listing is empty; against its first parent it is what the merge brought. */
    #[Test]
    public function a_merge_commit_is_held_to_what_it_brings_against_its_first_parent(): void
    {
        $this->git('checkout', '-q', '-b', 'side');
        $this->write('src/FromSide.php', "<?php // side\n");
        $this->commit('side');
        $this->git('checkout', '-q', '-');
        $this->git('merge', '-q', '--no-ff', '--no-edit', 'side');

        $coverage = (new CommitCoverage($this->root))->of(self::checked(...['src/Kept.php' => "<?php\n"]), 'HEAD');

        self::assertSame(['packages/semitexa-one/src/FromSide.php'], $coverage['unchecked']);
    }

    #[Test]
    public function a_revision_that_names_no_commit_is_reported_not_taken_as_empty(): void
    {
        $coverage = (new CommitCoverage($this->root))->of(self::checked(...['src/Kept.php' => "<?php\n"]), 'no-such-branch');

        self::assertSame([], $coverage['commits']);
        self::assertSame(['packages/semitexa-one'], $coverage['unresolved']);
    }
}
