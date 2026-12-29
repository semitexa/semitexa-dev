<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\GitRefChanges;
use Semitexa\Dev\Application\Service\Ai\Verify\ShellProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\AssertionInventory;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\TestChangeScan;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\WorkspaceRevisions;
use Semitexa\Dev\Application\Service\Ai\Verify\UnpushedBase;
use Semitexa\Dev\Application\Service\InheritedGit;

/**
 * The tests a push takes away and nobody who reads it is told why.
 *
 * A deleted test cannot carry its reason, so {@see TestChangeScan} takes one from any file of the
 * run. That file need not be in the push: left uncommitted, or in another repository of the
 * workspace, it lets the run pass and the reviewer sees a test go without a word
 * (tk-verify-removed-test-reason-outside-the-commit). So the push itself is asked, by what git has
 * of it: is there a reason on a line one of its commits adds?
 *
 * A test counts when a commit of the push took it away and the push as a whole does: one brought
 * back or renamed on the way, or never pushed before, is missed by nobody.
 */
final readonly class TestsGoneUnsaid
{
    public function __construct(private string $projectRoot) {}

    /**
     * @param string $repository workspace-relative, '' for the project root
     * @param list<string> $commits what the push sends, all of the one repository
     * @return list<string> workspace-relative, by the names the last pushed commit has
     * @throws \RuntimeException when git cannot say
     */
    public function in(string $repository, array $commits): array
    {
        $prefix = rtrim($repository, '/');
        $at = (new DirtyWorkspaceScanner($this->projectRoot))->repositories()[$prefix] ?? null;
        $coverage = new CommitCoverage($this->projectRoot);
        $taken = array_merge(...array_map(static fn (string $sha): array => $coverage->testsTakenAway($prefix, $sha), $commits));
        if ($at === null || $taken === []) {
            return [];
        }
        $gone = [];
        $unpushed = new UnpushedBase();
        // More than one when the push sends several branches.
        foreach (self::commitsIn($this->ask($at, 'merge-base', '--independent', ...$commits)) as $tip) {
            // Several bases where the push merges what is pushed; none where no remote has a test this branch could take away.
            foreach ($unpushed->allOf($at, $tip) as $base) {
                $pushed = new WorkspaceRevisions($this->projectRoot, $base);
                foreach (GitRefChanges::in($at, $base . '..' . $tip, $prefix) as $change) {
                    $test = $change['originalPath'] ?? $change['path'];
                    $left = $change['status'] !== ChangedFile::STATUS_DELETED && str_ends_with($change['path'], 'Test.php');
                    if (!$left && in_array($test, $taken, true) && TestChangeScan::compare($test, AssertionInventory::of((string) $pushed->committed($test)), null) !== []) {
                        $gone[$test] = true;
                    }
                }
            }
        }

        return $gone === [] || $this->saysWhy($at, $commits) ? [] : array_map('strval', array_keys($gone));
    }

    /** @param list<string> $commits */
    private function saysWhy(string $repository, array $commits): bool
    {
        // Of a merge git shows only what it adds itself: a merged branch gave its reasons for its own tests. And only the files
        // that have the marker (-G). Into a file, read line by line: a push may be larger than what is read of one command.
        $patch = (string) tempnam(sys_get_temp_dir(), 'semitexa-push-');
        try {
            $show = self::git($repository, 'show', '--no-show-signature', '--format=', '--no-color', '--no-ext-diff', '--no-textconv', '-G' . TestChangeScan::MARKER, ...$commits);
            $this->run($repository, ['sh', '-c', 'exec "$@" >"$0"', $patch, ...$show]);
            foreach (new \SplFileObject($patch) as $line) {
                if (is_string($line) && preg_match('/^\++(.*)$/', $line, $added) === 1 && TestChangeScan::reasonIn([$added[1]]) !== null) {
                    return true;
                }
            }

            return false;
        } finally {
            @unlink($patch);
        }
    }

    /** @throws \RuntimeException */
    private function ask(string $repository, string ...$arguments): string
    {
        return $this->run($repository, self::git($repository, ...$arguments));
    }

    /** @return list<string> */
    private static function git(string $repository, string ...$arguments): array
    {
        return ['git', '-c', 'safe.directory=' . $repository, '-C', $repository, ...array_values($arguments)];
    }

    /**
     * @param list<string> $command
     * @throws \RuntimeException
     */
    private function run(string $repository, array $command): string
    {
        InheritedGit::forget();
        $git = (new ShellProcessRunner())->run($command, $repository);
        if ($git['exit'] !== 0) {
            throw new \RuntimeException("cannot tell which tests a push of {$repository} takes away: " . trim($git['output']));
        }

        return $git['output'];
    }

    /** @return list<string> each on a line of its own: git may print a warning before them */
    private static function commitsIn(string $output): array
    {
        preg_match_all('/^[0-9a-f]{40,64}$/m', $output, $commits);

        return $commits[0];
    }
}
